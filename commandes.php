<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'magasinier', 'inspecteur']);

$pdo = db();
$canManage = hasRole(['admin', 'magasinier']);
$userId = (int)currentUser()['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    requireRole(['admin', 'magasinier']);

    $action = $_POST['action'] ?? '';

    if ($action === 'creer_commande') {
        $fournisseurId = (int)($_POST['fournisseur_id'] ?? 0);
        $datePrevue    = !empty($_POST['date_livraison_prevue']) ? $_POST['date_livraison_prevue'] : null;
        $notes         = trim((string)($_POST['notes'] ?? '')) ?: null;
        $produitsSel   = $_POST['produits'] ?? [];
        $quantites     = $_POST['quantites'] ?? [];
        $prixUnitaires = $_POST['prix'] ?? [];

        $stF = $pdo->prepare('SELECT * FROM fournisseurs WHERE id = :id AND statut_agree = 1 AND actif = 1');
        $stF->execute([':id' => $fournisseurId]);
        $fourn = $stF->fetch();
        if (!$fourn) {
            setFlash('danger', 'RG-12 : Veuillez sélectionner un fournisseur agréé et actif.');
            header('Location: commandes.php?action=reappro');
            exit;
        }

        $lignesValides = [];
        foreach ($produitsSel as $pid => $checked) {
            $pid = (int)$pid;
            $qte = (int)($quantites[$pid] ?? 0);
            $pu  = max(0, (float)($prixUnitaires[$pid] ?? 0));
            if ($pid > 0 && $qte > 0) {
                $lignesValides[] = ['produit_id' => $pid, 'qte' => $qte, 'pu' => $pu];
            }
        }

        if (!$lignesValides) {
            setFlash('danger', 'Veuillez cocher au moins un produit avec une quantité supérieure à zéro.');
            header('Location: commandes.php?action=reappro');
            exit;
        }

        $pdo->beginTransaction();
        try {
            $numCmd = genererReference('BC', 'commandes', 'numero_commande');
            $totalEstime = array_sum(array_map(static fn($l) => $l['qte'] * $l['pu'], $lignesValides));

            $stmt = $pdo->prepare(
                'INSERT INTO commandes (numero_commande, fournisseur_id, utilisateur_id, date_livraison_prevue, statut, montant_total_estime, notes)
                 VALUES (:num, :fid, :uid, :prev, "en_cours", :total, :notes)'
            );
            $stmt->execute([
                ':num'   => $numCmd,
                ':fid'   => $fournisseurId,
                ':uid'   => $userId,
                ':prev'  => $datePrevue,
                ':total' => $totalEstime,
                ':notes' => $notes,
            ]);
            $cmdId = (int)$pdo->lastInsertId();

            $insL = $pdo->prepare(
                'INSERT INTO commande_lignes (commande_id, produit_id, quantite_commandee, prix_unitaire_estime)
                 VALUES (:cid, :pid, :qte, :pu)'
            );
            foreach ($lignesValides as $lg) {
                $insL->execute([
                    ':cid' => $cmdId,
                    ':pid' => $lg['produit_id'],
                    ':qte' => $lg['qte'],
                    ':pu'  => $lg['pu'],
                ]);
            }

            auditLog('CREATION_COMMANDE', 'approvisionnement', 'Génération Bon de Commande ' . $numCmd . ' (' . count($lignesValides) . ' lignes)', 'commande', $cmdId);
            $pdo->commit();
            setFlash('success', 'Bon de commande ' . $numCmd . ' généré avec succès.');
            header('Location: commandes.php?id=' . $cmdId);
            exit;
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', 'Erreur création commande : ' . $e->getMessage());
        }
    }

    if ($action === 'annuler_commande') {
        $cmdId = (int)($_POST['commande_id'] ?? 0);
        $st = $pdo->prepare("UPDATE commandes SET statut = 'annulee' WHERE id = :id AND statut = 'en_cours'");
        $st->execute([':id' => $cmdId]);
        if ($st->rowCount() > 0) {
            auditLog('ANNULATION_COMMANDE', 'approvisionnement', 'Annulation de la commande ID #' . $cmdId, 'commande', $cmdId);
            setFlash('warning', 'Bon de commande annulé.');
        }
        header('Location: commandes.php');
        exit;
    }
}

$viewId = (int)($_GET['id'] ?? 0);
$modeReappro = (($_GET['action'] ?? '') === 'reappro');

// Vue détaillée / imprimable d'un Bon de Commande
$commandeDetail = null;
$commandeLignes = [];
if ($viewId > 0) {
    $st = $pdo->prepare(
        'SELECT c.*, f.raison_sociale, f.code_fournisseur, f.numero_agrement, f.adresse AS fourn_adresse, f.telephone AS fourn_tel, f.ville AS fourn_ville,
                u.nom_complet AS auteur_nom
         FROM commandes c
         JOIN fournisseurs f ON f.id = c.fournisseur_id
         JOIN utilisateurs u ON u.id = c.utilisateur_id
         WHERE c.id = :id'
    );
    $st->execute([':id' => $viewId]);
    $commandeDetail = $st->fetch();

    if ($commandeDetail) {
        $stL = $pdo->prepare(
            'SELECT cl.*, p.nom_commercial, p.dci, p.forme, p.dosage, p.code_barre
             FROM commande_lignes cl
             JOIN produits p ON p.id = cl.produit_id
             WHERE cl.commande_id = :id
             ORDER BY p.nom_commercial ASC'
        );
        $stL->execute([':id' => $viewId]);
        $commandeLignes = $stL->fetchAll();
    }
}

// Proposition de réapprovisionnement automatique (EF-18 / RG-07)
$catalogueReappro = [];
$fournisseursAgrees = [];
if ($modeReappro && $canManage) {
    $tousProduits = ($_GET['scope'] ?? 'alerte') === 'tous';
    $having = $tousProduits ? '' : 'HAVING stock_dispo <= p.seuil_minimal';
    $catalogueReappro = $pdo->query(
        "SELECT p.id, p.nom_commercial, p.dci, p.forme, p.dosage, p.prix_achat, p.seuil_minimal, p.seuil_maximal,
                COALESCE(SUM(CASE WHEN l.statut_lot = 'disponible' AND l.date_peremption >= CURDATE() THEN l.quantite_actuelle ELSE 0 END), 0) AS stock_dispo
         FROM produits p
         LEFT JOIN lots l ON l.produit_id = p.id
         WHERE p.actif = 1 AND p.statut_amm IN ('homologue', 'non_applicable')
         GROUP BY p.id
         {$having}
         ORDER BY stock_dispo ASC, p.nom_commercial ASC"
    )->fetchAll();

    $fournisseursAgrees = $pdo->query('SELECT * FROM fournisseurs WHERE actif = 1 AND statut_agree = 1 ORDER BY type_fournisseur = "cename" DESC, raison_sociale ASC')->fetchAll();
}

$commandes = $pdo->query(
    'SELECT c.*, f.raison_sociale, u.nom_complet AS auteur_nom,
            (SELECT COUNT(*) FROM commande_lignes cl WHERE cl.commande_id = c.id) AS nb_lignes
     FROM commandes c
     JOIN fournisseurs f ON f.id = c.fournisseur_id
     JOIN utilisateurs u ON u.id = c.utilisateur_id
     ORDER BY c.date_commande DESC'
)->fetchAll();

$pageTitle = 'Commandes Fournisseurs & Réapprovisionnement';
$pageSubtitle = 'Proposition automatique sur seuil minimal, génération de Bons de Commande et suivi des reliquats (EF-17 à EF-19)';
require_once __DIR__ . '/includes/header.php';
?>

<?php if ($commandeDetail): ?>
    <div class="card">
        <div class="card-header no-print">
            <h2 class="card-title">Bon de Commande <?= e($commandeDetail['numero_commande']) ?></h2>
            <div class="btn-group">
                <?php if ($canManage && in_array($commandeDetail['statut'], ['en_cours', 'partiellement_recue'], true)): ?>
                    <a href="livraisons.php?action=nouvelle&commande_id=<?= (int)$commandeDetail['id'] ?>" class="btn btn-primary">Réceptionner une livraison sur ce BC</a>
                <?php endif; ?>
                <button type="button" class="btn btn-outline" onclick="window.print()">Imprimer le bon de commande</button>
                <a href="commandes.php" class="btn btn-outline">Retour</a>
            </div>
        </div>
        <div class="card-body">
            <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:20px;margin-bottom:20px;padding-bottom:16px;border-bottom:1px solid var(--line-300);">
                <div>
                    <div style="font-size:16.5px;font-weight:700;color:var(--ink-900);"><?= e(getParametre('nom_officine', 'Pharmacie Centrale Cameroun')) ?></div>
                    <div class="text-muted"><?= e(getParametre('adresse_officine', 'Yaoundé, Cameroun')) ?> • Tél : <?= e(getParametre('telephone_officine', '+237 222 00 00 00')) ?></div>
                    <div class="text-muted">Pharmacien Titulaire : <?= e(getParametre('pharmacien_titulaire', 'Dr. Pharmacien Titulaire')) ?></div>
                </div>
                <div style="text-align:right;">
                    <div style="font-size:15.5px;font-weight:700;color:var(--ink-900);">BON DE COMMANDE N° <?= e($commandeDetail['numero_commande']) ?></div>
                    <div>Date d'émission : <strong><?= formatDate($commandeDetail['date_commande'], true) ?></strong></div>
                    <div>Livraison souhaitée : <strong><?= formatDate($commandeDetail['date_livraison_prevue']) ?></strong></div>
                    <div>Statut : <span class="badge badge-info"><?= e(strtoupper(str_replace('_', ' ', $commandeDetail['statut']))) ?></span></div>
                </div>
            </div>

            <div class="section-note">
                <strong>Fournisseur destinataire agréé :</strong> <?= e($commandeDetail['raison_sociale']) ?> (<?= e($commandeDetail['code_fournisseur']) ?>) — Agrément : <span class="font-mono"><?= e($commandeDetail['numero_agrement']) ?></span><br>
                <span class="text-muted"><?= e($commandeDetail['fourn_adresse'] ?: $commandeDetail['fourn_ville']) ?> • Tél : <?= e($commandeDetail['fourn_tel'] ?: '—') ?></span>
            </div>

            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Produit (DCI)</th>
                            <th>Forme & Dosage</th>
                            <th class="text-right">Qté Commandée</th>
                            <th class="text-right">Qté Déjà Reçue</th>
                            <th class="text-right">Reliquat à livrer (EF-38)</th>
                            <th class="text-right">P.U. Estimé</th>
                            <th class="text-right">Montant HT</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($commandeLignes as $lg):
                            $reliquat = max(0, (int)$lg['quantite_commandee'] - (int)$lg['quantite_recue']);
                        ?>
                        <tr>
                            <td>
                                <strong><?= e($lg['nom_commercial']) ?></strong>
                                <div class="text-muted"><?= e($lg['dci'] ?: '') ?></div>
                            </td>
                            <td><?= e($lg['forme']) ?> <?= e($lg['dosage']) ?></td>
                            <td class="text-right"><strong><?= (int)$lg['quantite_commandee'] ?></strong></td>
                            <td class="text-right"><?= (int)$lg['quantite_recue'] ?></td>
                            <td class="text-right">
                                <?php if ($reliquat > 0): ?>
                                    <span class="badge badge-warning"><?= $reliquat ?> en attente</span>
                                <?php else: ?>
                                    <span class="badge badge-success">Soldé (0)</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right"><?= formatFCFA($lg['prix_unitaire_estime']) ?></td>
                            <td class="text-right"><strong><?= formatFCFA((int)$lg['quantite_commandee'] * (float)$lg['prix_unitaire_estime']) ?></strong></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th colspan="6" class="text-right">TOTAL ESTIMÉ DU BON DE COMMANDE :</th>
                            <th class="text-right" style="font-size:15px;"><?= formatFCFA($commandeDetail['montant_total_estime']) ?></th>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <?php if ($commandeDetail['notes']): ?>
                <p style="margin-top:14px;"><strong>Observations :</strong> <?= e($commandeDetail['notes']) ?></p>
            <?php endif; ?>
        </div>
    </div>

<?php elseif ($modeReappro && $canManage): ?>
    <div class="card">
        <div class="card-header">
            <div>
                <h2 class="card-title">Proposition automatique de réapprovisionnement (EF-18 / RG-07)</h2>
                <div class="text-muted">Les quantités suggérées permettent de remonter chaque référence à son seuil maximal paramétré.</div>
            </div>
            <div class="btn-group">
                <?php if (($_GET['scope'] ?? 'alerte') === 'alerte'): ?>
                    <a href="commandes.php?action=reappro&scope=tous" class="btn btn-outline btn-sm">Afficher tout le catalogue homologué</a>
                <?php else: ?>
                    <a href="commandes.php?action=reappro&scope=alerte" class="btn btn-outline btn-sm">Afficher uniquement les alertes (&le; seuil min)</a>
                <?php endif; ?>
                <a href="commandes.php" class="btn btn-outline btn-sm">← Liste des commandes</a>
            </div>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="creer_commande">
            <div class="card-body">
                <div class="form-grid" style="margin-bottom:16px;">
                    <div class="form-group">
                        <label>Fournisseur agréé destinataire (RG-12) *</label>
                        <select name="fournisseur_id" class="form-control" required>
                            <option value="">— Sélectionner CENAME ou un grossiste agréé —</option>
                            <?php foreach ($fournisseursAgrees as $fa): ?>
                                <option value="<?= (int)$fa['id'] ?>"><?= e($fa['raison_sociale']) ?> (Délai ~<?= (int)$fa['delai_livraison_jours'] ?>j • <?= e($fa['numero_agrement']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Date de livraison prévue</label>
                        <input type="date" name="date_livraison_prevue" class="form-control" value="<?= date('Y-m-d', strtotime('+3 days')) ?>">
                    </div>
                    <div class="form-group">
                        <label>Instructions / Références marché</label>
                        <input type="text" name="notes" class="form-control" placeholder="Ex: Commande hebdomadaire urgente">
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th style="width:42px;">Cmd</th>
                                <th>Produit & DCI</th>
                                <th class="text-right">Stock Dispo</th>
                                <th class="text-right">Seuil Min / Max</th>
                                <th class="text-right" style="width:140px;">Qté à commander</th>
                                <th class="text-right" style="width:150px;">P.U. Achat (FCFA)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$catalogueReappro): ?>
                                <tr><td colspan="6" class="text-center text-muted">Aucun produit en dessous du seuil minimal ! Cliquez sur « Afficher tout le catalogue » pour une commande libre.</td></tr>
                            <?php else: ?>
                                <?php foreach ($catalogueReappro as $pr):
                                    $pid = (int)$pr['id'];
                                    $dispo = (int)$pr['stock_dispo'];
                                    $enAlerte = $dispo <= (int)$pr['seuil_minimal'];
                                    $qteSuggeree = max(10, (int)$pr['seuil_maximal'] - $dispo);
                                ?>
                                <tr>
                                    <td class="text-center">
                                        <input type="checkbox" name="produits[<?= $pid ?>]" value="1" <?= $enAlerte ? 'checked' : '' ?>>
                                    </td>
                                    <td>
                                        <strong><?= e($pr['nom_commercial']) ?></strong> <?= e($pr['dosage']) ?>
                                        <div class="text-muted"><?= e($pr['dci'] ?: $pr['forme']) ?></div>
                                    </td>
                                    <td class="text-right">
                                        <strong><?= $dispo ?></strong>
                                    </td>
                                    <td class="text-right"><?= (int)$pr['seuil_minimal'] ?> / <?= (int)$pr['seuil_maximal'] ?></td>
                                    <td class="text-right">
                                        <input type="number" min="1" name="quantites[<?= $pid ?>]" value="<?= $qteSuggeree ?>" class="form-control text-right">
                                    </td>
                                    <td class="text-right">
                                        <input type="number" min="0" step="1" name="prix[<?= $pid ?>]" value="<?= (int)$pr['prix_achat'] ?>" class="form-control text-right">
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php if ($catalogueReappro): ?>
            <div class="modal-footer">
                <a href="commandes.php" class="btn btn-outline">Annuler</a>
                <button type="submit" class="btn btn-primary">Émettre le bon de commande fournisseur</button>
            </div>
            <?php endif; ?>
        </form>
    </div>

<?php else: ?>
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Historique et suivi des Bons de Commande (EF-19)</h2>
            <?php if ($canManage): ?>
                <a href="commandes.php?action=reappro" class="btn btn-primary">+ Nouvelle commande / Proposition réapprovisionnement</a>
            <?php endif; ?>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>N° Commande</th>
                        <th>Date</th>
                        <th>Fournisseur agréé</th>
                        <th>Lignes</th>
                        <th class="text-right">Montant Estimé</th>
                        <th>État (EF-19)</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$commandes): ?>
                        <tr><td colspan="7" class="text-center text-muted">Aucune commande fournisseur enregistrée.</td></tr>
                    <?php else: ?>
                        <?php foreach ($commandes as $c): ?>
                            <tr>
                                <td class="font-mono"><strong><?= e($c['numero_commande']) ?></strong></td>
                                <td><?= formatDate($c['date_commande'], true) ?></td>
                                <td><?= e($c['raison_sociale']) ?></td>
                                <td><?= (int)$c['nb_lignes'] ?> réf.</td>
                                <td class="text-right"><strong><?= formatFCFA($c['montant_total_estime']) ?></strong></td>
                                <td>
                                    <?php
                                    $bCls = match ($c['statut']) {
                                        'recue'               => 'badge-success',
                                        'partiellement_recue' => 'badge-warning',
                                        'en_cours'            => 'badge-info',
                                        default               => 'badge-neutral',
                                    };
                                    ?>
                                    <span class="badge <?= $bCls ?>"><?= e(strtoupper(str_replace('_', ' ', $c['statut']))) ?></span>
                                </td>
                                <td class="text-right">
                                    <div class="btn-group">
                                        <a href="commandes.php?id=<?= (int)$c['id'] ?>" class="btn btn-outline btn-sm">Consulter / Imprimer</a>
                                        <?php if ($canManage && in_array($c['statut'], ['en_cours', 'partiellement_recue'], true)): ?>
                                            <a href="livraisons.php?action=nouvelle&commande_id=<?= (int)$c['id'] ?>" class="btn btn-primary btn-sm">Réceptionner</a>
                                        <?php endif; ?>
                                        <?php if ($canManage && $c['statut'] === 'en_cours'): ?>
                                            <form method="post" style="display:inline;" onsubmit="return confirm('Annuler ce bon de commande ?');">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="annuler_commande">
                                                <input type="hidden" name="commande_id" value="<?= (int)$c['id'] ?>">
                                                <button type="submit" class="btn btn-outline btn-sm">Annuler</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
