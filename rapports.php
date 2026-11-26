<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireLogin();

$pdo = db();
$tab = $_GET['tab'] ?? 'stock_date';
$dateEtat  = $_GET['date_etat'] ?? date('Y-m-d');
$dateDebut = $_GET['date_debut'] ?? date('Y-m-01');
$dateFin   = $_GET['date_fin'] ?? date('Y-m-d');
$exportCsv = (($_GET['export'] ?? '') === 'csv');
$seuilJours = max(1, (int)getParametre('seuil_alerte_peremption_jours', '90'));

$donneesRapport = [];

// 1. État du stock valorisé à une date donnée (EF-27)
if ($tab === 'stock_date') {
    $dateBorne = $dateEtat . ' 23:59:59';
    $stmt = $pdo->prepare(
        "SELECT p.id, p.code_barre, p.nom_commercial, p.dci, p.forme, p.dosage, p.prix_achat, p.prix_vente,
                l.numero_lot, l.date_peremption, l.prix_achat_unitaire, l.statut_lot,
                GREATEST(0,
                    CAST(l.quantite_actuelle AS SIGNED)
                    - COALESCE((
                        SELECT SUM(CASE WHEN m.sens = '+' THEN CAST(m.quantite AS SIGNED)
                                        WHEN m.sens = '-' THEN -CAST(m.quantite AS SIGNED)
                                        ELSE 0 END)
                        FROM mouvements_stock m
                        WHERE m.lot_id = l.id AND m.date_mouvement > :borne
                    ), 0)
                ) AS qte_a_date
         FROM lots l
         JOIN produits p ON p.id = l.produit_id
         WHERE l.date_entree <= :borne2
         HAVING qte_a_date > 0
         ORDER BY p.nom_commercial ASC, l.date_peremption ASC"
    );
    $stmt->execute([':borne' => $dateBorne, ':borne2' => $dateBorne]);
    $donneesRapport = $stmt->fetchAll();

    if ($exportCsv) {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="etat_stock_valorise_' . $dateEtat . '.csv"');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Code-barres', 'Produit', 'DCI', 'N° Lot', 'Péremption', 'Qté au ' . $dateEtat, 'P.U. Achat', 'Valeur Achat (FCFA)', 'P.U. Vente', 'Valeur Vente (FCFA)'], ';');
        foreach ($donneesRapport as $r) {
            $q = (int)$r['qte_a_date'];
            fputcsv($out, [
                $r['code_barre'], $r['nom_commercial'] . ' ' . $r['dosage'], $r['dci'], $r['numero_lot'],
                $r['date_peremption'], $q, $r['prix_achat_unitaire'], $q * (float)$r['prix_achat_unitaire'],
                $r['prix_vente'], $q * (float)$r['prix_vente'],
            ], ';');
        }
        fclose($out);
        exit;
    }
}

// 2. Journal des ventes et Chiffre d'Affaires sur une période (EF-35)
$resumeVentes = ['nb' => 0, 'ca_ttc' => 0.0, 'remises' => 0.0, 'marge_brute' => 0.0];
if ($tab === 'ventes') {
    $stmt = $pdo->prepare(
        "SELECT v.*, u.nom_complet AS vendeur_nom, c.nom_complet AS client_nom,
                (SELECT COALESCE(SUM((vl.prix_unitaire - vl.prix_achat_unitaire) * (vl.quantite - vl.quantite_retournee) - vl.remise_ligne), 0)
                 FROM vente_lignes vl WHERE vl.vente_id = v.id) AS marge_vente
         FROM ventes v
         JOIN utilisateurs u ON u.id = v.utilisateur_id
         LEFT JOIN clients c ON c.id = v.client_id
         WHERE DATE(v.date_vente) BETWEEN :d1 AND :d2
           AND v.statut != 'annulee_par_retour'
         ORDER BY v.date_vente DESC"
    );
    $stmt->execute([':d1' => $dateDebut, ':d2' => $dateFin]);
    $donneesRapport = $stmt->fetchAll();

    foreach ($donneesRapport as $v) {
        $resumeVentes['nb']++;
        $resumeVentes['ca_ttc'] += (float)$v['montant_total_ttc'];
        $resumeVentes['remises'] += (float)$v['remise_globale'];
        $resumeVentes['marge_brute'] += (float)$v['marge_vente'] - (float)$v['remise_globale'];
    }

    if ($exportCsv) {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="journal_ventes_' . $dateDebut . '_' . $dateFin . '.csv"');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        fputcsv($out, ['N° Facture', 'Date', 'Client', 'Vendeur', 'Mode paiement', 'Sous-total', 'Remise', 'Montant TTC (FCFA)', 'Marge estimée'], ';');
        foreach ($donneesRapport as $v) {
            fputcsv($out, [
                $v['numero_facture'], $v['date_vente'], $v['client_nom'] ?: 'Comptoir', $v['vendeur_nom'],
                $v['mode_paiement'], $v['sous_total'], $v['remise_globale'], $v['montant_total_ttc'], $v['marge_vente'],
            ], ';');
        }
        fclose($out);
        exit;
    }
}

// 3. Produits périmés et proches de la péremption (EF-28)
if ($tab === 'peremptions') {
    $stmt = $pdo->prepare(
        "SELECT l.*, p.nom_commercial, p.dci, p.dosage, f.raison_sociale,
                DATEDIFF(l.date_peremption, CURDATE()) AS jours_restants
         FROM lots l
         JOIN produits p ON p.id = l.produit_id
         JOIN fournisseurs f ON f.id = l.fournisseur_id
         WHERE l.quantite_actuelle > 0
           AND (l.statut_lot = 'quarantaine' OR l.date_peremption <= DATE_ADD(CURDATE(), INTERVAL :j DAY))
         ORDER BY l.date_peremption ASC"
    );
    $stmt->execute([':j' => $seuilJours]);
    $donneesRapport = $stmt->fetchAll();
}

// 4. Produits en rupture ou sous le seuil minimal (EF-29)
if ($tab === 'ruptures') {
    $donneesRapport = $pdo->query(
        "SELECT p.*, c.nom AS categorie_nom,
                COALESCE(SUM(CASE WHEN l.statut_lot = 'disponible' AND l.date_peremption >= CURDATE() THEN l.quantite_actuelle ELSE 0 END), 0) AS stock_dispo
         FROM produits p
         LEFT JOIN categories c ON c.id = p.categorie_id
         LEFT JOIN lots l ON l.produit_id = p.id
         WHERE p.actif = 1
         GROUP BY p.id
         HAVING stock_dispo <= p.seuil_minimal
         ORDER BY stock_dispo ASC, p.nom_commercial ASC"
    )->fetchAll();
}

// 5. État des mouvements de substances réglementées sur une période (EF-23)
if ($tab === 'stupefiants') {
    $stmt = $pdo->prepare(
        "SELECT m.*, p.nom_commercial, p.dci, p.dosage, p.tableau_reglementaire, l.numero_lot, u.nom_complet AS operateur_nom
         FROM mouvements_stock m
         JOIN produits p ON p.id = m.produit_id
         JOIN lots l ON l.id = m.lot_id
         JOIN utilisateurs u ON u.id = m.utilisateur_id
         WHERE p.tableau_reglementaire IN ('tableau_1','tableau_2','tableau_3','tableau_4')
           AND DATE(m.date_mouvement) BETWEEN :d1 AND :d2
         ORDER BY m.date_mouvement DESC"
    );
    $stmt->execute([':d1' => $dateDebut, ':d2' => $dateFin]);
    $donneesRapport = $stmt->fetchAll();
}

$pageTitle = 'Rapports, États Réglementaires & Contrôles DPML';
$pageSubtitle = 'États valorisés, journal des ventes, ruptures, péremptions et substances classées exportables (EF-23 / EF-27 à EF-30 / EF-35 / ENF-12)';
require_once __DIR__ . '/includes/header.php';
?>

<!-- Onglets de navigation des rapports -->
<div class="card no-print">
    <div class="card-body" style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="rapports.php?tab=stock_date" class="btn <?= $tab === 'stock_date' ? 'btn-primary' : 'btn-outline' ?>">État du stock valorisé à date (EF-27)</a>
        <a href="rapports.php?tab=ventes" class="btn <?= $tab === 'ventes' ? 'btn-primary' : 'btn-outline' ?>">Journal des ventes et CA (EF-35)</a>
        <a href="rapports.php?tab=peremptions" class="btn <?= $tab === 'peremptions' ? 'btn-primary' : 'btn-outline' ?>">Périmés et pré-péremptions (EF-28)</a>
        <a href="rapports.php?tab=ruptures" class="btn <?= $tab === 'ruptures' ? 'btn-primary' : 'btn-outline' ?>">Ruptures et sous-seuils (EF-29)</a>
        <a href="rapports.php?tab=stupefiants" class="btn <?= $tab === 'stupefiants' ? 'btn-primary' : 'btn-outline' ?>">Mouvements stupéfiants (EF-23)</a>
    </div>
</div>

<?php if ($tab === 'stock_date'):
    $totalValAchat = 0.0;
    $totalValVente = 0.0;
    foreach ($donneesRapport as $r) {
        $totalValAchat += (int)$r['qte_a_date'] * (float)$r['prix_achat_unitaire'];
        $totalValVente += (int)$r['qte_a_date'] * (float)$r['prix_vente'];
    }
?>
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">État du stock valorisé au <?= formatDate($dateEtat) ?> (EF-27)</h2>
            <form method="get" class="filter-bar no-print">
                <input type="hidden" name="tab" value="stock_date">
                <input type="date" name="date_etat" value="<?= e($dateEtat) ?>" class="form-control" style="width:165px;">
                <button type="submit" class="btn btn-primary btn-sm">Calculer à cette date</button>
                <a href="rapports.php?tab=stock_date&date_etat=<?= e($dateEtat) ?>&export=csv" class="btn btn-outline btn-sm">Export CSV</a>
                <button type="button" class="btn btn-outline btn-sm" onclick="window.print()">Imprimer</button>
            </form>
        </div>
        <div class="card-body" style="background:var(--surface-subtle);border-bottom:1px solid var(--line-200);display:flex;gap:28px;flex-wrap:wrap;">
            <div><span class="text-muted">Valorisation au prix d'achat :</span> <strong style="font-size:15px;"><?= formatFCFA($totalValAchat) ?></strong></div>
            <div><span class="text-muted">Valorisation au prix public :</span> <strong style="font-size:15px;"><?= formatFCFA($totalValVente) ?></strong></div>
            <div><span class="text-muted">Marge potentielle brute :</span> <strong style="font-size:15px;"><?= formatFCFA($totalValVente - $totalValAchat) ?></strong></div>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Produit & DCI</th>
                        <th>N° Lot</th>
                        <th>Péremption</th>
                        <th class="text-right">Qté au <?= formatDate($dateEtat) ?></th>
                        <th class="text-right">P.U. Achat</th>
                        <th class="text-right">Valeur Achat</th>
                        <th class="text-right">Valeur Vente</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($donneesRapport as $r):
                        $q = (int)$r['qte_a_date'];
                    ?>
                    <tr>
                        <td>
                            <strong><?= e($r['nom_commercial']) ?></strong> <?= e($r['dosage']) ?>
                            <div class="text-muted"><?= e($r['dci'] ?: $r['forme']) ?></div>
                        </td>
                        <td class="font-mono"><?= e($r['numero_lot']) ?></td>
                        <td><?= formatDate($r['date_peremption']) ?></td>
                        <td class="text-right"><strong><?= $q ?></strong></td>
                        <td class="text-right"><?= formatFCFA($r['prix_achat_unitaire']) ?></td>
                        <td class="text-right"><strong><?= formatFCFA($q * (float)$r['prix_achat_unitaire']) ?></strong></td>
                        <td class="text-right"><?= formatFCFA($q * (float)$r['prix_vente']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php elseif ($tab === 'ventes'): ?>
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Journal des ventes et Chiffre d'Affaires du <?= formatDate($dateDebut) ?> au <?= formatDate($dateFin) ?> (EF-35)</h2>
            <form method="get" class="filter-bar no-print">
                <input type="hidden" name="tab" value="ventes">
                <input type="date" name="date_debut" value="<?= e($dateDebut) ?>" class="form-control" style="width:150px;">
                <input type="date" name="date_fin" value="<?= e($dateFin) ?>" class="form-control" style="width:150px;">
                <button type="submit" class="btn btn-primary btn-sm">Actualiser</button>
                <a href="rapports.php?tab=ventes&date_debut=<?= e($dateDebut) ?>&date_fin=<?= e($dateFin) ?>&export=csv" class="btn btn-outline btn-sm">Export CSV</a>
                <button type="button" class="btn btn-outline btn-sm" onclick="window.print()">Imprimer</button>
            </form>
        </div>
        <div class="card-body" style="background:var(--surface-subtle);border-bottom:1px solid var(--line-200);display:flex;gap:28px;flex-wrap:wrap;">
            <div><span class="text-muted">Nombre de factures :</span> <strong><?= (int)$resumeVentes['nb'] ?></strong></div>
            <div><span class="text-muted">Chiffre d'affaires TTC :</span> <strong style="font-size:15px;"><?= formatFCFA($resumeVentes['ca_ttc']) ?></strong></div>
            <div><span class="text-muted">Marge commerciale brute :</span> <strong style="font-size:15px;"><?= formatFCFA($resumeVentes['marge_brute']) ?></strong></div>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>N° Facture</th>
                        <th>Date</th>
                        <th>Client</th>
                        <th>Vendeur</th>
                        <th>Paiement</th>
                        <th class="text-right">Total TTC</th>
                        <th class="text-right">Marge brute</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($donneesRapport as $v): ?>
                        <tr>
                            <td class="font-mono"><a href="facture.php?id=<?= (int)$v['id'] ?>"><strong><?= e($v['numero_facture']) ?></strong></a></td>
                            <td><?= formatDate($v['date_vente'], true) ?></td>
                            <td><?= e($v['client_nom'] ?: 'Client comptoir') ?></td>
                            <td><?= e($v['vendeur_nom']) ?></td>
                            <td><?= e(strtoupper(str_replace('_', ' ', $v['mode_paiement']))) ?></td>
                            <td class="text-right"><strong><?= formatFCFA($v['montant_total_ttc']) ?></strong></td>
                            <td class="text-right"><?= formatFCFA((float)$v['marge_vente'] - (float)$v['remise_globale']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php elseif ($tab === 'peremptions'): ?>
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Lots périmés, en quarantaine et proches de la péremption (&le; <?= $seuilJours ?> jours — EF-28)</h2>
            <button type="button" class="btn btn-outline btn-sm no-print" onclick="window.print()">Imprimer l'état</button>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Produit & DCI</th>
                        <th>N° Lot</th>
                        <th>Fournisseur</th>
                        <th>Date péremption</th>
                        <th class="text-right">Qté immobilisée</th>
                        <th class="text-right">Valeur d'achat</th>
                        <th>Statut</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($donneesRapport as $lp): ?>
                        <tr>
                            <td><strong><?= e($lp['nom_commercial']) ?></strong> <?= e($lp['dosage']) ?><div class="text-muted"><?= e($lp['dci']) ?></div></td>
                            <td class="font-mono"><?= e($lp['numero_lot']) ?></td>
                            <td><?= e($lp['raison_sociale']) ?></td>
                            <td><?= formatDate($lp['date_peremption']) ?></td>
                            <td class="text-right"><strong><?= (int)$lp['quantite_actuelle'] ?></strong></td>
                            <td class="text-right"><?= formatFCFA((int)$lp['quantite_actuelle'] * (float)$lp['prix_achat_unitaire']) ?></td>
                            <td>
                                <?php if ($lp['statut_lot'] === 'quarantaine' || (int)$lp['jours_restants'] < 0): ?>
                                    <span class="badge badge-danger">Périmé / Quarantaine</span>
                                <?php else: ?>
                                    <span class="badge badge-warning">Expire dans <?= (int)$lp['jours_restants'] ?> j</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php elseif ($tab === 'ruptures'): ?>
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Produits en rupture ou sous le seuil minimal (EF-29)</h2>
            <div class="btn-group no-print">
                <a href="commandes.php?action=reappro" class="btn btn-primary btn-sm">Générer un bon de commande</a>
                <button type="button" class="btn btn-outline btn-sm" onclick="window.print()">Imprimer</button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Produit & DCI</th>
                        <th>Catégorie</th>
                        <th class="text-right">Stock disponible</th>
                        <th class="text-right">Seuil minimal</th>
                        <th class="text-right">Qté recommandée</th>
                        <th class="text-right">Coût réappro estimé</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($donneesRapport as $rp):
                        $qCmd = max(0, (int)$rp['seuil_maximal'] - (int)$rp['stock_dispo']);
                    ?>
                        <tr>
                            <td><strong><?= e($rp['nom_commercial']) ?></strong> <?= e($rp['dosage']) ?><div class="text-muted"><?= e($rp['dci']) ?></div></td>
                            <td><?= e($rp['categorie_nom'] ?: '—') ?></td>
                            <td class="text-right"><strong><?= (int)$rp['stock_dispo'] ?></strong></td>
                            <td class="text-right"><?= (int)$rp['seuil_minimal'] ?></td>
                            <td class="text-right"><strong><?= $qCmd ?></strong></td>
                            <td class="text-right"><?= formatFCFA($qCmd * (float)$rp['prix_achat']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php elseif ($tab === 'stupefiants'): ?>
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">État des mouvements de substances réglementées — Tableaux I à IV (EF-23)</h2>
            <form method="get" class="filter-bar no-print">
                <input type="hidden" name="tab" value="stupefiants">
                <input type="date" name="date_debut" value="<?= e($dateDebut) ?>" class="form-control" style="width:150px;">
                <input type="date" name="date_fin" value="<?= e($dateFin) ?>" class="form-control" style="width:150px;">
                <button type="submit" class="btn btn-primary btn-sm">Filtrer</button>
                <a href="ordonnancier.php" class="btn btn-outline btn-sm">Ouvrir l'ordonnancier complet</a>
                <button type="button" class="btn btn-outline btn-sm" onclick="window.print()">Imprimer pour inspection DPML</button>
            </form>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Date & Réf.</th>
                        <th>Substance & Tableau</th>
                        <th>Lot</th>
                        <th>Opération</th>
                        <th class="text-right">Variation</th>
                        <th class="text-right">Solde Lot</th>
                        <th>Pharmacien / Préposé</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$donneesRapport): ?>
                        <tr><td colspan="7" class="text-center text-muted">Aucun mouvement sur cette période.</td></tr>
                    <?php else: ?>
                        <?php foreach ($donneesRapport as $ms): ?>
                            <tr>
                                <td><strong class="font-mono"><?= e($ms['reference_mouvement']) ?></strong><div class="text-muted"><?= formatDate($ms['date_mouvement'], true) ?></div></td>
                                <td><strong><?= e($ms['nom_commercial']) ?></strong> <?= e($ms['dosage']) ?><div><span class="badge badge-danger"><?= e(labelTableau($ms['tableau_reglementaire'])) ?></span></div></td>
                                <td class="font-mono"><?= e($ms['numero_lot']) ?></td>
                                <td><?= e($ms['motif']) ?></td>
                                <td class="text-right"><strong><?= e($ms['sens']) ?><?= (int)$ms['quantite'] ?></strong></td>
                                <td class="text-right font-mono"><?= (int)$ms['stock_lot_apres'] ?></td>
                                <td><?= e($ms['operateur_nom']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
