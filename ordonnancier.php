<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireLogin();

$pdo = db();

// Écriture complémentaire rectificative sur l'ordonnancier (RG-09 : jamais de modification ni suppression)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rectifier_ordonnancier') {
    verifyCsrf();
    requireRole(['admin']);

    $parentId = (int)($_POST['ecriture_parent_id'] ?? 0);
    $justif   = trim((string)($_POST['justification_rectification'] ?? ''));
    $nomPat   = trim((string)($_POST['nom_patient'] ?? ''));
    $cniPat   = trim((string)($_POST['piece_identite_patient'] ?? ''));
    $presc    = trim((string)($_POST['nom_prescripteur'] ?? ''));
    $ordreP   = trim((string)($_POST['numero_ordre_prescripteur'] ?? ''));

    if ($justif === '' || $nomPat === '' || $presc === '') {
        setFlash('danger', 'Veuillez remplir tous les champs de l\'écriture complémentaire.');
        header('Location: ordonnancier.php');
        exit;
    }

    $stP = $pdo->prepare('SELECT * FROM ordonnancier WHERE id = :id');
    $stP->execute([':id' => $parentId]);
    $orig = $stP->fetch();

    if ($orig) {
        $newId = enregistrerOrdonnancier([
            'vente_id'                    => $orig['vente_id'],
            'produit_id'                  => (int)$orig['produit_id'],
            'lot_id'                      => (int)$orig['lot_id'],
            'tableau_reglementaire'       => $orig['tableau_reglementaire'],
            'quantite_delivree'           => (int)$orig['quantite_delivree'],
            'numero_ordonnance'           => $orig['numero_ordonnance'],
            'date_ordonnance'             => $orig['date_ordonnance'],
            'nom_prescripteur'            => $presc,
            'qualite_prescripteur'        => $orig['qualite_prescripteur'],
            'numero_ordre_prescripteur'   => $ordreP,
            'etablissement_prescripteur'  => $orig['etablissement_prescripteur'],
            'nom_patient'                 => $nomPat,
            'piece_identite_patient'      => $cniPat,
            'adresse_patient'             => $orig['adresse_patient'],
            'age_patient'                 => $orig['age_patient'],
            'utilisateur_id'              => (int)currentUser()['id'],
            'type_ecriture'               => 'rectification_complementaire',
            'ecriture_parent_id'          => $parentId,
            'justification_rectification' => 'Rectification de ' . $orig['numero_ordre_registre'] . ' : ' . $justif,
        ]);
        auditLog('RECTIFICATION_ORDONNANCIER', 'conformite_dpml', 'Écriture complémentaire ordonnancier #' . $newId, 'ordonnancier', $newId);
        setFlash('success', 'Écriture complémentaire inscrite au registre sans altérer l\'entrée initiale (RG-09).');
    }
    header('Location: ordonnancier.php');
    exit;
}

$dateDebut = $_GET['date_debut'] ?? date('Y-01-01');
$dateFin   = $_GET['date_fin'] ?? date('Y-m-d');
$tableau   = $_GET['tableau'] ?? '';

$where = ['DATE(o.date_delivrance) BETWEEN :d1 AND :d2'];
$params = [':d1' => $dateDebut, ':d2' => $dateFin];
if ($tableau !== '') {
    $where[] = 'o.tableau_reglementaire = :tab';
    $params[':tab'] = $tableau;
}

$stmt = $pdo->prepare(
    'SELECT o.*, p.nom_commercial, p.dci, p.dosage, p.forme, l.numero_lot, u.nom_complet AS pharmacien_nom, v.numero_facture
     FROM ordonnancier o
     JOIN produits p ON p.id = o.produit_id
     JOIN lots l ON l.id = o.lot_id
     JOIN utilisateurs u ON u.id = o.utilisateur_id
     LEFT JOIN ventes v ON v.id = o.vente_id
     WHERE ' . implode(' AND ', $where) . '
     ORDER BY o.id DESC'
);
$stmt->execute($params);
$registres = $stmt->fetchAll();

// Export CSV réglementaire DPML (EF-23 / ENF-12)
if (($_GET['export'] ?? '') === 'csv') {
    auditLog('EXPORT_ORDONNANCIER', 'conformite_dpml', 'Export CSV de l\'ordonnancier (' . $dateDebut . ' au ' . $dateFin . ')');
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="ordonnancier_dpml_' . $dateDebut . '_' . $dateFin . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['N° Registre', 'Date délivrance', 'Tableau', 'Produit', 'DCI', 'N° Lot', 'Qté', 'N° Ordonnance', 'Prescripteur', 'N° ONMC', 'Patient', 'CNI Patient', 'Adresse Patient', 'Délivré par', 'Fin conservation (10 ans)', 'Hash SHA-256'], ';');
    foreach ($registres as $r) {
        fputcsv($out, [
            $r['numero_ordre_registre'],
            $r['date_delivrance'],
            labelTableau($r['tableau_reglementaire']),
            $r['nom_commercial'] . ' ' . $r['dosage'],
            $r['dci'],
            $r['numero_lot'],
            $r['quantite_delivree'],
            $r['numero_ordonnance'],
            $r['nom_prescripteur'],
            $r['numero_ordre_prescripteur'],
            $r['nom_patient'],
            $r['piece_identite_patient'],
            $r['adresse_patient'],
            $r['pharmacien_nom'],
            $r['date_fin_conservation'],
            $r['hash_integrite'],
        ], ';');
    }
    fclose($out);
    exit;
}

// Vérification de la chaîne SHA-256 de l'ordonnancier
$allOrd = $pdo->query('SELECT * FROM ordonnancier ORDER BY id ASC')->fetchAll();
$ordIntegre = true;
$prevH = str_repeat('0', 64);
foreach ($allOrd as $ro) {
    $exp = hash('sha256', implode('|', [
        $prevH,
        $ro['numero_ordre_registre'],
        (int)$ro['produit_id'],
        (int)$ro['lot_id'],
        (int)$ro['quantite_delivree'],
        $ro['numero_ordonnance'],
        $ro['nom_prescripteur'],
        $ro['nom_patient'],
        (int)$ro['utilisateur_id'],
    ]));
    if (!hash_equals($exp, $ro['hash_integrite'])) {
        $ordIntegre = false;
        break;
    }
    $prevH = $ro['hash_integrite'];
}

$pageTitle = 'Ordonnancier Électronique des Substances Réglementées';
$pageSubtitle = 'Registre officiel Loi n° 97/019 du 7 août 1997 — Non modifiable et conservé 10 ans (EF-20 à EF-23 / RG-08 à RG-10)';
require_once __DIR__ . '/includes/header.php';
?>

<div class="card">
    <div class="card-body" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:14px;">
        <form method="get" class="filter-bar">
            <div class="form-group">
                <label>Période du</label>
                <input type="date" name="date_debut" value="<?= e($dateDebut) ?>" class="form-control">
            </div>
            <div class="form-group">
                <label>Au</label>
                <input type="date" name="date_fin" value="<?= e($dateFin) ?>" class="form-control">
            </div>
            <div class="form-group">
                <label>Tableau (Loi 97/019)</label>
                <select name="tableau" class="form-control">
                    <option value="">Tous les tableaux réglementés</option>
                    <option value="tableau_1" <?= $tableau === 'tableau_1' ? 'selected' : '' ?>>Tableau I — Stupéfiants</option>
                    <option value="tableau_2" <?= $tableau === 'tableau_2' ? 'selected' : '' ?>>Tableau II — Psychotropes</option>
                    <option value="tableau_3" <?= $tableau === 'tableau_3' ? 'selected' : '' ?>>Tableau III</option>
                    <option value="tableau_4" <?= $tableau === 'tableau_4' ? 'selected' : '' ?>>Tableau IV — Précurseurs</option>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Filtrer l'état (EF-23)</button>
            <a href="ordonnancier.php?date_debut=<?= e($dateDebut) ?>&date_fin=<?= e($dateFin) ?>&tableau=<?= e($tableau) ?>&export=csv" class="btn btn-outline no-print">Exporter CSV DPML</a>
            <button type="button" class="btn btn-outline no-print" onclick="window.print()">Imprimer le registre</button>
        </form>

        <div>
            <?php if ($ordIntegre): ?>
                <span class="badge badge-success">Registre scellé SHA-256 (conservation légale 10 ans)</span>
            <?php else: ?>
                <span class="badge badge-danger">Alerte d'intégrité du registre</span>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>N° Ordre & Date</th>
                    <th>Substance & Lot</th>
                    <th class="text-right">Qté</th>
                    <th>Prescripteur & Ordonnance</th>
                    <th>Patient & Identité (RG-08)</th>
                    <th>Pharmacien & Archivage</th>
                    <?php if (hasRole('admin')): ?><th class="text-right no-print">RG-09</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (!$registres): ?>
                    <tr><td colspan="7" class="text-center text-muted">Aucune délivrance de substance réglementée sur cette période.</td></tr>
                <?php else: ?>
                    <?php foreach ($registres as $r): ?>
                        <tr>
                            <td>
                                <strong class="font-mono"><?= e($r['numero_ordre_registre']) ?></strong>
                                <div class="text-muted"><?= formatDate($r['date_delivrance'], true) ?></div>
                                <?php if ($r['type_ecriture'] === 'rectification_complementaire'): ?>
                                    <span class="badge badge-warning">Écriture complémentaire</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <strong><?= e($r['nom_commercial']) ?></strong> <?= e($r['dosage']) ?>
                                <div class="text-muted"><?= e($r['dci']) ?> • Lot <span class="font-mono"><?= e($r['numero_lot']) ?></span></div>
                                <span class="badge badge-danger"><?= e(labelTableau($r['tableau_reglementaire'])) ?></span>
                            </td>
                            <td class="text-right"><strong style="font-size:15px;"><?= (int)$r['quantite_delivree'] ?></strong></td>
                            <td>
                                <strong><?= e($r['nom_prescripteur']) ?></strong> (<?= e($r['numero_ordre_prescripteur']) ?>)
                                <div class="text-muted">Ord. <?= e($r['numero_ordonnance']) ?> du <?= formatDate($r['date_ordonnance']) ?></div>
                                <?php if ($r['etablissement_prescripteur']): ?>
                                    <div class="text-muted"><?= e($r['etablissement_prescripteur']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <strong><?= e($r['nom_patient']) ?></strong>
                                <div class="text-muted font-mono">CNI: <?= e($r['piece_identite_patient']) ?></div>
                                <div class="text-muted"><?= e($r['adresse_patient']) ?></div>
                                <?php if ($r['justification_rectification']): ?>
                                    <div class="text-muted"><?= e($r['justification_rectification']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div><?= e($r['pharmacien_nom']) ?></div>
                                <div class="text-muted">Archivé jusqu'au <?= formatDate($r['date_fin_conservation']) ?></div>
                                <div class="text-muted font-mono">SHA: <?= e(substr($r['hash_integrite'], 0, 12)) ?>…</div>
                            </td>
                            <?php if (hasRole('admin')): ?>
                            <td class="text-right no-print">
                                <button type="button" class="btn btn-outline btn-sm"
                                    onclick="ouvrirRectifOrd(<?= (int)$r['id'] ?>, '<?= e(addslashes($r['numero_ordre_registre'])) ?>', '<?= e(addslashes($r['nom_patient'])) ?>', '<?= e(addslashes($r['piece_identite_patient'])) ?>', '<?= e(addslashes($r['nom_prescripteur'])) ?>', '<?= e(addslashes($r['numero_ordre_prescripteur'])) ?>')">
                                    Annoter
                                </button>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if (hasRole('admin')): ?>
<div class="modal-backdrop" id="modalRectifOrd">
    <div class="modal-dialog" style="max-width:520px;">
        <div class="modal-header">
            <h3 class="card-title">Écriture complémentaire (<span id="ro_num"></span>)</h3>
            <button type="button" class="alert-close" onclick="closeModal('modalRectifOrd')">×</button>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="rectifier_ordonnancier">
            <input type="hidden" name="ecriture_parent_id" id="ro_id" value="">
            <div class="modal-body">
                <p class="text-muted">L'entrée initiale reste scellée conformément à la Loi n° 97/019 (EF-22 / RG-09). Cette inscription ajoute une ligne rectificative chaînée.</p>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Nom corrigé du Patient *</label>
                        <input type="text" name="nom_patient" id="ro_pat" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label>CNI corrigée du Patient *</label>
                        <input type="text" name="piece_identite_patient" id="ro_cni" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label>Nom du Prescripteur *</label>
                        <input type="text" name="nom_prescripteur" id="ro_presc" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label>N° Ordre (ONMC) *</label>
                        <input type="text" name="numero_ordre_prescripteur" id="ro_ordre" class="form-control" required>
                    </div>
                </div>
                <div class="form-group">
                    <label>Justification réglementaire de l'écriture complémentaire *</label>
                    <textarea name="justification_rectification" class="form-control" rows="2" required placeholder="Ex: Correction orthographique numéro CNI sur présentation de l'original..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalRectifOrd')">Annuler</button>
                <button type="submit" class="btn btn-primary">Inscrire l'écriture complémentaire</button>
            </div>
        </form>
    </div>
</div>
<script>
function ouvrirRectifOrd(id, num, pat, cni, presc, ordre) {
    document.getElementById('ro_id').value = id;
    document.getElementById('ro_num').textContent = num;
    document.getElementById('ro_pat').value = pat;
    document.getElementById('ro_cni').value = cni;
    document.getElementById('ro_presc').value = presc;
    document.getElementById('ro_ordre').value = ordre;
    openModal('modalRectifOrd');
}
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
