<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireLogin();

$pdo = db();
$venteId = (int)($_GET['id'] ?? 0);
$format  = $_GET['format'] ?? 'a4';

// Traitement d'un retour client motivé (EF-09)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'retour_client') {
    verifyCsrf();
    requireRole(['admin', 'vendeur']);

    $ligneId  = (int)($_POST['vente_ligne_id'] ?? 0);
    $quantite = max(1, (int)($_POST['quantite_retour'] ?? 1));
    $motif    = trim((string)($_POST['motif_retour'] ?? ''));

    if ($motif === '') {
        setFlash('danger', 'EF-09 : Un motif est obligatoire pour enregistrer un retour client.');
        header('Location: facture.php?id=' . $venteId);
        exit;
    }

    $pdo->beginTransaction();
    try {
        $stL = $pdo->prepare(
            'SELECT vl.*, v.numero_facture, l.numero_lot, l.quantite_actuelle, l.date_peremption, l.statut_lot
             FROM vente_lignes vl
             JOIN ventes v ON v.id = vl.vente_id
             JOIN lots l ON l.id = vl.lot_id
             WHERE vl.id = :id AND vl.vente_id = :vid FOR UPDATE'
        );
        $stL->execute([':id' => $ligneId, ':vid' => $venteId]);
        $lg = $stL->fetch();
        if (!$lg) {
            throw new RuntimeException('Ligne de facture introuvable.');
        }

        $restantRetournable = (int)$lg['quantite'] - (int)$lg['quantite_retournee'];
        if ($quantite > $restantRetournable) {
            throw new RuntimeException('Quantité de retour supérieure à la quantité délivrée restante (' . $restantRetournable . ').');
        }

        $avant = (int)$lg['quantite_actuelle'];
        $apres = $avant + $quantite;
        $estPerime = ($lg['date_peremption'] < date('Y-m-d'));
        $nouveauStatutLot = $estPerime ? 'quarantaine' : 'disponible';

        $pdo->prepare('UPDATE lots SET quantite_actuelle = :q, statut_lot = :st WHERE id = :id')
            ->execute([':q' => $apres, ':st' => $nouveauStatutLot, ':id' => $lg['lot_id']]);

        $pdo->prepare('UPDATE vente_lignes SET quantite_retournee = quantite_retournee + :q WHERE id = :id')
            ->execute([':q' => $quantite, ':id' => $ligneId]);

        // Recalculer le statut de la facture
        $stTot = $pdo->prepare('SELECT SUM(quantite) AS q, SUM(quantite_retournee) AS r FROM vente_lignes WHERE vente_id = :vid');
        $stTot->execute([':vid' => $venteId]);
        $t = $stTot->fetch();
        $stVente = ((int)$t['r'] >= (int)$t['q']) ? 'annulee_par_retour' : 'avoir_partiel';
        $pdo->prepare('UPDATE ventes SET statut = :st WHERE id = :vid')->execute([':st' => $stVente, ':vid' => $venteId]);

        enregistrerMouvement([
            'type_mouvement'  => 'retour_client',
            'sens'            => '+',
            'produit_id'      => (int)$lg['produit_id'],
            'lot_id'          => (int)$lg['lot_id'],
            'quantite'        => $quantite,
            'stock_lot_avant' => $avant,
            'stock_lot_apres' => $apres,
            'prix_unitaire'   => (float)$lg['prix_unitaire'],
            'utilisateur_id'  => (int)currentUser()['id'],
            'vente_id'        => $venteId,
            'motif'           => 'Retour client sur ' . $lg['numero_facture'] . ' : ' . $motif,
        ]);

        auditLog('RETOUR_CLIENT', 'facturation', 'Retour client sur facture ' . $lg['numero_facture'] . ' (' . $quantite . ' u.) : ' . $motif, 'vente', $venteId);
        $pdo->commit();
        setFlash('success', 'Retour client enregistré et stock du lot ' . $lg['numero_lot'] . ' mis à jour.');
    } catch (Throwable $e) {
        $pdo->rollBack();
        setFlash('danger', $e->getMessage());
    }
    header('Location: facture.php?id=' . $venteId);
    exit;
}

$stmt = $pdo->prepare(
    'SELECT v.*, u.nom_complet AS vendeur_nom, c.nom_complet AS client_nom, c.code_client, c.telephone AS client_tel, c.adresse AS client_adr
     FROM ventes v
     JOIN utilisateurs u ON u.id = v.utilisateur_id
     LEFT JOIN clients c ON c.id = v.client_id
     WHERE v.id = :id'
);
$stmt->execute([':id' => $venteId]);
$vente = $stmt->fetch();

if (!$vente) {
    setFlash('danger', 'Facture introuvable.');
    header('Location: index.php');
    exit;
}

$stLignes = $pdo->prepare(
    'SELECT vl.*, p.nom_commercial, p.dci, p.forme, p.dosage, l.numero_lot, l.date_peremption
     FROM vente_lignes vl
     JOIN produits p ON p.id = vl.produit_id
     JOIN lots l ON l.id = vl.lot_id
     WHERE vl.vente_id = :id'
);
$stLignes->execute([':id' => $venteId]);
$lignes = $stLignes->fetchAll();

$pageTitle = 'Facture ' . $vente['numero_facture'];
$pageSubtitle = 'Facturation détaillée rattachée aux lots FEFO et impression reçu client (EF-32 / EF-34)';
require_once __DIR__ . '/includes/header.php';
?>

<div class="card no-print">
    <div class="card-body" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <div class="btn-group">
            <a href="ventes.php" class="btn btn-primary">Nouvelle vente</a>
            <a href="facture.php?id=<?= (int)$vente['id'] ?>&format=a4" class="btn <?= $format === 'a4' ? 'btn-secondary' : 'btn-outline' ?>">Format Facture A4</a>
            <a href="facture.php?id=<?= (int)$vente['id'] ?>&format=ticket" class="btn <?= $format === 'ticket' ? 'btn-secondary' : 'btn-outline' ?>">Format Ticket 80 mm</a>
        </div>
        <button type="button" class="btn btn-primary" onclick="window.print()">Imprimer la facture / le reçu</button>
    </div>
</div>

<div class="card" style="<?= $format === 'ticket' ? 'max-width:380px;margin:0 auto;' : '' ?>">
    <div class="card-body">
        <!-- En-tête Officine -->
        <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:16px;padding-bottom:14px;border-bottom:1px solid var(--line-300);margin-bottom:16px;">
            <div>
                <div style="font-size:16.5px;font-weight:700;color:var(--ink-900);"><?= e(getParametre('nom_officine', 'Pharmacie Centrale Cameroun')) ?></div>
                <div class="text-muted"><?= e(getParametre('adresse_officine', 'Avenue Kennedy, Yaoundé — Cameroun')) ?></div>
                <div class="text-muted">Tél : <?= e(getParametre('telephone_officine', '+237 222 23 45 67')) ?> • NIU : <?= e(getParametre('niu_officine', 'M012600045892A')) ?></div>
                <div class="text-muted">Titulaire : <?= e(getParametre('pharmacien_titulaire', 'Dr. Pharmacien Titulaire')) ?></div>
            </div>
            <div style="text-align:right;">
                <div style="font-size:15.5px;font-weight:700;color:var(--ink-900);">FACTURE / REÇU N° <?= e($vente['numero_facture']) ?></div>
                <div>Date : <strong><?= formatDate($vente['date_vente'], true) ?></strong></div>
                <div>Client : <strong><?= e($vente['client_nom'] ?: 'Client comptoir') ?></strong></div>
                <?php if ($vente['numero_ordonnance']): ?>
                    <div class="text-muted">Ordonnance : <?= e($vente['numero_ordonnance']) ?> (<?= e($vente['nom_prescripteur']) ?>)</div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Lignes détaillées rattachées aux lots (EF-34) -->
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Désignation & DCI</th>
                        <th>Lot & Péremption</th>
                        <th class="text-right">Qté</th>
                        <th class="text-right">P.U.</th>
                        <th class="text-right">Remise</th>
                        <th class="text-right">Total TTC</th>
                        <?php if (hasRole(['admin', 'vendeur']) && $format !== 'ticket'): ?>
                            <th class="text-right no-print">Retour (EF-09)</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lignes as $lg):
                        $retournable = (int)$lg['quantite'] - (int)$lg['quantite_retournee'];
                    ?>
                    <tr>
                        <td>
                            <strong><?= e($lg['nom_commercial']) ?></strong> <?= e($lg['dosage']) ?>
                            <div class="text-muted"><?= e($lg['dci'] ?: $lg['forme']) ?></div>
                        </td>
                        <td class="font-mono" style="font-size:12px;">
                            <?= e($lg['numero_lot']) ?><br>
                            <span class="text-muted">Exp: <?= formatDate($lg['date_peremption']) ?></span>
                        </td>
                        <td class="text-right">
                            <strong><?= (int)$lg['quantite'] ?></strong>
                            <?php if ((int)$lg['quantite_retournee'] > 0): ?>
                                <div class="badge badge-warning">-<?= (int)$lg['quantite_retournee'] ?> retourné</div>
                            <?php endif; ?>
                        </td>
                        <td class="text-right"><?= formatFCFA($lg['prix_unitaire']) ?></td>
                        <td class="text-right"><?= formatFCFA($lg['remise_ligne']) ?></td>
                        <td class="text-right"><strong><?= formatFCFA($lg['total_ligne']) ?></strong></td>
                        <?php if (hasRole(['admin', 'vendeur']) && $format !== 'ticket'): ?>
                        <td class="text-right no-print">
                            <?php if ($retournable > 0): ?>
                                <button type="button" class="btn btn-outline btn-sm"
                                    onclick="document.getElementById('ret_ligne_id').value=<?= (int)$lg['id'] ?>; document.getElementById('ret_max').max=<?= $retournable ?>; openModal('modalRetourClient');">
                                    Retourner
                                </button>
                            <?php else: ?>
                                <span class="text-muted">Retourné</span>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Récapitulatif financier -->
        <div style="display:flex;justify-content:flex-end;margin-top:16px;">
            <div style="min-width:280px;background:var(--surface-subtle);padding:14px 18px;border-radius:var(--radius);border:1px solid var(--line-300);">
                <div style="display:flex;justify-content:space-between;margin-bottom:4px;">
                    <span>Sous-total :</span>
                    <strong><?= formatFCFA($vente['sous_total']) ?></strong>
                </div>
                <?php if ((float)$vente['remise_globale'] > 0): ?>
                <div style="display:flex;justify-content:space-between;margin-bottom:4px;">
                    <span>Remise globale :</span>
                    <span>- <?= formatFCFA($vente['remise_globale']) ?></span>
                </div>
                <?php endif; ?>
                <div style="display:flex;justify-content:space-between;font-size:15px;font-weight:700;color:var(--ink-900);padding-top:6px;border-top:1px solid var(--line-300);">
                    <span>TOTAL TTC :</span>
                    <span><?= formatFCFA($vente['montant_total_ttc']) ?></span>
                </div>
                <div style="display:flex;justify-content:space-between;font-size:12px;color:var(--ink-600);margin-top:6px;">
                    <span>Mode : <?= e(strtoupper(str_replace('_', ' ', $vente['mode_paiement']))) ?></span>
                    <span>Reçu : <?= formatFCFA($vente['montant_recu']) ?></span>
                </div>
                <div style="display:flex;justify-content:space-between;font-size:12px;color:var(--ink-600);">
                    <span>Monnaie rendue :</span>
                    <span><?= formatFCFA($vente['monnaie_rendue']) ?></span>
                </div>
            </div>
        </div>

        <div style="margin-top:18px;text-align:center;font-size:11.5px;color:var(--ink-500);border-top:1px solid var(--line-200);padding-top:10px;">
            Servi par <?= e($vente['vendeur_nom']) ?> • Conservez vos médicaments hors de portée des enfants.
        </div>
    </div>
</div>

<?php if (hasRole(['admin', 'vendeur'])): ?>
<div class="modal-backdrop no-print" id="modalRetourClient">
    <div class="modal-dialog" style="max-width:460px;">
        <div class="modal-header">
            <h3 class="card-title">Retour client avec motif (EF-09)</h3>
            <button type="button" class="alert-close" onclick="closeModal('modalRetourClient')">×</button>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="retour_client">
            <input type="hidden" name="vente_ligne_id" id="ret_ligne_id" value="">
            <div class="modal-body">
                <div class="form-group">
                    <label>Quantité retournée *</label>
                    <input type="number" min="1" id="ret_max" name="quantite_retour" class="form-control" required value="1">
                </div>
                <div class="form-group">
                    <label>Motif du retour (obligatoire — EF-09) *</label>
                    <textarea name="motif_retour" class="form-control" rows="2" required placeholder="Ex: Erreur de dosage signalée immédiatement au comptoir, boîte scellée intacte..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalRetourClient')">Annuler</button>
                <button type="submit" class="btn btn-warning">Valider le retour en stock</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
