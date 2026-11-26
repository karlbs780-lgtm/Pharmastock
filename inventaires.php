<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'magasinier']);

$pdo = db();
$userId = (int)currentUser()['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    // Création d'une nouvelle session d'inventaire physique (EF-10)
    if ($action === 'creer_inventaire') {
        $libelle = trim((string)($_POST['libelle'] ?? ''));
        $notes   = trim((string)($_POST['notes'] ?? '')) ?: null;
        if ($libelle === '') {
            $libelle = 'Inventaire physique du ' . date('d/m/Y');
        }

        $pdo->beginTransaction();
        try {
            $code = genererReference('INV', 'inventaires', 'code_inventaire');
            $stmt = $pdo->prepare(
                'INSERT INTO inventaires (code_inventaire, libelle, utilisateur_creation_id, notes)
                 VALUES (:code, :lib, :uid, :notes)'
            );
            $stmt->execute([':code' => $code, ':lib' => $libelle, ':uid' => $userId, ':notes' => $notes]);
            $invId = (int)$pdo->lastInsertId();

            // Figer les quantités théoriques de tous les lots disponibles ou épuisés récents
            $pdo->prepare(
                "INSERT INTO inventaire_lignes (inventaire_id, lot_id, produit_id, quantite_theorique, quantite_comptee)
                 SELECT :inv, l.id, l.produit_id, l.quantite_actuelle, l.quantite_actuelle
                 FROM lots l
                 JOIN produits p ON p.id = l.produit_id
                 WHERE p.actif = 1 AND l.statut_lot IN ('disponible', 'quarantaine') AND l.quantite_actuelle > 0"
            )->execute([':inv' => $invId]);

            auditLog('CREATION_INVENTAIRE', 'inventaire', 'Ouverture de la session d\'inventaire ' . $code, 'inventaire', $invId);
            $pdo->commit();
            setFlash('success', 'Session d\'inventaire ' . $code . ' créée. Saisissez les quantités physiques comptées.');
            header('Location: inventaires.php?id=' . $invId);
            exit;
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', 'Erreur création inventaire : ' . $e->getMessage());
        }
    }

    // Enregistrement du comptage ou validation finale avec génération des mouvements d'écart
    if (in_array($action, ['enregistrer_comptage', 'valider_inventaire'], true)) {
        $invId = (int)($_POST['inventaire_id'] ?? 0);
        $comptages = $_POST['comptee'] ?? [];
        $motifs    = $_POST['motif_ecart'] ?? [];

        $pdo->beginTransaction();
        try {
            $stInv = $pdo->prepare('SELECT * FROM inventaires WHERE id = :id FOR UPDATE');
            $stInv->execute([':id' => $invId]);
            $inv = $stInv->fetch();

            if (!$inv || $inv['statut'] !== 'en_cours') {
                throw new RuntimeException('Cet inventaire n\'est plus modifiable.');
            }

            $updLigne = $pdo->prepare(
                'UPDATE inventaire_lignes SET quantite_comptee = :qc, motif_ecart = :motif
                 WHERE id = :lid AND inventaire_id = :inv'
            );

            foreach ($comptages as $ligneId => $qteComptee) {
                $qc = max(0, (int)$qteComptee);
                $motif = trim((string)($motifs[$ligneId] ?? '')) ?: null;
                $updLigne->execute([
                    ':qc'    => $qc,
                    ':motif' => $motif,
                    ':lid'   => (int)$ligneId,
                    ':inv'   => $invId,
                ]);
            }

            if ($action === 'valider_inventaire') {
                $stLignes = $pdo->prepare(
                    'SELECT il.*, l.numero_lot, l.quantite_actuelle, l.prix_achat_unitaire, l.statut_lot, l.date_peremption
                     FROM inventaire_lignes il
                     JOIN lots l ON l.id = il.lot_id
                     WHERE il.inventaire_id = :inv FOR UPDATE'
                );
                $stLignes->execute([':inv' => $invId]);
                $lignes = $stLignes->fetchAll();

                $nbAjustements = 0;
                foreach ($lignes as $lg) {
                    $avant = (int)$lg['quantite_actuelle'];
                    $apres = (int)$lg['quantite_comptee'];
                    $diff  = $apres - $avant;

                    if ($diff !== 0) {
                        $nouveauStatut = $lg['statut_lot'];
                        if ($apres === 0 && $nouveauStatut === 'disponible') {
                            $nouveauStatut = 'epuise';
                        } elseif ($apres > 0 && $nouveauStatut === 'epuise' && $lg['date_peremption'] >= date('Y-m-d')) {
                            $nouveauStatut = 'disponible';
                        }

                        $pdo->prepare('UPDATE lots SET quantite_actuelle = :q, statut_lot = :st WHERE id = :id')
                            ->execute([':q' => $apres, ':st' => $nouveauStatut, ':id' => $lg['lot_id']]);

                        enregistrerMouvement([
                            'type_mouvement'  => $diff > 0 ? 'ajustement_positif' : 'ajustement_negatif',
                            'sens'            => $diff > 0 ? '+' : '-',
                            'produit_id'      => (int)$lg['produit_id'],
                            'lot_id'          => (int)$lg['lot_id'],
                            'quantite'        => abs($diff),
                            'stock_lot_avant' => $avant,
                            'stock_lot_apres' => $apres,
                            'prix_unitaire'   => (float)$lg['prix_achat_unitaire'],
                            'utilisateur_id'  => $userId,
                            'inventaire_id'   => $invId,
                            'motif'           => 'Régularisation inventaire ' . $inv['code_inventaire'] . ($lg['motif_ecart'] ? ' : ' . $lg['motif_ecart'] : ''),
                        ]);
                        $nbAjustements++;
                    }
                }

                $pdo->prepare("UPDATE inventaires SET statut = 'valide', utilisateur_validation_id = :uid, date_validation = NOW() WHERE id = :id")
                    ->execute([':uid' => $userId, ':id' => $invId]);

                auditLog('VALIDATION_INVENTAIRE', 'inventaire', 'Validation inventaire ' . $inv['code_inventaire'] . ' (' . $nbAjustements . ' écarts régularisés)', 'inventaire', $invId);
                $pdo->commit();
                setFlash('success', 'Inventaire validé avec succès ! ' . $nbAjustements . ' écart(s) ont été régularisés dans le stock.');
                header('Location: inventaires.php?id=' . $invId);
                exit;
            }

            $pdo->commit();
            setFlash('success', 'Comptage sauvegardé en brouillon.');
            header('Location: inventaires.php?id=' . $invId);
            exit;
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', $e->getMessage());
        }
    }
}

$invId = (int)($_GET['id'] ?? 0);
$inventaireActif = null;
$lignesInventaire = [];

if ($invId > 0) {
    $st = $pdo->prepare(
        'SELECT i.*, uc.nom_complet AS createur_nom, uv.nom_complet AS valideur_nom
         FROM inventaires i
         JOIN utilisateurs uc ON uc.id = i.utilisateur_creation_id
         LEFT JOIN utilisateurs uv ON uv.id = i.utilisateur_validation_id
         WHERE i.id = :id'
    );
    $st->execute([':id' => $invId]);
    $inventaireActif = $st->fetch();

    if ($inventaireActif) {
        $stL = $pdo->prepare(
            'SELECT il.*, p.nom_commercial, p.dosage, p.forme, l.numero_lot, l.date_peremption, l.prix_achat_unitaire, l.statut_lot
             FROM inventaire_lignes il
             JOIN produits p ON p.id = il.produit_id
             JOIN lots l ON l.id = il.lot_id
             WHERE il.inventaire_id = :id
             ORDER BY p.nom_commercial ASC, l.date_peremption ASC'
        );
        $stL->execute([':id' => $invId]);
        $lignesInventaire = $stL->fetchAll();
    }
}

$listeInventaires = $pdo->query(
    'SELECT i.*, u.nom_complet AS createur_nom,
            (SELECT COUNT(*) FROM inventaire_lignes il WHERE il.inventaire_id = i.id AND il.ecart != 0) AS nb_ecarts
     FROM inventaires i
     JOIN utilisateurs u ON u.id = i.utilisateur_creation_id
     ORDER BY i.date_debut DESC'
)->fetchAll();

$pageTitle = 'Inventaires Physiques & Écarts';
$pageSubtitle = 'Comptage contradictoire par lot, calcul des écarts et régularisation tracée (EF-10)';
require_once __DIR__ . '/includes/header.php';
?>

<?php if ($inventaireActif): ?>
    <div class="card">
        <div class="card-header">
            <div>
                <h2 class="card-title"><?= e($inventaireActif['code_inventaire']) ?> — <?= e($inventaireActif['libelle']) ?></h2>
                <div class="text-muted">
                    Créé le <?= formatDate($inventaireActif['date_debut'], true) ?> par <?= e($inventaireActif['createur_nom']) ?>
                    <?php if ($inventaireActif['statut'] === 'valide'): ?>
                        • Validé le <?= formatDate($inventaireActif['date_validation'], true) ?> par <?= e($inventaireActif['valideur_nom']) ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="btn-group no-print">
                <button type="button" class="btn btn-outline" onclick="window.print()">Imprimer la fiche</button>
                <a href="inventaires.php" class="btn btn-outline">Retour aux sessions</a>
            </div>
        </div>

        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="inventaire_id" value="<?= (int)$inventaireActif['id'] ?>">
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Produit</th>
                            <th>N° Lot & Péremption</th>
                            <th class="text-right">Qté Théorique</th>
                            <th class="text-right" style="width:140px;">Qté Comptée</th>
                            <th class="text-right">Écart</th>
                            <th class="text-right">Valeur Écart</th>
                            <th>Motif / Observation</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($lignesInventaire as $lg):
                            $ecart = (int)$lg['ecart'];
                            $valEcart = $ecart * (float)$lg['prix_achat_unitaire'];
                        ?>
                        <tr>
                            <td>
                                <strong><?= e($lg['nom_commercial']) ?></strong> <?= e($lg['dosage']) ?>
                                <div class="text-muted"><?= e($lg['forme']) ?></div>
                            </td>
                            <td>
                                <span class="font-mono"><?= e($lg['numero_lot']) ?></span>
                                <div class="text-muted">Exp: <?= formatDate($lg['date_peremption']) ?></div>
                            </td>
                            <td class="text-right"><strong><?= (int)$lg['quantite_theorique'] ?></strong></td>
                            <td class="text-right">
                                <?php if ($inventaireActif['statut'] === 'en_cours'): ?>
                                    <input type="number" min="0" name="comptee[<?= (int)$lg['id'] ?>]" value="<?= (int)$lg['quantite_comptee'] ?>" class="form-control text-right">
                                <?php else: ?>
                                    <strong><?= (int)$lg['quantite_comptee'] ?></strong>
                                <?php endif; ?>
                            </td>
                            <td class="text-right">
                                <?php if ($ecart === 0): ?>
                                    <span class="badge badge-success">0 (Conforme)</span>
                                <?php elseif ($ecart > 0): ?>
                                    <span class="badge badge-info">+<?= $ecart ?></span>
                                <?php else: ?>
                                    <span class="badge badge-danger"><?= $ecart ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right"><?= formatFCFA($valEcart) ?></td>
                            <td>
                                <?php if ($inventaireActif['statut'] === 'en_cours'): ?>
                                    <input type="text" name="motif_ecart[<?= (int)$lg['id'] ?>]" value="<?= e($lg['motif_ecart'] ?? '') ?>" class="form-control" placeholder="Justification si écart...">
                                <?php else: ?>
                                    <?= e($lg['motif_ecart'] ?: '—') ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($inventaireActif['statut'] === 'en_cours'): ?>
            <div class="card-body no-print" style="display:flex;justify-content:flex-end;gap:10px;border-top:1px solid var(--line-200);">
                <button type="submit" name="action" value="enregistrer_comptage" class="btn btn-outline">Enregistrer le brouillon</button>
                <button type="submit" name="action" value="valider_inventaire" class="btn btn-primary" onclick="return confirm('Valider définitivement cet inventaire et générer les mouvements d\'ajustement en stock ?');">
                    Valider et régulariser les écarts
                </button>
            </div>
            <?php endif; ?>
        </form>
    </div>
<?php else: ?>
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Sessions d'inventaire physique</h2>
            <button type="button" class="btn btn-primary" onclick="openModal('modalNouvelInventaire')">+ Démarrer un inventaire physique</button>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Libellé</th>
                        <th>Date d'ouverture</th>
                        <th>Responsable</th>
                        <th>Écarts détectés</th>
                        <th>Statut</th>
                        <th class="text-right">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$listeInventaires): ?>
                        <tr><td colspan="7" class="text-center text-muted">Aucun inventaire réalisé jusqu'ici.</td></tr>
                    <?php else: ?>
                        <?php foreach ($listeInventaires as $inv): ?>
                            <tr>
                                <td class="font-mono"><strong><?= e($inv['code_inventaire']) ?></strong></td>
                                <td><?= e($inv['libelle']) ?></td>
                                <td><?= formatDate($inv['date_debut'], true) ?></td>
                                <td><?= e($inv['createur_nom']) ?></td>
                                <td><?= (int)$inv['nb_ecarts'] ?> lot(s) avec écart</td>
                                <td>
                                    <?php if ($inv['statut'] === 'valide'): ?>
                                        <span class="badge badge-success">Validé & Régularisé</span>
                                    <?php else: ?>
                                        <span class="badge badge-warning">Comptage en cours</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right">
                                    <a href="inventaires.php?id=<?= (int)$inv['id'] ?>" class="btn btn-outline btn-sm">Ouvrir</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="modal-backdrop" id="modalNouvelInventaire">
        <div class="modal-dialog" style="max-width:480px;">
            <div class="modal-header">
                <h3 class="card-title">Ouvrir une session d'inventaire</h3>
                <button type="button" class="alert-close" onclick="closeModal('modalNouvelInventaire')">×</button>
            </div>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="creer_inventaire">
                <div class="modal-body">
                    <div class="form-group">
                        <label>Intitulé de l'inventaire *</label>
                        <input type="text" name="libelle" class="form-control" required value="Inventaire général du <?= date('d/m/Y') ?>">
                    </div>
                    <div class="form-group">
                        <label>Notes / Périmètre</label>
                        <textarea name="notes" class="form-control" rows="2" placeholder="Observations éventuelles..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline" onclick="closeModal('modalNouvelInventaire')">Annuler</button>
                    <button type="submit" class="btn btn-primary">Générer la feuille de comptage</button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
