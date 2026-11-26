<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireLogin();

$pdo = db();
$canManageStock = hasRole(['admin', 'magasinier']);
$seuilJours = max(1, (int)getParametre('seuil_alerte_peremption_jours', '90'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    requireRole(['admin', 'magasinier']);

    $action = $_POST['action'] ?? '';
    $userId = (int)currentUser()['id'];

    // Entrée de lot (amorçage stock initial ou entrée directe rattachée à un fournisseur agréé — RG-02, RG-12)
    if ($action === 'entree_lot') {
        $produitId      = (int)($_POST['produit_id'] ?? 0);
        $numeroLot      = trim((string)($_POST['numero_lot'] ?? ''));
        $fournisseurId  = (int)($_POST['fournisseur_id'] ?? 0);
        $refReception   = trim((string)($_POST['reference_reception'] ?? ''));
        $dateFab        = !empty($_POST['date_fabrication']) ? $_POST['date_fabrication'] : null;
        $datePeremption = trim((string)($_POST['date_peremption'] ?? ''));
        $quantite       = (int)($_POST['quantite_initiale'] ?? 0);
        $prixAchat      = max(0, (float)($_POST['prix_achat_unitaire'] ?? 0));

        if ($produitId <= 0 || $numeroLot === '' || $datePeremption === '' || $fournisseurId <= 0 || $refReception === '' || $quantite <= 0) {
            setFlash('danger', 'RG-02 / RG-12 : Produit, N° de lot, date de péremption, fournisseur agréé, référence de réception et quantité (> 0) sont obligatoires.');
            header('Location: lots.php');
            exit;
        }

        // Vérifier que le fournisseur est bien agréé (RG-12)
        $stF = $pdo->prepare('SELECT raison_sociale, statut_agree, actif FROM fournisseurs WHERE id = :id');
        $stF->execute([':id' => $fournisseurId]);
        $fourn = $stF->fetch();
        if (!$fourn || (int)$fourn['statut_agree'] !== 1 || (int)$fourn['actif'] !== 1) {
            setFlash('danger', 'RG-12 : Entrée refusée — le fournisseur sélectionné n\'est pas agréé ou est inactif.');
            header('Location: lots.php');
            exit;
        }

        $estPerime = ($datePeremption < date('Y-m-d'));
        $statutInitial = $estPerime ? 'quarantaine' : 'disponible';
        $motifQ = $estPerime ? 'Lot déjà périmé à la saisie — placé d\'office en quarantaine (RG-05)' : null;

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO lots
                 (produit_id, numero_lot, fournisseur_id, reference_reception, date_fabrication, date_peremption,
                  quantite_initiale, quantite_actuelle, prix_achat_unitaire, statut_lot, motif_quarantaine, date_quarantaine)
                 VALUES
                 (:prod, :num, :fourn, :ref, :dfab, :dper, :qi, :qa, :pa, :statut, :motif_q, :date_q)'
            );
            $stmt->execute([
                ':prod'    => $produitId,
                ':num'     => $numeroLot,
                ':fourn'   => $fournisseurId,
                ':ref'     => $refReception,
                ':dfab'    => $dateFab,
                ':dper'    => $datePeremption,
                ':qi'      => $quantite,
                ':qa'      => $quantite,
                ':pa'      => $prixAchat,
                ':statut'  => $statutInitial,
                ':motif_q' => $motifQ,
                ':date_q'  => $estPerime ? date('Y-m-d H:i:s') : null,
            ]);
            $lotId = (int)$pdo->lastInsertId();

            enregistrerMouvement([
                'type_mouvement'  => 'entree_initiale',
                'sens'            => '+',
                'produit_id'      => $produitId,
                'lot_id'          => $lotId,
                'quantite'        => $quantite,
                'stock_lot_avant' => 0,
                'stock_lot_apres' => $quantite,
                'prix_unitaire'   => $prixAchat,
                'utilisateur_id'  => $userId,
                'motif'           => 'Entrée de lot ' . $numeroLot . ' (Réf: ' . $refReception . ' — ' . $fourn['raison_sociale'] . ')',
            ]);

            auditLog('ENTREE_LOT', 'stock', 'Entrée du lot ' . $numeroLot . ' (' . $quantite . ' unités)', 'lot', $lotId);
            $pdo->commit();

            if ($estPerime) {
                setFlash('warning', 'Lot enregistré mais placé immédiatement en QUARANTAINE car sa date de péremption est dépassée (RG-05).');
            } else {
                setFlash('success', 'Lot ' . $numeroLot . ' enregistré en stock avec succès.');
            }
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', 'Erreur lors de l\'entrée du lot : ' . $e->getMessage());
        }
        header('Location: lots.php');
        exit;
    }

    // Opérations sur un lot existant : mise en quarantaine, sortie quarantaine, ajustement, destruction (EF-09, EF-14)
    if ($action === 'operation_lot') {
        $lotId     = (int)($_POST['lot_id'] ?? 0);
        $operation = $_POST['type_operation'] ?? '';
        $quantite  = max(0, (int)($_POST['quantite'] ?? 0));
        $motif     = trim((string)($_POST['motif'] ?? ''));

        if ($motif === '') {
            setFlash('danger', 'EF-09 : Un motif détaillé est obligatoire pour toute opération de quarantaine, d\'ajustement ou de destruction.');
            header('Location: lots.php');
            exit;
        }

        $pdo->beginTransaction();
        try {
            $stLot = $pdo->prepare('SELECT * FROM lots WHERE id = :id FOR UPDATE');
            $stLot->execute([':id' => $lotId]);
            $lot = $stLot->fetch();

            if (!$lot) {
                throw new RuntimeException('Lot introuvable.');
            }

            $avant = (int)$lot['quantite_actuelle'];
            $apres = $avant;
            $typeMvt = 'mise_quarantaine';
            $sens = '0';

            if ($operation === 'quarantaine') {
                $pdo->prepare("UPDATE lots SET statut_lot = 'quarantaine', motif_quarantaine = :m, date_quarantaine = NOW() WHERE id = :id")
                    ->execute([':m' => $motif, ':id' => $lotId]);
                $typeMvt = 'mise_quarantaine';
                $quantite = $avant;
            } elseif ($operation === 'lever_quarantaine') {
                requireRole(['admin']);
                if ($lot['date_peremption'] < date('Y-m-d')) {
                    throw new RuntimeException('RG-05 : Impossible de lever la quarantaine d\'un lot périmé ! Procédez à sa destruction réglementaire.');
                }
                $pdo->prepare("UPDATE lots SET statut_lot = 'disponible', motif_quarantaine = NULL, date_quarantaine = NULL WHERE id = :id")
                    ->execute([':id' => $lotId]);
                $typeMvt = 'sortie_quarantaine';
                $quantite = $avant;
            } elseif ($operation === 'ajustement_positif') {
                if ($quantite <= 0) {
                    throw new RuntimeException('La quantité à ajouter doit être supérieure à 0.');
                }
                $apres = $avant + $quantite;
                $nouveauStatut = ($lot['statut_lot'] === 'epuise' && $lot['date_peremption'] >= date('Y-m-d')) ? 'disponible' : $lot['statut_lot'];
                $pdo->prepare('UPDATE lots SET quantite_actuelle = :q, statut_lot = :st WHERE id = :id')
                    ->execute([':q' => $apres, ':st' => $nouveauStatut, ':id' => $lotId]);
                $typeMvt = 'ajustement_positif';
                $sens = '+';
            } elseif ($operation === 'ajustement_negatif') {
                if ($quantite <= 0 || $quantite > $avant) {
                    throw new RuntimeException('RG-03 : Quantité invalide — le stock d\'un lot ne peut jamais devenir négatif (stock actuel : ' . $avant . ').');
                }
                $apres = $avant - $quantite;
                $nouveauStatut = ($apres === 0 && $lot['statut_lot'] === 'disponible') ? 'epuise' : $lot['statut_lot'];
                $pdo->prepare('UPDATE lots SET quantite_actuelle = :q, statut_lot = :st WHERE id = :id')
                    ->execute([':q' => $apres, ':st' => $nouveauStatut, ':id' => $lotId]);
                $typeMvt = 'ajustement_negatif';
                $sens = '-';
            } elseif ($operation === 'destruction') {
                if ($avant <= 0) {
                    throw new RuntimeException('Ce lot a déjà une quantité nulle.');
                }
                $quantite = $avant;
                $apres = 0;
                $pdo->prepare("UPDATE lots SET quantite_actuelle = 0, statut_lot = 'detruit', motif_quarantaine = :m WHERE id = :id")
                    ->execute([':m' => 'Détruit : ' . $motif, ':id' => $lotId]);
                $typeMvt = 'destruction';
                $sens = '-';
            } else {
                throw new RuntimeException('Opération non reconnue.');
            }

            enregistrerMouvement([
                'type_mouvement'  => $typeMvt,
                'sens'            => $sens,
                'produit_id'      => (int)$lot['produit_id'],
                'lot_id'          => $lotId,
                'quantite'        => $quantite,
                'stock_lot_avant' => $avant,
                'stock_lot_apres' => $apres,
                'prix_unitaire'   => (float)$lot['prix_achat_unitaire'],
                'utilisateur_id'  => $userId,
                'motif'           => $motif,
            ]);

            auditLog(strtoupper($typeMvt), 'stock', 'Opération "' . $typeMvt . '" sur lot ' . $lot['numero_lot'] . ' : ' . $motif, 'lot', $lotId);
            $pdo->commit();
            setFlash('success', 'Opération enregistrée et tracée dans le journal infalsifiable des mouvements.');
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', $e->getMessage());
        }
        header('Location: lots.php');
        exit;
    }
}

// Filtres de consultation
$filtre    = $_GET['filtre'] ?? 'disponible';
$produitId = (int)($_GET['produit_id'] ?? 0);
$q         = trim((string)($_GET['q'] ?? ''));

$where = [];
$params = [];

if ($filtre === 'disponible') {
    $where[] = "l.statut_lot = 'disponible' AND l.quantite_actuelle > 0";
} elseif ($filtre === 'proche_peremption') {
    $where[] = "l.statut_lot = 'disponible' AND l.quantite_actuelle > 0 AND l.date_peremption >= CURDATE() AND l.date_peremption <= DATE_ADD(CURDATE(), INTERVAL {$seuilJours} DAY)";
} elseif ($filtre === 'quarantaine') {
    $where[] = "(l.statut_lot = 'quarantaine' OR l.date_peremption < CURDATE())";
} elseif ($filtre === 'detruit') {
    $where[] = "l.statut_lot = 'detruit'";
} elseif ($filtre === 'epuise') {
    $where[] = "l.quantite_actuelle = 0 AND l.statut_lot = 'epuise'";
}

if ($produitId > 0) {
    $where[] = 'l.produit_id = :pid';
    $params[':pid'] = $produitId;
}

if ($q !== '') {
    $where[] = '(l.numero_lot LIKE :q1 OR p.nom_commercial LIKE :q2 OR p.dci LIKE :q3 OR l.reference_reception LIKE :q4)';
    $like = '%' . $q . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
    $params[':q4'] = $like;
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$sql = "SELECT l.*, p.nom_commercial, p.dci, p.forme, p.dosage, f.raison_sociale AS fournisseur_nom,
               DATEDIFF(l.date_peremption, CURDATE()) AS jours_restants,
               (SELECT l2.id FROM lots l2
                WHERE l2.produit_id = l.produit_id AND l2.statut_lot = 'disponible'
                  AND l2.quantite_actuelle > 0 AND l2.date_peremption >= CURDATE()
                ORDER BY l2.date_peremption ASC, l2.id ASC LIMIT 1) AS premier_lot_fefo_id
        FROM lots l
        JOIN produits p ON p.id = l.produit_id
        JOIN fournisseurs f ON f.id = l.fournisseur_id
        {$whereSql}
        ORDER BY l.date_peremption ASC, l.id ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$lots = $stmt->fetchAll();

$listeProduits = $pdo->query('SELECT id, nom_commercial, dosage, forme, prix_achat FROM produits WHERE actif = 1 ORDER BY nom_commercial')->fetchAll();
$listeFournisseurs = $pdo->query('SELECT id, raison_sociale, numero_agrement FROM fournisseurs WHERE actif = 1 AND statut_agree = 1 ORDER BY raison_sociale')->fetchAll();

$pageTitle = 'Lots, Péremptions & Quarantaine (FEFO)';
$pageSubtitle = 'Suivi par lot, priorité de sortie FEFO, blocage des périmés et destructions motivées (EF-08 à EF-14)';
require_once __DIR__ . '/includes/header.php';
?>

<div class="card">
    <div class="card-body">
        <form method="get" class="filter-bar">
            <div class="form-group" style="flex:1;min-width:220px;">
                <label>Recherche (N° Lot, Produit, DCI, Réf BL)</label>
                <input type="text" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Ex: LOT-2026, Amoxicilline, BL-...">
            </div>
            <div class="form-group">
                <label>État des lots</label>
                <select name="filtre" class="form-control">
                    <option value="disponible" <?= $filtre === 'disponible' ? 'selected' : '' ?>>Disponibles à la vente (FEFO)</option>
                    <option value="proche_peremption" <?= $filtre === 'proche_peremption' ? 'selected' : '' ?>>Pré-péremption (&le; <?= $seuilJours ?> jours)</option>
                    <option value="quarantaine" <?= $filtre === 'quarantaine' ? 'selected' : '' ?>>En quarantaine / Périmés bloqués</option>
                    <option value="epuise" <?= $filtre === 'epuise' ? 'selected' : '' ?>>Lots épuisés</option>
                    <option value="detruit" <?= $filtre === 'detruit' ? 'selected' : '' ?>>Lots détruits (PV DPML)</option>
                    <option value="tous" <?= $filtre === 'tous' ? 'selected' : '' ?>>Tous les lots</option>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Filtrer</button>
            <a href="lots.php" class="btn btn-outline">Réinitialiser</a>

            <?php if ($canManageStock): ?>
                <button type="button" class="btn btn-secondary" style="margin-left:auto;" onclick="openModal('modalEntreeLot')">+ Entrée / Amorçage d'un lot</button>
            <?php endif; ?>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title"><?= count($lots) ?> lot(s) affiché(s) — Triés par date de péremption croissante (FEFO)</h2>
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>N° de Lot</th>
                    <th>Produit</th>
                    <th>Fournisseur agréé & Réf.</th>
                    <th>Péremption</th>
                    <th class="text-right">Qté Initiale</th>
                    <th class="text-right">Qté Actuelle</th>
                    <th>Statut & Priorité FEFO</th>
                    <?php if ($canManageStock): ?><th class="text-right">Action Stock</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (!$lots): ?>
                    <tr><td colspan="8" class="text-center text-muted">Aucun lot trouvé pour ce filtre.</td></tr>
                <?php else: ?>
                    <?php foreach ($lots as $l):
                        $jours = (int)$l['jours_restants'];
                        $isPremierFefo = ((int)$l['premier_lot_fefo_id'] === (int)$l['id']);
                    ?>
                    <tr>
                        <td class="font-mono">
                            <strong><?= e($l['numero_lot']) ?></strong>
                            <div class="text-muted">Entré le <?= formatDate($l['date_entree']) ?></div>
                        </td>
                        <td>
                            <strong><?= e($l['nom_commercial']) ?></strong> <?= e($l['dosage']) ?>
                            <div class="text-muted"><?= e($l['forme']) ?></div>
                        </td>
                        <td>
                            <div><?= e($l['fournisseur_nom']) ?></div>
                            <div class="text-muted font-mono">Réf: <?= e($l['reference_reception']) ?></div>
                        </td>
                        <td>
                            <strong><?= formatDate($l['date_peremption']) ?></strong>
                            <?php if ($jours < 0): ?>
                                <div class="text-muted" style="color:var(--status-danger);font-weight:600;">Périmé depuis <?= abs($jours) ?> j</div>
                            <?php elseif ($jours <= $seuilJours): ?>
                                <div class="text-muted" style="color:var(--status-warn);font-weight:600;">Échéance dans <?= $jours ?> j</div>
                            <?php else: ?>
                                <div class="text-muted">Dans <?= $jours ?> jours</div>
                            <?php endif; ?>
                        </td>
                        <td class="text-right"><?= (int)$l['quantite_initiale'] ?></td>
                        <td class="text-right"><strong style="font-size:15px;"><?= (int)$l['quantite_actuelle'] ?></strong></td>
                        <td>
                            <?php if ($l['statut_lot'] === 'quarantaine'): ?>
                                <span class="badge badge-danger">Quarantaine (Bloqué)</span>
                                <?php if ($l['motif_quarantaine']): ?>
                                    <div class="text-muted"><?= e($l['motif_quarantaine']) ?></div>
                                <?php endif; ?>
                            <?php elseif ($l['statut_lot'] === 'detruit'): ?>
                                <span class="badge badge-neutral">Détruit</span>
                                <div class="text-muted"><?= e($l['motif_quarantaine']) ?></div>
                            <?php elseif ($l['statut_lot'] === 'epuise' || (int)$l['quantite_actuelle'] === 0): ?>
                                <span class="badge badge-neutral">Épuisé</span>
                            <?php else: ?>
                                <span class="badge badge-success">Disponible</span>
                                <?php if ($isPremierFefo): ?>
                                    <span class="badge badge-info" title="Ce lot sortira automatiquement en premier lors des ventes">1er FEFO</span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <?php if ($canManageStock): ?>
                        <td class="text-right">
                            <button type="button" class="btn btn-outline btn-sm"
                                onclick="ouvrirOperationLot(<?= (int)$l['id'] ?>, '<?= e(addslashes($l['numero_lot'] . ' — ' . $l['nom_commercial'])) ?>', <?= (int)$l['quantite_actuelle'] ?>, '<?= e($l['statut_lot']) ?>')">
                                Gérer / Ajuster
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

<?php if ($canManageStock): ?>
<!-- Modale Entrée d'un lot -->
<div class="modal-backdrop" id="modalEntreeLot">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="card-title">Entrée / Amorçage d'un lot en stock (RG-02 & RG-12)</h3>
            <button type="button" class="alert-close" onclick="closeModal('modalEntreeLot')">×</button>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="entree_lot">
            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-group">
                        <label>Produit *</label>
                        <select name="produit_id" class="form-control" required onchange="const opt=this.options[this.selectedIndex]; if(opt.dataset.pa) document.getElementById('pa_lot').value=opt.dataset.pa;">
                            <option value="">— Choisir un produit —</option>
                            <?php foreach ($listeProduits as $pr): ?>
                                <option value="<?= (int)$pr['id'] ?>" data-pa="<?= (int)$pr['prix_achat'] ?>">
                                    <?= e($pr['nom_commercial']) ?> <?= e($pr['dosage']) ?> (<?= e($pr['forme']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Fournisseur agréé (RG-12) *</label>
                        <select name="fournisseur_id" class="form-control" required>
                            <option value="">— Choisir un fournisseur agréé —</option>
                            <?php foreach ($listeFournisseurs as $fo): ?>
                                <option value="<?= (int)$fo['id'] ?>"><?= e($fo['raison_sociale']) ?> (<?= e($fo['numero_agrement']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Numéro de lot fabricant (RG-02) *</label>
                        <input type="text" name="numero_lot" class="form-control font-mono" required placeholder="Ex: LOT-2609A">
                    </div>
                    <div class="form-group">
                        <label>Référence réception / BL *</label>
                        <input type="text" name="reference_reception" class="form-control font-mono" required placeholder="Ex: BL-CENAME-2026-104 ou STOCK-INIT">
                    </div>
                    <div class="form-group">
                        <label>Date de fabrication</label>
                        <input type="date" name="date_fabrication" class="form-control">
                    </div>
                    <div class="form-group">
                        <label>Date de péremption (RG-02) *</label>
                        <input type="date" name="date_peremption" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label>Quantité entrée *</label>
                        <input type="number" min="1" name="quantite_initiale" class="form-control" required value="20">
                    </div>
                    <div class="form-group">
                        <label>Prix d'achat unitaire (FCFA) *</label>
                        <input type="number" min="0" step="1" id="pa_lot" name="prix_achat_unitaire" class="form-control" required value="0">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalEntreeLot')">Annuler</button>
                <button type="submit" class="btn btn-primary">Enregistrer le lot</button>
            </div>
        </form>
    </div>
</div>

<!-- Modale Opération sur lot (Quarantaine / Ajustement / Destruction) -->
<div class="modal-backdrop" id="modalOperationLot">
    <div class="modal-dialog" style="max-width:520px;">
        <div class="modal-header">
            <h3 class="card-title" id="titreOpLot">Gérer le lot</h3>
            <button type="button" class="alert-close" onclick="closeModal('modalOperationLot')">×</button>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="operation_lot">
            <input type="hidden" name="lot_id" id="op_lot_id" value="">
            <div class="modal-body">
                <div class="form-group">
                    <label>Type d'opération (EF-09 / EF-14) *</label>
                    <select name="type_operation" id="op_type" class="form-control" onchange="majChampQuantiteOp()">
                        <option value="quarantaine">Mise en quarantaine (blocage vente)</option>
                        <?php if (hasRole('admin')): ?>
                            <option value="lever_quarantaine">Lever la quarantaine (si non périmé)</option>
                        <?php endif; ?>
                        <option value="ajustement_negatif">Ajustement négatif (casse, perte, retrait)</option>
                        <option value="ajustement_positif">Ajustement positif (surplus constaté)</option>
                        <option value="destruction">Destruction définitive du lot (PV destruction)</option>
                    </select>
                </div>
                <div class="form-group" id="groupe_qte_op" style="display:none;">
                    <label>Quantité concernée *</label>
                    <input type="number" min="1" name="quantite" id="op_quantite" class="form-control" value="1">
                </div>
                <div class="form-group">
                    <label>Motif réglementaire détaillé (obligatoire — EF-09) *</label>
                    <textarea name="motif" class="form-control" rows="3" required placeholder="Ex: Boîte endommagée constatée au rayon / PV de destruction DPML n°..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalOperationLot')">Annuler</button>
                <button type="submit" class="btn btn-danger">Valider l'opération</button>
            </div>
        </form>
    </div>
</div>

<script>
function ouvrirOperationLot(id, titre, qte, statut) {
    document.getElementById('op_lot_id').value = id;
    document.getElementById('titreOpLot').textContent = 'Lot : ' + titre + ' (Qté: ' + qte + ')';
    document.getElementById('op_quantite').value = 1;
    majChampQuantiteOp();
    openModal('modalOperationLot');
}
function majChampQuantiteOp() {
    const val = document.getElementById('op_type').value;
    const grp = document.getElementById('groupe_qte_op');
    grp.style.display = (val === 'ajustement_negatif' || val === 'ajustement_positif') ? 'flex' : 'none';
}
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
