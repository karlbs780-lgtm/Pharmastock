<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireLogin();

$pdo = db();
$isAdmin = hasRole('admin');

// Traitement des actions réservées au Pharmacien Titulaire (RG-11)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    requireRole(['admin']); // RG-11 : Seul l'administrateur modifie le catalogue réglementaire

    $action = $_POST['action'] ?? '';

    if ($action === 'ajouter_categorie') {
        $nomCat = trim((string)($_POST['nom_categorie'] ?? ''));
        $typeCat = $_POST['type_categorie'] ?? 'medicament';
        if ($nomCat !== '') {
            $stmt = $pdo->prepare('INSERT IGNORE INTO categories (nom, type_produit) VALUES (:nom, :type)');
            $stmt->execute([':nom' => $nomCat, ':type' => $typeCat]);
            auditLog('AJOUT_CATEGORIE', 'catalogue', 'Création de la catégorie "' . $nomCat . '"');
            setFlash('success', 'Catégorie "' . $nomCat . '" enregistrée.');
        }
        header('Location: produits.php');
        exit;
    }

    if ($action === 'toggle_actif') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT nom_commercial, actif FROM produits WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $prod = $stmt->fetch();
        if ($prod) {
            $nouvelEtat = (int)$prod['actif'] === 1 ? 0 : 1;
            $pdo->prepare('UPDATE produits SET actif = :a WHERE id = :id')->execute([':a' => $nouvelEtat, ':id' => $id]);
            auditLog(
                $nouvelEtat ? 'REACTIVATION_PRODUIT' : 'DESACTIVATION_PRODUIT',
                'catalogue',
                ($nouvelEtat ? 'Réactivation' : 'Désactivation') . ' du produit ' . $prod['nom_commercial'],
                'produit',
                $id
            );
            setFlash('success', 'Statut du produit "' . $prod['nom_commercial'] . '" mis à jour.');
        }
        header('Location: produits.php');
        exit;
    }

    if (in_array($action, ['creer_produit', 'modifier_produit'], true)) {
        $id                 = (int)($_POST['id'] ?? 0);
        $codeBarre          = trim((string)($_POST['code_barre'] ?? '')) ?: null;
        $nomCommercial      = trim((string)($_POST['nom_commercial'] ?? ''));
        $dci                = trim((string)($_POST['dci'] ?? '')) ?: null;
        $forme              = trim((string)($_POST['forme'] ?? ''));
        $dosage             = trim((string)($_POST['dosage'] ?? '')) ?: null;
        $conditionnement    = trim((string)($_POST['conditionnement'] ?? '')) ?: null;
        $categorieId        = !empty($_POST['categorie_id']) ? (int)$_POST['categorie_id'] : null;
        $typeProduit        = $_POST['type_produit'] ?? 'medicament';
        $numeroAmm          = trim((string)($_POST['numero_amm'] ?? '')) ?: null;
        $statutAmm          = $_POST['statut_amm'] ?? 'homologue';
        $tableau            = $_POST['tableau_reglementaire'] ?? 'aucun';
        $ordonnanceRequise  = (!empty($_POST['ordonnance_requise']) || $tableau !== 'aucun') ? 1 : 0;
        $lnme               = !empty($_POST['lnme']) ? 1 : 0;
        $prixAchat          = max(0, (float)($_POST['prix_achat'] ?? 0));
        $prixVente          = max(0, (float)($_POST['prix_vente'] ?? 0));
        $seuilMinimal       = max(0, (int)($_POST['seuil_minimal'] ?? 10));
        $seuilMaximal       = max($seuilMinimal, (int)($_POST['seuil_maximal'] ?? 100));
        $emplacement        = trim((string)($_POST['emplacement'] ?? '')) ?: null;

        if ($nomCommercial === '' || $forme === '') {
            setFlash('danger', 'Le nom commercial et la forme galénique sont obligatoires.');
            header('Location: produits.php');
            exit;
        }

        try {
            if ($action === 'creer_produit') {
                $sql = 'INSERT INTO produits
                        (code_barre, nom_commercial, dci, forme, dosage, conditionnement, categorie_id, type_produit,
                         numero_amm, statut_amm, tableau_reglementaire, ordonnance_requise, lnme,
                         prix_achat, prix_vente, seuil_minimal, seuil_maximal, emplacement)
                        VALUES
                        (:cb, :nom, :dci, :forme, :dosage, :cond, :cat, :type, :amm, :statut_amm, :tab, :ordo, :lnme,
                         :pa, :pv, :smin, :smax, :empl)';
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    ':cb'         => $codeBarre,
                    ':nom'        => $nomCommercial,
                    ':dci'        => $dci,
                    ':forme'      => $forme,
                    ':dosage'     => $dosage,
                    ':cond'       => $conditionnement,
                    ':cat'        => $categorieId,
                    ':type'       => $typeProduit,
                    ':amm'        => $numeroAmm,
                    ':statut_amm' => $statutAmm,
                    ':tab'        => $tableau,
                    ':ordo'       => $ordonnanceRequise,
                    ':lnme'       => $lnme,
                    ':pa'         => $prixAchat,
                    ':pv'         => $prixVente,
                    ':smin'       => $seuilMinimal,
                    ':smax'       => $seuilMaximal,
                    ':empl'       => $emplacement,
                ]);
                $newId = (int)$pdo->lastInsertId();
                auditLog('CREATION_PRODUIT', 'catalogue', 'Ajout au catalogue : ' . $nomCommercial, 'produit', $newId, $_POST);
                setFlash('success', 'Produit "' . $nomCommercial . '" ajouté au catalogue.');
            } else {
                $sql = 'UPDATE produits SET
                        code_barre = :cb, nom_commercial = :nom, dci = :dci, forme = :forme, dosage = :dosage,
                        conditionnement = :cond, categorie_id = :cat, type_produit = :type, numero_amm = :amm,
                        statut_amm = :statut_amm, tableau_reglementaire = :tab, ordonnance_requise = :ordo,
                        lnme = :lnme, prix_achat = :pa, prix_vente = :pv, seuil_minimal = :smin,
                        seuil_maximal = :smax, emplacement = :empl
                        WHERE id = :id';
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    ':cb'         => $codeBarre,
                    ':nom'        => $nomCommercial,
                    ':dci'        => $dci,
                    ':forme'      => $forme,
                    ':dosage'     => $dosage,
                    ':cond'       => $conditionnement,
                    ':cat'        => $categorieId,
                    ':type'       => $typeProduit,
                    ':amm'        => $numeroAmm,
                    ':statut_amm' => $statutAmm,
                    ':tab'        => $tableau,
                    ':ordo'       => $ordonnanceRequise,
                    ':lnme'       => $lnme,
                    ':pa'         => $prixAchat,
                    ':pv'         => $prixVente,
                    ':smin'       => $seuilMinimal,
                    ':smax'       => $seuilMaximal,
                    ':empl'       => $emplacement,
                    ':id'         => $id,
                ]);
                auditLog('MODIFICATION_PRODUIT', 'catalogue', 'Mise à jour fiche produit : ' . $nomCommercial, 'produit', $id, $_POST);
                setFlash('success', 'Fiche du produit "' . $nomCommercial . '" mise à jour.');
            }
        } catch (PDOException $ex) {
            setFlash('danger', 'Erreur lors de l\'enregistrement (vérifiez l\'unicité du code-barres) : ' . $ex->getMessage());
        }

        header('Location: produits.php');
        exit;
    }
}

// Recherche et filtres (EF-04, ENF-01)
$q      = trim((string)($_GET['q'] ?? ''));
$catId  = (int)($_GET['categorie_id'] ?? 0);
$filtre = $_GET['filtre'] ?? 'actifs';
$editId = (int)($_GET['edit'] ?? 0);

$where = [];
$params = [];

if ($filtre === 'actifs') {
    $where[] = 'p.actif = 1';
} elseif ($filtre === 'inactifs') {
    $where[] = 'p.actif = 0';
} elseif ($filtre === 'ordonnance') {
    $where[] = 'p.actif = 1 AND p.ordonnance_requise = 1';
} elseif ($filtre === 'stupefiants') {
    $where[] = "p.tableau_reglementaire IN ('tableau_1','tableau_2','tableau_3','tableau_4')";
} elseif ($filtre === 'non_homologue') {
    $where[] = "p.statut_amm NOT IN ('homologue', 'non_applicable')";
} elseif ($filtre === 'rupture') {
    $where[] = 'p.actif = 1';
}

if ($catId > 0) {
    $where[] = 'p.categorie_id = :cat';
    $params[':cat'] = $catId;
}

if ($q !== '') {
    $where[] = '(p.nom_commercial LIKE :q1 OR p.dci LIKE :q2 OR p.code_barre LIKE :q3 OR p.numero_amm LIKE :q4)';
    $like = '%' . $q . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
    $params[':q4'] = $like;
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$havingSql = ($filtre === 'rupture') ? 'HAVING stock_dispo <= p.seuil_minimal' : '';

$sql = "SELECT p.*, c.nom AS categorie_nom,
               COALESCE(SUM(CASE WHEN l.statut_lot = 'disponible' AND l.date_peremption >= CURDATE() THEN l.quantite_actuelle ELSE 0 END), 0) AS stock_dispo,
               COALESCE(SUM(CASE WHEN l.statut_lot = 'quarantaine' OR l.date_peremption < CURDATE() THEN l.quantite_actuelle ELSE 0 END), 0) AS stock_quarantaine,
               MIN(CASE WHEN l.statut_lot = 'disponible' AND l.quantite_actuelle > 0 AND l.date_peremption >= CURDATE() THEN l.date_peremption ELSE NULL END) AS prochaine_peremption
        FROM produits p
        LEFT JOIN categories c ON c.id = p.categorie_id
        LEFT JOIN lots l ON l.produit_id = p.id
        {$whereSql}
        GROUP BY p.id
        {$havingSql}
        ORDER BY p.nom_commercial ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$produits = $stmt->fetchAll();

$categories = $pdo->query('SELECT * FROM categories ORDER BY nom ASC')->fetchAll();

$produitEdit = null;
if ($editId > 0 && $isAdmin) {
    $st = $pdo->prepare('SELECT * FROM produits WHERE id = :id');
    $st->execute([':id' => $editId]);
    $produitEdit = $st->fetch() ?: null;
}

$pageTitle = 'Catalogue des Produits & Référentiel AMM';
$pageSubtitle = 'Recherche par nom commercial, DCI ou code-barres • Homologation DPML & classification réglementaire (EF-01 à EF-05)';
require_once __DIR__ . '/includes/header.php';
?>

<!-- Barre de recherche et d'actions -->
<div class="card">
    <div class="card-body">
        <form method="get" class="filter-bar">
            <div class="form-group" style="flex:1;min-width:240px;">
                <label for="q">Recherche rapide (Nom commercial, DCI, Code-barres, N° AMM)</label>
                <input type="text" id="q" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Ex: Paracétamol, Amoxicilline, Morphine, 34009...">
            </div>
            <div class="form-group">
                <label for="categorie_id">Catégorie</label>
                <select id="categorie_id" name="categorie_id" class="form-control">
                    <option value="0">Toutes catégories</option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $catId === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['nom']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="filtre">Affichage</label>
                <select id="filtre" name="filtre" class="form-control">
                    <option value="actifs" <?= $filtre === 'actifs' ? 'selected' : '' ?>>Produits actifs</option>
                    <option value="rupture" <?= $filtre === 'rupture' ? 'selected' : '' ?>>En rupture / Sous seuil (RG-07)</option>
                    <option value="ordonnance" <?= $filtre === 'ordonnance' ? 'selected' : '' ?>>Soumis à ordonnance (EF-05)</option>
                    <option value="stupefiants" <?= $filtre === 'stupefiants' ? 'selected' : '' ?>>Stupéfiants / Psychotropes (Tab. I-IV)</option>
                    <option value="non_homologue" <?= $filtre === 'non_homologue' ? 'selected' : '' ?>>AMM non valide / bloqués (RG-01)</option>
                    <option value="inactifs" <?= $filtre === 'inactifs' ? 'selected' : '' ?>>Désactivés</option>
                    <option value="tous" <?= $filtre === 'tous' ? 'selected' : '' ?>>Tout le catalogue</option>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Rechercher</button>
            <a href="produits.php" class="btn btn-outline">Réinitialiser</a>

            <?php if ($isAdmin): ?>
                <div style="margin-left:auto;display:flex;gap:8px;">
                    <button type="button" class="btn btn-outline" onclick="openModal('modalCategorie')">+ Catégorie</button>
                    <button type="button" class="btn btn-secondary" onclick="openModal('modalProduit')">+ Nouveau produit</button>
                </div>
            <?php endif; ?>
        </form>
    </div>
</div>

<!-- Liste du catalogue -->
<div class="card">
    <div class="card-header">
        <h2 class="card-title"><?= count($produits) ?> référence(s) trouvée(s)</h2>
        <?php if (!$isAdmin): ?>
            <span class="text-muted">Modification du catalogue réglementaire réservée au Pharmacien Titulaire (RG-11)</span>
        <?php endif; ?>
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Code / Produit</th>
                    <th>DCI & Forme</th>
                    <th>Homologation AMM & Régime</th>
                    <th class="text-right">Prix Achat</th>
                    <th class="text-right">Prix Vente</th>
                    <th class="text-right">Stock vendable</th>
                    <th>1re Péremption (FEFO)</th>
                    <?php if ($isAdmin): ?><th class="text-right">Actions</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (!$produits): ?>
                    <tr><td colspan="8" class="text-center text-muted">Aucun produit ne correspond aux critères sélectionnés.</td></tr>
                <?php else: ?>
                    <?php foreach ($produits as $p):
                        $stockDispo = (int)$p['stock_dispo'];
                        $vendableAmm = in_array($p['statut_amm'], ['homologue', 'non_applicable'], true) && (int)$p['actif'] === 1;
                    ?>
                    <tr>
                        <td>
                            <strong><?= e($p['nom_commercial']) ?></strong> <?= e($p['dosage']) ?>
                            <div class="text-muted font-mono"><?= e($p['code_barre'] ?: 'Sans code-barres') ?> • <?= e($p['categorie_nom'] ?: 'Non classé') ?></div>
                        </td>
                        <td>
                            <div><?= e($p['dci'] ?: '—') ?></div>
                            <div class="text-muted"><?= e($p['forme']) ?> <?= $p['conditionnement'] ? '• ' . e($p['conditionnement']) : '' ?></div>
                        </td>
                        <td>
                            <?php if ($vendableAmm): ?>
                                <span class="badge badge-success"><?= e($p['numero_amm'] ?: 'Homologué / Libre') ?></span>
                            <?php else: ?>
                                <span class="badge badge-danger">BLOQUÉ : <?= e(labelStatutAmm($p['statut_amm'])) ?></span>
                            <?php endif; ?>

                            <?php if (estSubstanceOrdonnancier($p['tableau_reglementaire'])): ?>
                                <div style="margin-top:3px;"><span class="badge badge-danger"><?= e(labelTableau($p['tableau_reglementaire'])) ?></span></div>
                            <?php elseif ((int)$p['ordonnance_requise'] === 1): ?>
                                <div style="margin-top:3px;"><span class="badge badge-warning"><?= e($p['tableau_reglementaire'] !== 'aucun' ? labelTableau($p['tableau_reglementaire']) : 'Sur ordonnance') ?></span></div>
                            <?php else: ?>
                                <div class="text-muted" style="margin-top:2px;">Vente libre <?= (int)$p['lnme'] === 1 ? '• LNME' : '' ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-right"><?= formatFCFA($p['prix_achat']) ?></td>
                        <td class="text-right"><strong><?= formatFCFA($p['prix_vente']) ?></strong></td>
                        <td class="text-right">
                            <strong style="font-size:15px;"><?= $stockDispo ?></strong>
                            <span class="text-muted">/ min <?= (int)$p['seuil_minimal'] ?></span>
                            <?php if ($stockDispo === 0): ?>
                                <div><span class="badge badge-danger">Rupture</span></div>
                            <?php elseif ($stockDispo <= (int)$p['seuil_minimal']): ?>
                                <div><span class="badge badge-warning">Seuil atteint</span></div>
                            <?php endif; ?>
                            <?php if ((int)$p['stock_quarantaine'] > 0): ?>
                                <div class="text-muted">+ <?= (int)$p['stock_quarantaine'] ?> en quarantaine</div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= $p['prochaine_peremption'] ? formatDate($p['prochaine_peremption']) : '<span class="text-muted">Aucun lot actif</span>' ?>
                            <?php if ($p['emplacement']): ?>
                                <div class="text-muted">Emplacement : <?= e($p['emplacement']) ?></div>
                            <?php endif; ?>
                        </td>
                        <?php if ($isAdmin): ?>
                        <td class="text-right">
                            <div class="btn-group">
                                <a href="lots.php?produit_id=<?= (int)$p['id'] ?>" class="btn btn-outline btn-sm" title="Voir les lots">Lots</a>
                                <a href="produits.php?edit=<?= (int)$p['id'] ?>" class="btn btn-outline btn-sm">Modifier</a>
                                <form method="post" style="display:inline;" onsubmit="return confirm('Confirmer le changement d\'état de ce produit ?');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="toggle_actif">
                                    <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                    <button type="submit" class="btn btn-sm <?= (int)$p['actif'] === 1 ? 'btn-outline' : 'btn-primary' ?>">
                                        <?= (int)$p['actif'] === 1 ? 'Désactiver' : 'Activer' ?>
                                    </button>
                                </form>
                            </div>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($isAdmin): ?>
<!-- Modale Ajout / Édition Produit -->
<div class="modal-backdrop <?= $produitEdit ? 'open' : '' ?>" id="modalProduit">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="card-title"><?= $produitEdit ? 'Modifier la fiche produit' : 'Nouvelle fiche produit au catalogue' ?></h3>
            <button type="button" class="alert-close" onclick="closeModal('modalProduit')">×</button>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="<?= $produitEdit ? 'modifier_produit' : 'creer_produit' ?>">
            <?php if ($produitEdit): ?>
                <input type="hidden" name="id" value="<?= (int)$produitEdit['id'] ?>">
            <?php endif; ?>
            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-group">
                        <label>Nom commercial *</label>
                        <input type="text" name="nom_commercial" class="form-control" required value="<?= e($produitEdit['nom_commercial'] ?? '') ?>" placeholder="Ex: Doliprane, Coartem...">
                    </div>
                    <div class="form-group">
                        <label>DCI (Principe actif — LNME)</label>
                        <input type="text" name="dci" class="form-control" value="<?= e($produitEdit['dci'] ?? '') ?>" placeholder="Ex: Paracétamol, Artéméther + Luméfantrine">
                    </div>
                    <div class="form-group">
                        <label>Code-barres (EAN / CIP)</label>
                        <input type="text" name="code_barre" class="form-control font-mono" value="<?= e($produitEdit['code_barre'] ?? '') ?>" placeholder="Ex: 3400935955838">
                    </div>
                    <div class="form-group">
                        <label>Forme galénique *</label>
                        <input type="text" name="forme" class="form-control" required value="<?= e($produitEdit['forme'] ?? 'Comprimé') ?>" placeholder="Comprimé, Sirop, Injectable...">
                    </div>
                    <div class="form-group">
                        <label>Dosage</label>
                        <input type="text" name="dosage" class="form-control" value="<?= e($produitEdit['dosage'] ?? '') ?>" placeholder="Ex: 500 mg, 80/480 mg">
                    </div>
                    <div class="form-group">
                        <label>Conditionnement</label>
                        <input type="text" name="conditionnement" class="form-control" value="<?= e($produitEdit['conditionnement'] ?? '') ?>" placeholder="Ex: Boîte de 16">
                    </div>
                    <div class="form-group">
                        <label>Catégorie</label>
                        <select name="categorie_id" class="form-control">
                            <option value="">— Sélectionner —</option>
                            <?php foreach ($categories as $c): ?>
                                <option value="<?= (int)$c['id'] ?>" <?= ((int)($produitEdit['categorie_id'] ?? 0)) === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['nom']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Type de produit</label>
                        <select name="type_produit" class="form-control">
                            <?php foreach (['medicament' => 'Médicament', 'parapharmacie' => 'Parapharmacie', 'consommable' => 'Consommable médical'] as $k => $lbl): ?>
                                <option value="<?= $k ?>" <?= ($produitEdit['type_produit'] ?? 'medicament') === $k ? 'selected' : '' ?>><?= $lbl ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Statut d'homologation AMM (RG-01)</label>
                        <select name="statut_amm" class="form-control">
                            <?php foreach (['homologue', 'en_attente', 'non_homologue', 'retire', 'non_applicable'] as $st): ?>
                                <option value="<?= $st ?>" <?= ($produitEdit['statut_amm'] ?? 'homologue') === $st ? 'selected' : '' ?>><?= e(labelStatutAmm($st)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Numéro d'AMM (DPML / MINSANTE)</label>
                        <input type="text" name="numero_amm" class="form-control font-mono" value="<?= e($produitEdit['numero_amm'] ?? '') ?>" placeholder="Ex: AMM-CMR-2024-0812">
                    </div>
                    <div class="form-group">
                        <label>Classification réglementaire (Loi 97/019)</label>
                        <select name="tableau_reglementaire" class="form-control">
                            <?php foreach (['aucun', 'liste_1', 'liste_2', 'tableau_1', 'tableau_2', 'tableau_3', 'tableau_4'] as $tb): ?>
                                <option value="<?= $tb ?>" <?= ($produitEdit['tableau_reglementaire'] ?? 'aucun') === $tb ? 'selected' : '' ?>><?= e(labelTableau($tb)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Emplacement rayon / armoire</label>
                        <input type="text" name="emplacement" class="form-control" value="<?= e($produitEdit['emplacement'] ?? '') ?>" placeholder="Ex: Rayon A2 / Coffre Stupéfiants">
                    </div>
                    <div class="form-group">
                        <label>Prix d'achat référence (FCFA) *</label>
                        <input type="number" step="1" min="0" name="prix_achat" class="form-control" required value="<?= e((int)($produitEdit['prix_achat'] ?? 0)) ?>">
                    </div>
                    <div class="form-group">
                        <label>Prix de vente public (FCFA) *</label>
                        <input type="number" step="1" min="0" name="prix_vente" class="form-control" required value="<?= e((int)($produitEdit['prix_vente'] ?? 0)) ?>">
                    </div>
                    <div class="form-group">
                        <label>Seuil minimal d'alerte (RG-07)</label>
                        <input type="number" min="0" name="seuil_minimal" class="form-control" required value="<?= e($produitEdit['seuil_minimal'] ?? 10) ?>">
                    </div>
                    <div class="form-group">
                        <label>Seuil maximal souhaité</label>
                        <input type="number" min="1" name="seuil_maximal" class="form-control" required value="<?= e($produitEdit['seuil_maximal'] ?? 100) ?>">
                    </div>
                </div>
                <div style="display:flex;gap:20px;margin-top:8px;flex-wrap:wrap;">
                    <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
                        <input type="checkbox" name="ordonnance_requise" value="1" <?= !empty($produitEdit['ordonnance_requise']) ? 'checked' : '' ?>>
                        <span>Délivrance sur ordonnance médicale obligatoire (EF-05)</span>
                    </label>
                    <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
                        <input type="checkbox" name="lnme" value="1" <?= !empty($produitEdit['lnme']) ? 'checked' : '' ?>>
                        <span>Inscrit sur la LNME (Médicament Essentiel)</span>
                    </label>
                </div>
            </div>
            <div class="modal-footer">
                <a href="produits.php" class="btn btn-outline">Annuler</a>
                <button type="submit" class="btn btn-primary">Enregistrer le produit</button>
            </div>
        </form>
    </div>
</div>

<!-- Modale Catégorie -->
<div class="modal-backdrop" id="modalCategorie">
    <div class="modal-dialog" style="max-width:440px;">
        <div class="modal-header">
            <h3 class="card-title">Nouvelle catégorie de produits</h3>
            <button type="button" class="alert-close" onclick="closeModal('modalCategorie')">×</button>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="ajouter_categorie">
            <div class="modal-body">
                <div class="form-group">
                    <label>Nom de la catégorie *</label>
                    <input type="text" name="nom_categorie" class="form-control" required placeholder="Ex: Antipaludiques, Antibiotiques...">
                </div>
                <div class="form-group">
                    <label>Type</label>
                    <select name="type_categorie" class="form-control">
                        <option value="medicament">Médicament</option>
                        <option value="parapharmacie">Parapharmacie</option>
                        <option value="consommable">Consommable médical</option>
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalCategorie')">Annuler</button>
                <button type="submit" class="btn btn-primary">Ajouter</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
