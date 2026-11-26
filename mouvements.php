<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireLogin();

$pdo = db();

// Écriture complémentaire de régularisation (RG-09 : jamais de modification/suppression d'une écriture validée)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ecriture_complementaire') {
    verifyCsrf();
    requireRole(['admin']);

    $parentId = (int)($_POST['mouvement_parent_id'] ?? 0);
    $sens     = $_POST['sens'] ?? '+';
    $quantite = max(1, (int)($_POST['quantite'] ?? 0));
    $motif    = trim((string)($_POST['motif'] ?? ''));

    if ($motif === '' || !in_array($sens, ['+', '-'], true)) {
        setFlash('danger', 'Veuillez préciser le sens et la justification de l\'écriture complémentaire.');
        header('Location: mouvements.php');
        exit;
    }

    $pdo->beginTransaction();
    try {
        $stP = $pdo->prepare('SELECT * FROM mouvements_stock WHERE id = :id');
        $stP->execute([':id' => $parentId]);
        $parent = $stP->fetch();
        if (!$parent) {
            throw new RuntimeException('Mouvement d\'origine introuvable.');
        }

        $stLot = $pdo->prepare('SELECT * FROM lots WHERE id = :id FOR UPDATE');
        $stLot->execute([':id' => $parent['lot_id']]);
        $lot = $stLot->fetch();

        $avant = (int)$lot['quantite_actuelle'];
        $apres = $sens === '+' ? ($avant + $quantite) : ($avant - $quantite);
        if ($apres < 0) {
            throw new RuntimeException('RG-03 : Cette écriture complémentaire rendrait le stock du lot négatif.');
        }

        $pdo->prepare('UPDATE lots SET quantite_actuelle = :q WHERE id = :id')
            ->execute([':q' => $apres, ':id' => $lot['id']]);

        $newId = enregistrerMouvement([
            'type_mouvement'      => 'ecriture_complementaire',
            'sens'                => $sens,
            'produit_id'          => (int)$parent['produit_id'],
            'lot_id'              => (int)$parent['lot_id'],
            'quantite'            => $quantite,
            'stock_lot_avant'     => $avant,
            'stock_lot_apres'     => $apres,
            'prix_unitaire'       => (float)$parent['prix_unitaire'],
            'utilisateur_id'      => (int)currentUser()['id'],
            'mouvement_parent_id' => $parentId,
            'motif'               => 'Écriture complémentaire sur ' . $parent['reference_mouvement'] . ' : ' . $motif,
        ]);

        auditLog('ECRITURE_COMPLEMENTAIRE_STOCK', 'stock', 'Écriture complémentaire #' . $newId . ' rattachée à ' . $parent['reference_mouvement'], 'mouvement', $newId);
        $pdo->commit();
        setFlash('success', 'Écriture complémentaire enregistrée conformément à la règle RG-09.');
    } catch (Throwable $e) {
        $pdo->rollBack();
        setFlash('danger', $e->getMessage());
    }
    header('Location: mouvements.php');
    exit;
}

// Vérification cryptographique de la chaîne SHA-256 des mouvements (ENF-05)
$allHashes = $pdo->query('SELECT id, reference_mouvement, type_mouvement, sens, produit_id, lot_id, quantite, stock_lot_avant, stock_lot_apres, utilisateur_id, motif, hash_integrite FROM mouvements_stock ORDER BY id ASC')->fetchAll();
$integriteValide = true;
$prev = str_repeat('0', 64);
foreach ($allHashes as $row) {
    $expected = hash('sha256', implode('|', [
        $prev,
        $row['reference_mouvement'],
        $row['type_mouvement'],
        $row['sens'],
        (int)$row['produit_id'],
        (int)$row['lot_id'],
        (int)$row['quantite'],
        (int)$row['stock_lot_avant'],
        (int)$row['stock_lot_apres'],
        (int)$row['utilisateur_id'],
        $row['motif'],
    ]));
    if (!hash_equals($expected, $row['hash_integrite'])) {
        $integriteValide = false;
        break;
    }
    $prev = $row['hash_integrite'];
}

$dateDebut = $_GET['date_debut'] ?? date('Y-m-01');
$dateFin   = $_GET['date_fin'] ?? date('Y-m-d');
$typeFiltre = $_GET['type'] ?? '';

$where = ['DATE(m.date_mouvement) BETWEEN :d1 AND :d2'];
$params = [':d1' => $dateDebut, ':d2' => $dateFin];

if ($typeFiltre !== '') {
    $where[] = 'm.type_mouvement = :t';
    $params[':t'] = $typeFiltre;
}

$stmt = $pdo->prepare(
    'SELECT m.*, p.nom_commercial, p.dosage, l.numero_lot, u.nom_complet AS operateur_nom
     FROM mouvements_stock m
     JOIN produits p ON p.id = m.produit_id
     JOIN lots l ON l.id = m.lot_id
     JOIN utilisateurs u ON u.id = m.utilisateur_id
     WHERE ' . implode(' AND ', $where) . '
     ORDER BY m.id DESC
     LIMIT 300'
);
$stmt->execute($params);
$mouvements = $stmt->fetchAll();

$pageTitle = 'Journal Infalsifiable des Mouvements de Stock';
$pageSubtitle = 'Traçabilité intégrale des entrées, sorties, retours, destructions et écritures complémentaires (ENF-05 / RG-09 / RG-10)';
require_once __DIR__ . '/includes/header.php';
?>

<div class="card">
    <div class="card-body" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:14px;">
        <form method="get" class="filter-bar">
            <div class="form-group">
                <label>Du</label>
                <input type="date" name="date_debut" value="<?= e($dateDebut) ?>" class="form-control">
            </div>
            <div class="form-group">
                <label>Au</label>
                <input type="date" name="date_fin" value="<?= e($dateFin) ?>" class="form-control">
            </div>
            <div class="form-group">
                <label>Type de mouvement</label>
                <select name="type" class="form-control">
                    <option value="">Tous les mouvements</option>
                    <?php foreach (['entree_livraison', 'entree_initiale', 'sortie_vente', 'retour_client', 'retour_fournisseur', 'ajustement_positif', 'ajustement_negatif', 'mise_quarantaine', 'sortie_quarantaine', 'destruction', 'ecriture_complementaire'] as $tm): ?>
                        <option value="<?= $tm ?>" <?= $typeFiltre === $tm ? 'selected' : '' ?>><?= e(strtoupper(str_replace('_', ' ', $tm))) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Filtrer</button>
            <button type="button" class="btn btn-outline no-print" onclick="window.print()">Imprimer</button>
        </form>

        <div>
            <?php if ($integriteValide): ?>
                <span class="badge badge-success">Chaîne SHA-256 vérifiée (<?= count($allHashes) ?> écritures scellées)</span>
            <?php else: ?>
                <span class="badge badge-danger">Rupture d'intégrité détectée</span>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Référence & Date</th>
                    <th>Nature</th>
                    <th>Produit & Lot</th>
                    <th class="text-right">Variation</th>
                    <th class="text-right">Avant → Après</th>
                    <th>Opérateur</th>
                    <th>Motif & Empreinte</th>
                    <?php if (hasRole('admin')): ?><th class="text-right no-print">RG-09</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (!$mouvements): ?>
                    <tr><td colspan="8" class="text-center text-muted">Aucun mouvement sur cette période.</td></tr>
                <?php else: ?>
                    <?php foreach ($mouvements as $m): ?>
                        <tr>
                            <td>
                                <strong class="font-mono"><?= e($m['reference_mouvement']) ?></strong>
                                <div class="text-muted"><?= formatDate($m['date_mouvement'], true) ?></div>
                            </td>
                            <td>
                                <?php
                                $cls = match ($m['sens']) {
                                    '+' => 'badge-success',
                                    '-' => 'badge-danger',
                                    default => 'badge-warning',
                                };
                                ?>
                                <span class="badge <?= $cls ?>"><?= e(strtoupper(str_replace('_', ' ', $m['type_mouvement']))) ?></span>
                            </td>
                            <td>
                                <strong><?= e($m['nom_commercial']) ?></strong> <?= e($m['dosage']) ?>
                                <div class="text-muted font-mono">Lot: <?= e($m['numero_lot']) ?></div>
                            </td>
                            <td class="text-right">
                                <strong><?= e($m['sens'] !== '0' ? $m['sens'] : '') ?><?= (int)$m['quantite'] ?></strong>
                            </td>
                            <td class="text-right font-mono"><?= (int)$m['stock_lot_avant'] ?> → <?= (int)$m['stock_lot_apres'] ?></td>
                            <td><?= e($m['operateur_nom']) ?></td>
                            <td>
                                <div><?= e($m['motif']) ?></div>
                                <div class="text-muted font-mono" title="<?= e($m['hash_integrite']) ?>">SHA256: <?= e(substr($m['hash_integrite'], 0, 16)) ?>…</div>
                            </td>
                            <?php if (hasRole('admin')): ?>
                            <td class="text-right no-print">
                                <button type="button" class="btn btn-outline btn-sm"
                                    onclick="document.getElementById('ec_parent_id').value=<?= (int)$m['id'] ?>; document.getElementById('ec_ref').textContent='<?= e($m['reference_mouvement']) ?>'; openModal('modalComplementaire');">
                                    Rectifier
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
<div class="modal-backdrop" id="modalComplementaire">
    <div class="modal-dialog" style="max-width:480px;">
        <div class="modal-header">
            <h3 class="card-title">Écriture complémentaire (<span id="ec_ref"></span>)</h3>
            <button type="button" class="alert-close" onclick="closeModal('modalComplementaire')">×</button>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="ecriture_complementaire">
            <input type="hidden" name="mouvement_parent_id" id="ec_parent_id" value="">
            <div class="modal-body">
                <p class="text-muted">Conformément à la règle <strong>RG-09</strong>, l'écriture d'origine demeure intacte ; cette opération crée une écriture complémentaire chaînée.</p>
                <div class="form-group">
                    <label>Sens de correction *</label>
                    <select name="sens" class="form-control">
                        <option value="+">+ Réintégration en stock</option>
                        <option value="-">- Retrait complémentaire du stock</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Quantité *</label>
                    <input type="number" min="1" name="quantite" class="form-control" required value="1">
                </div>
                <div class="form-group">
                    <label>Justification obligatoire *</label>
                    <textarea name="motif" class="form-control" rows="2" required placeholder="Motif précis de la correction..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalComplementaire')">Annuler</button>
                <button type="submit" class="btn btn-primary">Valider l'écriture complémentaire</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
