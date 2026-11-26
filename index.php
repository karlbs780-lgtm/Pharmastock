<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireLogin();

$pageTitle = 'Tableau de bord de l\'officine';
$pageSubtitle = 'Pilotage temps réel des stocks, alertes FEFO, péremptions et ventes (EF-30)';

$pdo = db();
$indic = getIndicateursGlobaux();

// Chiffre d'affaires du mois en cours
$caMois = (float)$pdo->query(
    "SELECT COALESCE(SUM(montant_total_ttc), 0) FROM ventes
     WHERE YEAR(date_vente) = YEAR(CURDATE()) AND MONTH(date_vente) = MONTH(CURDATE())
       AND statut != 'annulee_par_retour'"
)->fetchColumn();

$nbVentesJour = (int)$pdo->query(
    "SELECT COUNT(*) FROM ventes WHERE DATE(date_vente) = CURDATE() AND statut != 'annulee_par_retour'"
)->fetchColumn();

$nbProduitsActifs = (int)$pdo->query("SELECT COUNT(*) FROM produits WHERE actif = 1")->fetchColumn();
$nbOrdonnancier = (int)$pdo->query("SELECT COUNT(*) FROM ordonnancier")->fetchColumn();

// Liste des produits en rupture ou sous le seuil minimal (RG-07 / EF-29)
$produitsAlerte = $pdo->query(
    "SELECT p.id, p.nom_commercial, p.dci, p.forme, p.dosage, p.seuil_minimal, p.seuil_maximal,
            COALESCE(SUM(CASE WHEN l.statut_lot = 'disponible' AND l.date_peremption >= CURDATE() THEN l.quantite_actuelle ELSE 0 END), 0) AS stock_dispo
     FROM produits p
     LEFT JOIN lots l ON l.produit_id = p.id
     WHERE p.actif = 1
     GROUP BY p.id
     HAVING stock_dispo <= p.seuil_minimal
     ORDER BY stock_dispo ASC, p.nom_commercial ASC
     LIMIT 8"
)->fetchAll();

// Lots proches de la péremption ou en quarantaine (RG-05 / RG-06 / EF-28)
$stmtLotsAlerte = $pdo->prepare(
    "SELECT l.*, p.nom_commercial, p.forme, p.dosage,
            DATEDIFF(l.date_peremption, CURDATE()) AS jours_restants
     FROM lots l
     JOIN produits p ON p.id = l.produit_id
     WHERE l.quantite_actuelle > 0
       AND (l.statut_lot = 'quarantaine' OR l.date_peremption <= DATE_ADD(CURDATE(), INTERVAL :jours DAY))
     ORDER BY l.date_peremption ASC
     LIMIT 8"
);
$stmtLotsAlerte->execute([':jours' => $indic['seuil_jours_peremption']]);
$lotsAlerte = $stmtLotsAlerte->fetchAll();

// Dernières ventes
$dernieresVentes = $pdo->query(
    "SELECT v.*, u.nom_complet AS vendeur_nom, c.nom_complet AS client_nom
     FROM ventes v
     JOIN utilisateurs u ON u.id = v.utilisateur_id
     LEFT JOIN clients c ON c.id = v.client_id
     ORDER BY v.date_vente DESC
     LIMIT 6"
)->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>

<!-- Barre d'actions rapides -->
<div class="card">
    <div class="card-body" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
        <div>
            <strong style="font-size:14px;color:var(--ink-900);">Session active : <?= e(currentUser()['nom_complet']) ?></strong>
            <div class="text-muted">Application stricte de la règle de sortie FEFO et du contrôle d'homologation AMM.</div>
        </div>
        <div class="btn-group">
            <?php if (hasRole(['admin', 'vendeur'])): ?>
                <a href="ventes.php" class="btn btn-primary">Nouvelle vente</a>
            <?php endif; ?>
            <?php if (hasRole(['admin', 'magasinier'])): ?>
                <a href="livraisons.php?action=nouvelle" class="btn btn-secondary">Réceptionner un BL</a>
                <a href="commandes.php?action=reappro" class="btn btn-outline">Proposition de réapprovisionnement</a>
            <?php endif; ?>
            <a href="ordonnancier.php" class="btn btn-outline">Ordonnancier (<?= $nbOrdonnancier ?>)</a>
            <a href="rapports.php" class="btn btn-outline">États et exports</a>
        </div>
    </div>
</div>

<!-- Grille des indicateurs clés -->
<div class="kpi-grid">
    <div class="kpi-card">
        <div class="kpi-label">Chiffre d'affaires du jour</div>
        <div class="kpi-value"><?= formatFCFA($indic['ca_jour']) ?></div>
        <div class="kpi-sub"><?= $nbVentesJour ?> vente(s) du jour • Cumul mois : <?= formatFCFA($caMois) ?></div>
    </div>

    <div class="kpi-card">
        <div class="kpi-label">Valeur du stock vendable</div>
        <div class="kpi-value"><?= formatFCFA($indic['valeur_stock_achat']) ?></div>
        <div class="kpi-sub"><?= $nbProduitsActifs ?> références actives au catalogue</div>
    </div>

    <div class="kpi-card">
        <div class="kpi-label">Seuils minimaux atteints</div>
        <div class="kpi-value"><?= (int)$indic['nb_sous_seuil'] ?> produit(s)</div>
        <div class="kpi-sub">Stock disponible inférieur ou égal au seuil (RG-07)</div>
    </div>

    <div class="kpi-card">
        <div class="kpi-label">Péremptions et quarantaine</div>
        <div class="kpi-value"><?= (int)$indic['nb_proches_peremption'] ?> proches / <?= (int)$indic['nb_quarantaine'] ?> bloqués</div>
        <div class="kpi-sub">Seuil de pré-péremption : <?= (int)$indic['seuil_jours_peremption'] ?> jours (RG-05 / RG-06)</div>
    </div>
</div>

<div class="grid-2">
    <!-- Produits sous le seuil minimal -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Ruptures et seuils minimaux atteints (EF-17)</h2>
            <a href="commandes.php?action=reappro" class="btn btn-outline btn-sm">Générer un BC</a>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Produit (DCI)</th>
                        <th class="text-right">Dispo</th>
                        <th class="text-right">Seuil min</th>
                        <th>État</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$produitsAlerte): ?>
                        <tr><td colspan="4" class="text-center text-muted">Aucune alerte de stock bas actuellement.</td></tr>
                    <?php else: ?>
                        <?php foreach ($produitsAlerte as $pa): ?>
                            <tr>
                                <td>
                                    <strong><?= e($pa['nom_commercial']) ?></strong> <?= e($pa['dosage']) ?>
                                    <div class="text-muted"><?= e($pa['dci'] ?: $pa['forme']) ?></div>
                                </td>
                                <td class="text-right"><strong><?= (int)$pa['stock_dispo'] ?></strong></td>
                                <td class="text-right"><?= (int)$pa['seuil_minimal'] ?></td>
                                <td>
                                    <?php if ((int)$pa['stock_dispo'] === 0): ?>
                                        <span class="badge badge-danger">Rupture</span>
                                    <?php else: ?>
                                        <span class="badge badge-warning">Sous seuil</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Lots périmés ou proches de la péremption -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Surveillance des lots et péremptions (EF-13 / EF-14)</h2>
            <a href="lots.php" class="btn btn-outline btn-sm">Voir tous les lots</a>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Produit / Lot</th>
                        <th>Péremption</th>
                        <th class="text-right">Qté</th>
                        <th>Statut</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$lotsAlerte): ?>
                        <tr><td colspan="4" class="text-center text-muted">Aucun lot périmé ou proche de la péremption.</td></tr>
                    <?php else: ?>
                        <?php foreach ($lotsAlerte as $la): ?>
                            <tr>
                                <td>
                                    <strong><?= e($la['nom_commercial']) ?></strong>
                                    <div class="text-muted font-mono">Lot: <?= e($la['numero_lot']) ?></div>
                                </td>
                                <td><?= formatDate($la['date_peremption']) ?></td>
                                <td class="text-right"><strong><?= (int)$la['quantite_actuelle'] ?></strong></td>
                                <td>
                                    <?php if ($la['statut_lot'] === 'quarantaine' || (int)$la['jours_restants'] < 0): ?>
                                        <span class="badge badge-danger">Quarantaine (Bloqué)</span>
                                    <?php else: ?>
                                        <span class="badge badge-warning">J-<?= (int)$la['jours_restants'] ?> (Priorité FEFO)</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Dernières ventes enregistrées -->
<div class="card">
    <div class="card-header">
        <h2 class="card-title">Dernières factures et délivrances clients (EF-31)</h2>
        <a href="rapports.php?tab=ventes" class="btn btn-outline btn-sm">Journal des ventes</a>
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>N° Facture</th>
                    <th>Date & Heure</th>
                    <th>Client</th>
                    <th>Servi par</th>
                    <th>Paiement</th>
                    <th class="text-right">Montant TTC</th>
                    <th class="text-right">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$dernieresVentes): ?>
                    <tr><td colspan="7" class="text-center text-muted">Aucune vente enregistrée pour le moment.</td></tr>
                <?php else: ?>
                    <?php foreach ($dernieresVentes as $v): ?>
                        <tr>
                            <td class="font-mono"><strong><?= e($v['numero_facture']) ?></strong></td>
                            <td><?= formatDate($v['date_vente'], true) ?></td>
                            <td><?= e($v['client_nom'] ?: 'Client comptoir') ?></td>
                            <td><?= e($v['vendeur_nom']) ?></td>
                            <td><span class="badge badge-neutral"><?= e(strtoupper(str_replace('_', ' ', $v['mode_paiement']))) ?></span></td>
                            <td class="text-right"><strong><?= formatFCFA($v['montant_total_ttc']) ?></strong></td>
                            <td class="text-right">
                                <a href="facture.php?id=<?= (int)$v['id'] ?>" class="btn btn-outline btn-sm">Facture / Reçu</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
