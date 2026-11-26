<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'magasinier', 'inspecteur']);

$pdo = db();
$canEdit = hasRole(['admin', 'magasinier']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    requireRole(['admin', 'magasinier']);

    $action = $_POST['action'] ?? '';
    if (in_array($action, ['creer', 'modifier'], true)) {
        $id             = (int)($_POST['id'] ?? 0);
        $code           = strtoupper(trim((string)($_POST['code_fournisseur'] ?? '')));
        $raisonSociale  = trim((string)($_POST['raison_sociale'] ?? ''));
        $type           = $_POST['type_fournisseur'] ?? 'grossiste_repartiteur';
        $agrement       = trim((string)($_POST['numero_agrement'] ?? ''));
        $statutAgree    = !empty($_POST['statut_agree']) ? 1 : 0;
        $niu            = trim((string)($_POST['niu'] ?? '')) ?: null;
        $contact        = trim((string)($_POST['contact_nom'] ?? '')) ?: null;
        $telephone      = trim((string)($_POST['telephone'] ?? '')) ?: null;
        $email          = trim((string)($_POST['email'] ?? '')) ?: null;
        $adresse        = trim((string)($_POST['adresse'] ?? '')) ?: null;
        $ville          = trim((string)($_POST['ville'] ?? 'Yaoundé'));
        $delai          = max(0, (int)($_POST['delai_livraison_jours'] ?? 3));
        $actif          = !empty($_POST['actif']) ? 1 : 0;

        if ($code === '' || $raisonSociale === '' || $agrement === '') {
            setFlash('danger', 'Le code, la raison sociale et le numéro d\'agrément DPML/MINSANTE sont obligatoires.');
            header('Location: fournisseurs.php');
            exit;
        }

        try {
            if ($action === 'creer') {
                $stmt = $pdo->prepare(
                    'INSERT INTO fournisseurs
                     (code_fournisseur, raison_sociale, type_fournisseur, numero_agrement, statut_agree, niu,
                      contact_nom, telephone, email, adresse, ville, delai_livraison_jours, actif)
                     VALUES (:code, :rs, :type, :agr, :agree, :niu, :contact, :tel, :email, :adr, :ville, :delai, :actif)'
                );
                $stmt->execute([
                    ':code' => $code, ':rs' => $raisonSociale, ':type' => $type, ':agr' => $agrement,
                    ':agree' => $statutAgree, ':niu' => $niu, ':contact' => $contact, ':tel' => $telephone,
                    ':email' => $email, ':adr' => $adresse, ':ville' => $ville, ':delai' => $delai, ':actif' => $actif,
                ]);
                $fid = (int)$pdo->lastInsertId();
                auditLog('CREATION_FOURNISSEUR', 'approvisionnement', 'Ajout fournisseur ' . $raisonSociale, 'fournisseur', $fid);
                setFlash('success', 'Fournisseur "' . $raisonSociale . '" enregistré.');
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE fournisseurs SET
                     code_fournisseur = :code, raison_sociale = :rs, type_fournisseur = :type,
                     numero_agrement = :agr, statut_agree = :agree, niu = :niu, contact_nom = :contact,
                     telephone = :tel, email = :email, adresse = :adr, ville = :ville,
                     delai_livraison_jours = :delai, actif = :actif
                     WHERE id = :id'
                );
                $stmt->execute([
                    ':code' => $code, ':rs' => $raisonSociale, ':type' => $type, ':agr' => $agrement,
                    ':agree' => $statutAgree, ':niu' => $niu, ':contact' => $contact, ':tel' => $telephone,
                    ':email' => $email, ':adr' => $adresse, ':ville' => $ville, ':delai' => $delai,
                    ':actif' => $actif, ':id' => $id,
                ]);
                auditLog('MODIFICATION_FOURNISSEUR', 'approvisionnement', 'Mise à jour fournisseur ' . $raisonSociale, 'fournisseur', $id);
                setFlash('success', 'Fiche fournisseur mise à jour.');
            }
        } catch (PDOException $e) {
            setFlash('danger', 'Erreur enregistrement fournisseur : ' . $e->getMessage());
        }
        header('Location: fournisseurs.php');
        exit;
    }
}

$fournisseurs = $pdo->query(
    'SELECT f.*,
            (SELECT COUNT(*) FROM commandes c WHERE c.fournisseur_id = f.id) AS nb_commandes,
            (SELECT COUNT(*) FROM livraisons lv WHERE lv.fournisseur_id = f.id) AS nb_livraisons
     FROM fournisseurs f
     ORDER BY f.type_fournisseur = "cename" DESC, f.raison_sociale ASC'
)->fetchAll();

$editId = (int)($_GET['edit'] ?? 0);
$fournEdit = null;
if ($editId > 0 && $canEdit) {
    $st = $pdo->prepare('SELECT * FROM fournisseurs WHERE id = :id');
    $st->execute([':id' => $editId]);
    $fournEdit = $st->fetch() ?: null;
}

$pageTitle = 'Fournisseurs Agréés & Circuits Officiels';
$pageSubtitle = 'Traçabilité des grossistes répartiteurs et de la CENAME — lutte anti-faux médicament (EF-15 / RG-12)';
require_once __DIR__ . '/includes/header.php';
?>

<div class="card">
    <div class="card-header">
        <h2 class="card-title"><?= count($fournisseurs) ?> fournisseur(s) référencé(s)</h2>
        <?php if ($canEdit): ?>
            <button type="button" class="btn btn-primary" onclick="openModal('modalFournisseur')">+ Nouveau fournisseur agréé</button>
        <?php endif; ?>
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Code & Raison sociale</th>
                    <th>Catégorie</th>
                    <th>N° Agrément DPML</th>
                    <th>Contact & Ville</th>
                    <th>Délai moyen</th>
                    <th>Historique</th>
                    <th>Statut Agrément</th>
                    <?php if ($canEdit): ?><th class="text-right">Action</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($fournisseurs as $f): ?>
                    <tr>
                        <td>
                            <strong><?= e($f['raison_sociale']) ?></strong>
                            <div class="text-muted font-mono"><?= e($f['code_fournisseur']) ?><?= $f['niu'] ? ' • NIU: ' . e($f['niu']) : '' ?></div>
                        </td>
                        <td>
                            <?php if ($f['type_fournisseur'] === 'cename'): ?>
                                <span class="badge badge-info">Centrale Publique (CENAME)</span>
                            <?php elseif ($f['type_fournisseur'] === 'grossiste_repartiteur'): ?>
                                <span class="badge badge-neutral">Grossiste répartiteur</span>
                            <?php else: ?>
                                <span class="badge badge-neutral"><?= e(ucfirst(str_replace('_', ' ', $f['type_fournisseur']))) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="font-mono"><?= e($f['numero_agrement']) ?></td>
                        <td>
                            <div><?= e($f['contact_nom'] ?: '—') ?> • <?= e($f['ville']) ?></div>
                            <div class="text-muted"><?= e($f['telephone'] ?: '') ?> <?= $f['email'] ? '• ' . e($f['email']) : '' ?></div>
                        </td>
                        <td><?= (int)$f['delai_livraison_jours'] ?> jour(s)</td>
                        <td><?= (int)$f['nb_commandes'] ?> BC / <?= (int)$f['nb_livraisons'] ?> BL</td>
                        <td>
                            <?php if ((int)$f['statut_agree'] === 1 && (int)$f['actif'] === 1): ?>
                                <span class="badge badge-success">Agréé & Actif</span>
                            <?php else: ?>
                                <span class="badge badge-danger">Suspendu / Non agréé (Bloqué RG-12)</span>
                            <?php endif; ?>
                        </td>
                        <?php if ($canEdit): ?>
                        <td class="text-right">
                            <a href="fournisseurs.php?edit=<?= (int)$f['id'] ?>" class="btn btn-outline btn-sm">Modifier</a>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($canEdit): ?>
<div class="modal-backdrop <?= $fournEdit ? 'open' : '' ?>" id="modalFournisseur">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="card-title"><?= $fournEdit ? 'Modifier le fournisseur' : 'Ajouter un fournisseur agréé' ?></h3>
            <button type="button" class="alert-close" onclick="closeModal('modalFournisseur')">×</button>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="<?= $fournEdit ? 'modifier' : 'creer' ?>">
            <?php if ($fournEdit): ?>
                <input type="hidden" name="id" value="<?= (int)$fournEdit['id'] ?>">
            <?php endif; ?>
            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-group">
                        <label>Code fournisseur *</label>
                        <input type="text" name="code_fournisseur" class="form-control font-mono" required value="<?= e($fournEdit['code_fournisseur'] ?? '') ?>" placeholder="Ex: FRN-LABOREX">
                    </div>
                    <div class="form-group">
                        <label>Raison sociale *</label>
                        <input type="text" name="raison_sociale" class="form-control" required value="<?= e($fournEdit['raison_sociale'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Type d'établissement</label>
                        <select name="type_fournisseur" class="form-control">
                            <option value="cename" <?= ($fournEdit['type_fournisseur'] ?? '') === 'cename' ? 'selected' : '' ?>>CENAME (Circuit public)</option>
                            <option value="grossiste_repartiteur" <?= ($fournEdit['type_fournisseur'] ?? 'grossiste_repartiteur') === 'grossiste_repartiteur' ? 'selected' : '' ?>>Grossiste répartiteur privé</option>
                            <option value="laboratoire" <?= ($fournEdit['type_fournisseur'] ?? '') === 'laboratoire' ? 'selected' : '' ?>>Laboratoire pharmaceutique</option>
                            <option value="autre_agree" <?= ($fournEdit['type_fournisseur'] ?? '') === 'autre_agree' ? 'selected' : '' ?>>Autre distributeur agréé</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>N° Agrément DPML / MINSANTE *</label>
                        <input type="text" name="numero_agrement" class="form-control font-mono" required value="<?= e($fournEdit['numero_agrement'] ?? '') ?>" placeholder="Ex: AGR-DPML-2024-019">
                    </div>
                    <div class="form-group">
                        <label>NIU (Identifiant fiscal)</label>
                        <input type="text" name="niu" class="form-control font-mono" value="<?= e($fournEdit['niu'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Responsable / Contact</label>
                        <input type="text" name="contact_nom" class="form-control" value="<?= e($fournEdit['contact_nom'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Téléphone</label>
                        <input type="text" name="telephone" class="form-control" value="<?= e($fournEdit['telephone'] ?? '') ?>" placeholder="+237 6...">
                    </div>
                    <div class="form-group">
                        <label>Email</label>
                        <input type="email" name="email" class="form-control" value="<?= e($fournEdit['email'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Ville</label>
                        <input type="text" name="ville" class="form-control" value="<?= e($fournEdit['ville'] ?? 'Douala') ?>">
                    </div>
                    <div class="form-group">
                        <label>Délai moyen de livraison (jours)</label>
                        <input type="number" min="0" name="delai_livraison_jours" class="form-control" value="<?= e($fournEdit['delai_livraison_jours'] ?? 2) ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label>Adresse complète</label>
                    <input type="text" name="adresse" class="form-control" value="<?= e($fournEdit['adresse'] ?? '') ?>">
                </div>
                <div style="display:flex;gap:20px;margin-top:8px;">
                    <label style="display:flex;align-items:center;gap:6px;">
                        <input type="checkbox" name="statut_agree" value="1" <?= !isset($fournEdit) || !empty($fournEdit['statut_agree']) ? 'checked' : '' ?>>
                        <span>Agrément DPML en cours de validité (RG-12)</span>
                    </label>
                    <label style="display:flex;align-items:center;gap:6px;">
                        <input type="checkbox" name="actif" value="1" <?= !isset($fournEdit) || !empty($fournEdit['actif']) ? 'checked' : '' ?>>
                        <span>Fournisseur actif</span>
                    </label>
                </div>
            </div>
            <div class="modal-footer">
                <a href="fournisseurs.php" class="btn btn-outline">Annuler</a>
                <button type="submit" class="btn btn-primary">Enregistrer</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
