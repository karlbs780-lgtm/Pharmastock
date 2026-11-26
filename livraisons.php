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

    // 1. Enregistrement d'un Bon de Livraison fournisseur avec rapprochement commande & reliquats (EF-06, EF-36, EF-37, EF-38, RG-12)
    if ($action === 'enregistrer_livraison') {
        $fournisseurId = (int)($_POST['fournisseur_id'] ?? 0);
        $commandeId    = !empty($_POST['commande_id']) ? (int)$_POST['commande_id'] : null;
        $numBl         = trim((string)($_POST['numero_bl_fournisseur'] ?? ''));
        $observations  = trim((string)($_POST['observations'] ?? '')) ?: null;
        $lignes        = $_POST['lignes'] ?? [];

        if ($fournisseurId <= 0 || $numBl === '') {
            setFlash('danger', 'RG-12 / EF-36 : Le fournisseur agréé et le numéro de Bon de Livraison (BL) sont obligatoires.');
            header('Location: livraisons.php?action=nouvelle');
            exit;
        }

        $stF = $pdo->prepare('SELECT * FROM fournisseurs WHERE id = :id AND statut_agree = 1 AND actif = 1');
        $stF->execute([':id' => $fournisseurId]);
        $fourn = $stF->fetch();
        if (!$fourn) {
            setFlash('danger', 'RG-12 : Ce fournisseur n\'est pas agréé ou est inactif.');
            header('Location: livraisons.php?action=nouvelle');
            exit;
        }

        $lignesTraitees = [];
        foreach ($lignes as $lg) {
            $pid         = (int)($lg['produit_id'] ?? 0);
            $numLot      = trim((string)($lg['numero_lot'] ?? ''));
            $datePeremp  = trim((string)($lg['date_peremption'] ?? ''));
            $attendue    = max(0, (int)($lg['quantite_attendue'] ?? 0));
            $recueConf   = max(0, (int)($lg['quantite_recue_conforme'] ?? 0));
            $refusee     = max(0, (int)($lg['quantite_refusee'] ?? 0));
            $pu          = max(0, (float)($lg['prix_achat_unitaire'] ?? 0));
            $motifEcart  = trim((string)($lg['motif_ecart'] ?? '')) ?: null;

            if ($pid <= 0 || ($recueConf === 0 && $refusee === 0 && $attendue === 0)) {
                continue;
            }
            if ($recueConf > 0 && ($numLot === '' || $datePeremp === '')) {
                setFlash('danger', 'RG-02 : Chaque ligne réceptionnée doit obligatoirement comporter un numéro de lot et une date de péremption.');
                header('Location: livraisons.php?action=nouvelle' . ($commandeId ? '&commande_id=' . $commandeId : ''));
                exit;
            }

            // Détermination automatique de l'écart (EF-37)
            $ecartType = 'aucun';
            if ($datePeremp !== '' && $datePeremp < date('Y-m-d')) {
                $ecartType = 'perime';
            } elseif ($refusee > 0) {
                $ecartType = 'non_conforme';
            } elseif ($commandeId !== null && $attendue === 0 && $recueConf > 0) {
                $ecartType = 'non_commande';
            } elseif ($commandeId !== null && $recueConf < $attendue) {
                $ecartType = 'manquant';
            } elseif ($commandeId !== null && $recueConf > $attendue) {
                $ecartType = 'surplus';
            }

            $lignesTraitees[] = [
                'produit_id' => $pid,
                'numero_lot' => $numLot !== '' ? $numLot : 'LOT-MANQUANT',
                'date_peremption' => $datePeremp !== '' ? $datePeremp : date('Y-m-d'),
                'attendue' => $attendue,
                'recue_conforme' => $recueConf,
                'refusee' => $refusee,
                'pu' => $pu,
                'ecart_type' => $ecartType,
                'motif_ecart' => $motifEcart,
            ];
        }

        if (!$lignesTraitees) {
            setFlash('danger', 'Aucune ligne valide dans ce bon de livraison.');
            header('Location: livraisons.php?action=nouvelle');
            exit;
        }

        $pdo->beginTransaction();
        try {
            $numRec = genererReference('REC', 'livraisons', 'numero_reception');
            $montantTotal = 0.0;
            $avecEcarts = false;
            $avecLitige = false;

            foreach ($lignesTraitees as $lt) {
                $montantTotal += $lt['recue_conforme'] * $lt['pu'];
                if ($lt['ecart_type'] !== 'aucun') {
                    $avecEcarts = true;
                }
                if ($lt['refusee'] > 0 || $lt['ecart_type'] === 'perime') {
                    $avecLitige = true;
                }
            }

            $statutConf = $avecLitige ? 'litige' : ($avecEcarts ? 'avec_ecarts' : 'conforme');

            $insLiv = $pdo->prepare(
                'INSERT INTO livraisons (numero_reception, numero_bl_fournisseur, fournisseur_id, commande_id, utilisateur_id, statut_conformite, montant_total, observations)
                 VALUES (:num, :bl, :fid, :cid, :uid, :statut, :total, :obs)'
            );
            $insLiv->execute([
                ':num'    => $numRec,
                ':bl'     => $numBl,
                ':fid'    => $fournisseurId,
                ':cid'    => $commandeId,
                ':uid'    => $userId,
                ':statut' => $statutConf,
                ':total'  => $montantTotal,
                ':obs'    => $observations,
            ]);
            $livraisonId = (int)$pdo->lastInsertId();

            foreach ($lignesTraitees as $lt) {
                $lotId = null;
                // Créer le lot et le mouvement d'entrée uniquement pour les quantités réceptionnées (EF-06)
                if ($lt['recue_conforme'] > 0) {
                    $estPerime = ($lt['date_peremption'] < date('Y-m-d'));
                    $statutLot = $estPerime ? 'quarantaine' : 'disponible';

                    $insLot = $pdo->prepare(
                        'INSERT INTO lots
                         (produit_id, numero_lot, fournisseur_id, livraison_id, reference_reception, date_peremption,
                          quantite_initiale, quantite_actuelle, prix_achat_unitaire, statut_lot, motif_quarantaine, date_quarantaine)
                         VALUES (:pid, :lot, :fid, :lid, :bl, :dper, :qi, :qa, :pu, :st, :mq, :dq)'
                    );
                    $insLot->execute([
                        ':pid'  => $lt['produit_id'],
                        ':lot'  => $lt['numero_lot'],
                        ':fid'  => $fournisseurId,
                        ':lid'  => $livraisonId,
                        ':bl'   => $numBl,
                        ':dper' => $lt['date_peremption'],
                        ':qi'   => $lt['recue_conforme'],
                        ':qa'   => $lt['recue_conforme'],
                        ':pu'   => $lt['pu'],
                        ':st'   => $statutLot,
                        ':mq'   => $estPerime ? 'Périmé à la réception BL ' . $numBl . ' (RG-05)' : null,
                        ':dq'   => $estPerime ? date('Y-m-d H:i:s') : null,
                    ]);
                    $lotId = (int)$pdo->lastInsertId();

                    enregistrerMouvement([
                        'type_mouvement'  => 'entree_livraison',
                        'sens'            => '+',
                        'produit_id'      => $lt['produit_id'],
                        'lot_id'          => $lotId,
                        'quantite'        => $lt['recue_conforme'],
                        'stock_lot_avant' => 0,
                        'stock_lot_apres' => $lt['recue_conforme'],
                        'prix_unitaire'   => $lt['pu'],
                        'utilisateur_id'  => $userId,
                        'livraison_id'    => $livraisonId,
                        'motif'           => 'Réception BL ' . $numBl . ' (' . $fourn['raison_sociale'] . ')',
                    ]);

                    // Mise à jour de la ligne de commande correspondante si rattachée (EF-37 / EF-38)
                    if ($commandeId !== null) {
                        $pdo->prepare(
                            'UPDATE commande_lignes SET quantite_recue = quantite_recue + :q
                             WHERE commande_id = :cid AND produit_id = :pid'
                        )->execute([':q' => $lt['recue_conforme'], ':cid' => $commandeId, ':pid' => $lt['produit_id']]);
                    }
                }

                // Enregistrer la ligne de livraison
                $pdo->prepare(
                    'INSERT INTO livraison_lignes
                     (livraison_id, produit_id, lot_id, numero_lot, date_peremption, quantite_attendue,
                      quantite_recue_conforme, quantite_refusee, prix_achat_unitaire, ecart_type, motif_ecart)
                     VALUES (:lid, :pid, :lot_id, :lot, :dper, :att, :rec, :ref, :pu, :ecart, :motif)'
                )->execute([
                    ':lid'    => $livraisonId,
                    ':pid'    => $lt['produit_id'],
                    ':lot_id' => $lotId,
                    ':lot'    => $lt['numero_lot'],
                    ':dper'   => $lt['date_peremption'],
                    ':att'    => $lt['attendue'],
                    ':rec'    => $lt['recue_conforme'],
                    ':ref'    => $lt['refusee'],
                    ':pu'     => $lt['pu'],
                    ':ecart'  => $lt['ecart_type'],
                    ':motif'  => $lt['motif_ecart'],
                ]);

                // Ouverture automatique d'un dossier de litige si quantités refusées à la réception (EF-39)
                if ($lt['refusee'] > 0) {
                    $numLit = genererReference('LIT', 'litiges_fournisseurs', 'numero_litige');
                    $pdo->prepare(
                        'INSERT INTO litiges_fournisseurs
                         (numero_litige, fournisseur_id, livraison_id, produit_id, lot_id, numero_lot, quantite, type_litige, motif_detaille, utilisateur_id)
                         VALUES (:num, :fid, :lid, :pid, :lot_id, :lot, :qte, "non_conforme", :motif, :uid)'
                    )->execute([
                        ':num'    => $numLit,
                        ':fid'    => $fournisseurId,
                        ':lid'    => $livraisonId,
                        ':pid'    => $lt['produit_id'],
                        ':lot_id' => $lotId,
                        ':lot'    => $lt['numero_lot'],
                        ':qte'    => $lt['refusee'],
                        ':motif'  => $lt['motif_ecart'] ?: ('Refusé à la réception du BL ' . $numBl),
                        ':uid'    => $userId,
                    ]);
                }
            }

            // Recalculer le statut global de la commande (EF-19 / EF-38 : partiellement reçue ou reçue)
            if ($commandeId !== null) {
                $stEtat = $pdo->prepare(
                    'SELECT SUM(quantite_commandee) AS cmd, SUM(LEAST(quantite_commandee, quantite_recue)) AS rec
                     FROM commande_lignes WHERE commande_id = :cid'
                );
                $stEtat->execute([':cid' => $commandeId]);
                $tot = $stEtat->fetch();
                $nouveauStatutCmd = ((int)$tot['rec'] >= (int)$tot['cmd']) ? 'recue' : (((int)$tot['rec'] > 0) ? 'partiellement_recue' : 'en_cours');
                $pdo->prepare('UPDATE commandes SET statut = :st WHERE id = :cid')
                    ->execute([':st' => $nouveauStatutCmd, ':cid' => $commandeId]);
            }

            auditLog('RECEPTION_LIVRAISON', 'approvisionnement', 'Réception BL ' . $numBl . ' (' . $numRec . ')', 'livraison', $livraisonId);
            $pdo->commit();
            setFlash('success', 'Bon de livraison ' . $numBl . ' enregistré (' . $numRec . '). Les lots et stocks ont été mis à jour.');
            header('Location: livraisons.php');
            exit;
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', 'Erreur lors de la réception : ' . $e->getMessage());
        }
    }

    // 2. Déclaration d'un retour fournisseur / litige sur lot en stock (EF-39)
    if ($action === 'declarer_retour_litige') {
        $lotId      = (int)($_POST['lot_id'] ?? 0);
        $quantite   = max(1, (int)($_POST['quantite'] ?? 1));
        $typeLitige = $_POST['type_litige'] ?? 'non_conforme';
        $motif      = trim((string)($_POST['motif_detaille'] ?? ''));

        if ($lotId <= 0 || $motif === '') {
            setFlash('danger', 'EF-39 : Sélectionnez un lot et indiquez le motif précis du retour / litige fournisseur.');
            header('Location: livraisons.php');
            exit;
        }

        $pdo->beginTransaction();
        try {
            $stLot = $pdo->prepare('SELECT * FROM lots WHERE id = :id FOR UPDATE');
            $stLot->execute([':id' => $lotId]);
            $lot = $stLot->fetch();
            if (!$lot || (int)$lot['quantite_actuelle'] < $quantite) {
                throw new RuntimeException('Quantité en stock sur ce lot insuffisante pour effectuer ce retour fournisseur.');
            }

            $avant = (int)$lot['quantite_actuelle'];
            $apres = $avant - $quantite;
            $nouveauStatut = $apres === 0 ? 'retourne' : $lot['statut_lot'];

            $pdo->prepare('UPDATE lots SET quantite_actuelle = :q, statut_lot = :st WHERE id = :id')
                ->execute([':q' => $apres, ':st' => $nouveauStatut, ':id' => $lotId]);

            $numLit = genererReference('LIT', 'litiges_fournisseurs', 'numero_litige');
            $pdo->prepare(
                'INSERT INTO litiges_fournisseurs
                 (numero_litige, fournisseur_id, livraison_id, produit_id, lot_id, numero_lot, quantite, type_litige, motif_detaille, utilisateur_id)
                 VALUES (:num, :fid, :lid, :pid, :lot_id, :lot, :qte, :type, :motif, :uid)'
            )->execute([
                ':num'    => $numLit,
                ':fid'    => $lot['fournisseur_id'],
                ':lid'    => $lot['livraison_id'],
                ':pid'    => $lot['produit_id'],
                ':lot_id' => $lotId,
                ':lot'    => $lot['numero_lot'],
                ':qte'    => $quantite,
                ':type'   => $typeLitige,
                ':motif'  => $motif,
                ':uid'    => $userId,
            ]);

            enregistrerMouvement([
                'type_mouvement'  => 'retour_fournisseur',
                'sens'            => '-',
                'produit_id'      => (int)$lot['produit_id'],
                'lot_id'          => $lotId,
                'quantite'        => $quantite,
                'stock_lot_avant' => $avant,
                'stock_lot_apres' => $apres,
                'prix_unitaire'   => (float)$lot['prix_achat_unitaire'],
                'utilisateur_id'  => $userId,
                'motif'           => 'Retour fournisseur / Litige ' . $numLit . ' : ' . $motif,
            ]);

            auditLog('RETOUR_FOURNISSEUR', 'approvisionnement', 'Retour fournisseur ' . $numLit . ' sur lot ' . $lot['numero_lot'], 'litige', $numLit);
            $pdo->commit();
            setFlash('success', 'Retour fournisseur et dossier de litige ' . $numLit . ' enregistrés.');
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', $e->getMessage());
        }
        header('Location: livraisons.php');
        exit;
    }

    if ($action === 'cloturer_litige') {
        $litId = (int)($_POST['litige_id'] ?? 0);
        $statut = $_POST['statut'] ?? 'clos';
        $pdo->prepare('UPDATE litiges_fournisseurs SET statut = :st, date_resolution = NOW() WHERE id = :id')
            ->execute([':st' => $statut, ':id' => $litId]);
        setFlash('success', 'Statut du litige mis à jour.');
        header('Location: livraisons.php');
        exit;
    }
}

$modeNouvelle = (($_GET['action'] ?? '') === 'nouvelle') && $canManage;
$cmdIdPreselect = (int)($_GET['commande_id'] ?? 0);

$commandeCible = null;
$lignesPrechargees = [];
if ($modeNouvelle && $cmdIdPreselect > 0) {
    $st = $pdo->prepare('SELECT * FROM commandes WHERE id = :id');
    $st->execute([':id' => $cmdIdPreselect]);
    $commandeCible = $st->fetch();

    if ($commandeCible) {
        $stL = $pdo->prepare(
            'SELECT cl.*, p.nom_commercial, p.dosage, p.forme
             FROM commande_lignes cl
             JOIN produits p ON p.id = cl.produit_id
             WHERE cl.commande_id = :id'
        );
        $stL->execute([':id' => $cmdIdPreselect]);
        $lignesPrechargees = $stL->fetchAll();
    }
}

$fournisseursAgrees = $pdo->query('SELECT * FROM fournisseurs WHERE actif = 1 AND statut_agree = 1 ORDER BY raison_sociale')->fetchAll();
$commandesOuvertes = $pdo->query("SELECT c.*, f.raison_sociale FROM commandes c JOIN fournisseurs f ON f.id = c.fournisseur_id WHERE c.statut IN ('en_cours', 'partiellement_recue') ORDER BY c.date_commande DESC")->fetchAll();
$produitsCatalogue = $pdo->query('SELECT id, nom_commercial, dosage, forme, prix_achat FROM produits WHERE actif = 1 ORDER BY nom_commercial')->fetchAll();

$livraisons = $pdo->query(
    'SELECT lv.*, f.raison_sociale, c.numero_commande, u.nom_complet AS operateur_nom,
            (SELECT COUNT(*) FROM livraison_lignes ll WHERE ll.livraison_id = lv.id) AS nb_lignes
     FROM livraisons lv
     JOIN fournisseurs f ON f.id = lv.fournisseur_id
     LEFT JOIN commandes c ON c.id = lv.commande_id
     JOIN utilisateurs u ON u.id = lv.utilisateur_id
     ORDER BY lv.date_reception DESC'
)->fetchAll();

$litiges = $pdo->query(
    'SELECT lf.*, f.raison_sociale, p.nom_commercial, p.dosage
     FROM litiges_fournisseurs lf
     JOIN fournisseurs f ON f.id = lf.fournisseur_id
     JOIN produits p ON p.id = lf.produit_id
     ORDER BY lf.date_declaration DESC'
)->fetchAll();

$lotsRetournables = $pdo->query(
    'SELECT l.id, l.numero_lot, l.quantite_actuelle, p.nom_commercial, f.raison_sociale
     FROM lots l
     JOIN produits p ON p.id = l.produit_id
     JOIN fournisseurs f ON f.id = l.fournisseur_id
     WHERE l.quantite_actuelle > 0
     ORDER BY l.id DESC LIMIT 200'
)->fetchAll();

$pageTitle = 'Livraisons Fournisseurs, Reliquats & Litiges';
$pageSubtitle = 'Réception des Bons de Livraison, rapprochement des commandes, livraisons partielles et retours (EF-36 à EF-39)';
require_once __DIR__ . '/includes/header.php';
?>

<?php if ($modeNouvelle): ?>
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Réception d'un Bon de Livraison fournisseur (EF-36 / EF-37)</h2>
            <a href="livraisons.php" class="btn btn-outline btn-sm">← Retour aux réceptions</a>
        </div>
        <div class="card-body">
            <!-- Sélecteur rapide de commande ouverte -->
            <form method="get" class="filter-bar" style="margin-bottom:18px;padding-bottom:14px;border-bottom:1px solid var(--line-200);">
                <input type="hidden" name="action" value="nouvelle">
                <div class="form-group" style="min-width:340px;">
                    <label>Rapprocher d'un Bon de Commande en attente (EF-37 — recommandé)</label>
                    <select name="commande_id" class="form-control" onchange="this.form.submit()">
                        <option value="0">— Livraison directe sans commande préalable —</option>
                        <?php foreach ($commandesOuvertes as $co): ?>
                            <option value="<?= (int)$co['id'] ?>" <?= $cmdIdPreselect === (int)$co['id'] ? 'selected' : '' ?>>
                                <?= e($co['numero_commande']) ?> — <?= e($co['raison_sociale']) ?> (<?= e($co['statut']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>

            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="enregistrer_livraison">
                <input type="hidden" name="commande_id" value="<?= $commandeCible ? (int)$commandeCible['id'] : '' ?>">

                <div class="form-grid" style="margin-bottom:16px;">
                    <div class="form-group">
                        <label>Fournisseur agréé (RG-12) *</label>
                        <select name="fournisseur_id" class="form-control" required>
                            <option value="">— Choisir —</option>
                            <?php foreach ($fournisseursAgrees as $fa): ?>
                                <option value="<?= (int)$fa['id'] ?>" <?= ($commandeCible && (int)$commandeCible['fournisseur_id'] === (int)$fa['id']) ? 'selected' : '' ?>>
                                    <?= e($fa['raison_sociale']) ?> (<?= e($fa['numero_agrement']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Numéro du Bon de Livraison (BL fournisseur) *</label>
                        <input type="text" name="numero_bl_fournisseur" class="form-control font-mono" required placeholder="Ex: BL-2026-08491">
                    </div>
                    <div class="form-group">
                        <label>Observations générales de réception</label>
                        <input type="text" name="observations" class="form-control" placeholder="État des colis, chaîne du froid...">
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table" id="tableLignesBL">
                        <thead>
                            <tr>
                                <th>Produit</th>
                                <th class="text-right">Reliquat attendu</th>
                                <th>N° Lot (RG-02) *</th>
                                <th>Péremption (RG-02) *</th>
                                <th class="text-right" style="width:110px;">Qté Conforme</th>
                                <th class="text-right" style="width:105px;">Qté Refusée</th>
                                <th class="text-right" style="width:120px;">P.U. Achat</th>
                                <th>Motif écart / refus</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($lignesPrechargees): ?>
                                <?php foreach ($lignesPrechargees as $idx => $lp):
                                    $reliquat = max(0, (int)$lp['quantite_commandee'] - (int)$lp['quantite_recue']);
                                    if ($reliquat === 0) continue;
                                ?>
                                <tr>
                                    <td>
                                        <input type="hidden" name="lignes[<?= $idx ?>][produit_id]" value="<?= (int)$lp['produit_id'] ?>">
                                        <strong><?= e($lp['nom_commercial']) ?></strong> <?= e($lp['dosage']) ?>
                                        <div class="text-muted"><?= e($lp['forme']) ?></div>
                                    </td>
                                    <td class="text-right">
                                        <input type="hidden" name="lignes[<?= $idx ?>][quantite_attendue]" value="<?= $reliquat ?>">
                                        <strong><?= $reliquat ?></strong>
                                    </td>
                                    <td><input type="text" name="lignes[<?= $idx ?>][numero_lot]" class="form-control font-mono" placeholder="LOT-..." required></td>
                                    <td><input type="date" name="lignes[<?= $idx ?>][date_peremption]" class="form-control" required></td>
                                    <td><input type="number" min="0" name="lignes[<?= $idx ?>][quantite_recue_conforme]" value="<?= $reliquat ?>" class="form-control text-right"></td>
                                    <td><input type="number" min="0" name="lignes[<?= $idx ?>][quantite_refusee]" value="0" class="form-control text-right"></td>
                                    <td><input type="number" min="0" step="1" name="lignes[<?= $idx ?>][prix_achat_unitaire]" value="<?= (int)$lp['prix_unitaire_estime'] ?>" class="form-control text-right"></td>
                                    <td><input type="text" name="lignes[<?= $idx ?>][motif_ecart]" class="form-control" placeholder="Manquant, boîte abîmée..."></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <?php for ($i = 0; $i < 4; $i++): ?>
                                <tr>
                                    <td>
                                        <select name="lignes[<?= $i ?>][produit_id]" class="form-control">
                                            <option value="0">— Sélectionner un produit —</option>
                                            <?php foreach ($produitsCatalogue as $pc): ?>
                                                <option value="<?= (int)$pc['id'] ?>"><?= e($pc['nom_commercial']) ?> <?= e($pc['dosage']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <input type="hidden" name="lignes[<?= $i ?>][quantite_attendue]" value="0">
                                    </td>
                                    <td class="text-right text-muted">—</td>
                                    <td><input type="text" name="lignes[<?= $i ?>][numero_lot]" class="form-control font-mono" placeholder="LOT-..."></td>
                                    <td><input type="date" name="lignes[<?= $i ?>][date_peremption]" class="form-control"></td>
                                    <td><input type="number" min="0" name="lignes[<?= $i ?>][quantite_recue_conforme]" value="0" class="form-control text-right"></td>
                                    <td><input type="number" min="0" name="lignes[<?= $i ?>][quantite_refusee]" value="0" class="form-control text-right"></td>
                                    <td><input type="number" min="0" step="1" name="lignes[<?= $i ?>][prix_achat_unitaire]" value="0" class="form-control text-right"></td>
                                    <td><input type="text" name="lignes[<?= $i ?>][motif_ecart]" class="form-control" placeholder="Note / motif..."></td>
                                </tr>
                                <?php endfor; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:16px;">
                    <a href="livraisons.php" class="btn btn-outline">Annuler</a>
                    <button type="submit" class="btn btn-primary">Valider la réception et entrer les lots en stock</button>
                </div>
            </form>
        </div>
    </div>
<?php else: ?>
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Bons de Livraison réceptionnés (EF-36)</h2>
            <?php if ($canManage): ?>
                <div class="btn-group">
                    <button type="button" class="btn btn-outline" onclick="openModal('modalRetourLitige')">Déclarer un retour / litige fournisseur</button>
                    <a href="livraisons.php?action=nouvelle" class="btn btn-primary">Nouvelle réception (BL)</a>
                </div>
            <?php endif; ?>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>N° Réception</th>
                        <th>N° BL Fournisseur</th>
                        <th>Fournisseur</th>
                        <th>BC Rapproché</th>
                        <th>Date réception</th>
                        <th class="text-right">Montant</th>
                        <th>Conformité (EF-37)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$livraisons): ?>
                        <tr><td colspan="7" class="text-center text-muted">Aucune livraison enregistrée.</td></tr>
                    <?php else: ?>
                        <?php foreach ($livraisons as $lv): ?>
                            <tr>
                                <td class="font-mono"><strong><?= e($lv['numero_reception']) ?></strong></td>
                                <td class="font-mono"><?= e($lv['numero_bl_fournisseur']) ?></td>
                                <td><?= e($lv['raison_sociale']) ?></td>
                                <td class="font-mono"><?= e($lv['numero_commande'] ?: 'Livraison directe') ?></td>
                                <td><?= formatDate($lv['date_reception'], true) ?></td>
                                <td class="text-right"><strong><?= formatFCFA($lv['montant_total']) ?></strong></td>
                                <td>
                                    <?php if ($lv['statut_conformite'] === 'conforme'): ?>
                                        <span class="badge badge-success">Conforme</span>
                                    <?php elseif ($lv['statut_conformite'] === 'avec_ecarts'): ?>
                                        <span class="badge badge-warning">Avec écarts / Reliquat</span>
                                    <?php else: ?>
                                        <span class="badge badge-danger">Litige ouvert</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Dossiers de retours et litiges fournisseurs (EF-39) -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Retours fournisseurs & Litiges de livraison (EF-39)</h2>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>N° Litige</th>
                        <th>Date</th>
                        <th>Fournisseur</th>
                        <th>Produit & Lot</th>
                        <th class="text-right">Qté</th>
                        <th>Motif</th>
                        <th>Statut</th>
                        <?php if ($canManage): ?><th class="text-right">Suivi</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$litiges): ?>
                        <tr><td colspan="8" class="text-center text-muted">Aucun litige ou retour fournisseur enregistré.</td></tr>
                    <?php else: ?>
                        <?php foreach ($litiges as $lit): ?>
                            <tr>
                                <td class="font-mono"><strong><?= e($lit['numero_litige']) ?></strong></td>
                                <td><?= formatDate($lit['date_declaration']) ?></td>
                                <td><?= e($lit['raison_sociale']) ?></td>
                                <td>
                                    <strong><?= e($lit['nom_commercial']) ?></strong> <?= e($lit['dosage']) ?>
                                    <div class="text-muted font-mono">Lot: <?= e($lit['numero_lot']) ?></div>
                                </td>
                                <td class="text-right"><strong><?= (int)$lit['quantite'] ?></strong></td>
                                <td>
                                    <span class="badge badge-warning"><?= e(strtoupper(str_replace('_', ' ', $lit['type_litige']))) ?></span>
                                    <div class="text-muted"><?= e($lit['motif_detaille']) ?></div>
                                </td>
                                <td>
                                    <span class="badge <?= $lit['statut'] === 'ouvert' ? 'badge-danger' : 'badge-success' ?>">
                                        <?= e(strtoupper(str_replace('_', ' ', $lit['statut']))) ?>
                                    </span>
                                </td>
                                <?php if ($canManage): ?>
                                <td class="text-right">
                                    <?php if ($lit['statut'] === 'ouvert'): ?>
                                        <form method="post" style="display:inline;">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="cloturer_litige">
                                            <input type="hidden" name="litige_id" value="<?= (int)$lit['id'] ?>">
                                            <input type="hidden" name="statut" value="avoir_recu">
                                            <button type="submit" class="btn btn-outline btn-sm">Marquer Avoir reçu</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-muted">Résolu</span>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($canManage): ?>
    <div class="modal-backdrop" id="modalRetourLitige">
        <div class="modal-dialog" style="max-width:520px;">
            <div class="modal-header">
                <h3 class="card-title">Déclarer un retour fournisseur / litige (EF-39)</h3>
                <button type="button" class="alert-close" onclick="closeModal('modalRetourLitige')">×</button>
            </div>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="declarer_retour_litige">
                <div class="modal-body">
                    <div class="form-group">
                        <label>Lot à retourner au fournisseur *</label>
                        <select name="lot_id" class="form-control" required>
                            <option value="">— Sélectionner un lot en stock —</option>
                            <?php foreach ($lotsRetournables as $lr): ?>
                                <option value="<?= (int)$lr['id'] ?>">
                                    <?= e($lr['nom_commercial']) ?> — Lot <?= e($lr['numero_lot']) ?> (Dispo: <?= (int)$lr['quantite_actuelle'] ?> • <?= e($lr['raison_sociale']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Nature du litige *</label>
                            <select name="type_litige" class="form-control">
                                <option value="non_conforme">Produit non conforme</option>
                                <option value="endommage">Conditionnement endommagé</option>
                                <option value="perime_reception">Péremption trop courte / dépassée</option>
                                <option value="rappel_lot">Rappel de lot DPML / Laboratoire</option>
                                <option value="erreur_produit">Erreur de référence livrée</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Quantité retournée *</label>
                            <input type="number" min="1" name="quantite" class="form-control" required value="1">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Motif détaillé *</label>
                        <textarea name="motif_detaille" class="form-control" rows="3" required placeholder="Détaillez l'anomalie constatée..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline" onclick="closeModal('modalRetourLitige')">Annuler</button>
                    <button type="submit" class="btn btn-danger">Enregistrer le retour & déduire du stock</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
