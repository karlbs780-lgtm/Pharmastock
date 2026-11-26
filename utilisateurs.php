<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'inspecteur']);

$pdo = db();
$isAdmin = hasRole('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    requireRole(['admin']); // RG-11

    $action = $_POST['action'] ?? '';

    if (in_array($action, ['creer', 'modifier'], true)) {
        $id          = (int)($_POST['id'] ?? 0);
        $identifiant = trim((string)($_POST['identifiant'] ?? ''));
        $nomComplet  = trim((string)($_POST['nom_complet'] ?? ''));
        $email       = trim((string)($_POST['email'] ?? '')) ?: null;
        $tel         = trim((string)($_POST['telephone'] ?? '')) ?: null;
        $role        = $_POST['role'] ?? 'vendeur';
        $numOrdre    = trim((string)($_POST['numero_ordre'] ?? '')) ?: null;
        $mdp         = (string)($_POST['mot_de_passe'] ?? '');
        $actif       = !empty($_POST['actif']) ? 1 : 0;

        if ($id === (int)currentUser()['id'] && $actif === 0) {
            setFlash('danger', 'Vous ne pouvez pas désactiver votre propre compte administrateur.');
            header('Location: utilisateurs.php');
            exit;
        }

        try {
            if ($action === 'creer') {
                if ($identifiant === '' || $nomComplet === '' || strlen($mdp) < 6) {
                    throw new RuntimeException('Identifiant, nom complet et mot de passe (6 caractères min.) requis.');
                }
                // ENF-03 : Hachage Bcrypt fort, aucun mot de passe en clair
                $hash = password_hash($mdp, PASSWORD_BCRYPT);
                $stmt = $pdo->prepare(
                    'INSERT INTO utilisateurs (identifiant, nom_complet, email, telephone, mot_de_passe_hash, role, numero_ordre, actif)
                     VALUES (:ident, :nom, :email, :tel, :hash, :role, :ordre, :actif)'
                );
                $stmt->execute([
                    ':ident' => $identifiant, ':nom' => $nomComplet, ':email' => $email, ':tel' => $tel,
                    ':hash' => $hash, ':role' => $role, ':ordre' => $numOrdre, ':actif' => $actif,
                ]);
                auditLog('CREATION_UTILISATEUR', 'securite', 'Création du compte ' . $identifiant . ' (' . $role . ')', 'utilisateur', $pdo->lastInsertId());
                setFlash('success', 'Compte utilisateur "' . $identifiant . '" créé.');
            } else {
                $sql = 'UPDATE utilisateurs SET nom_complet = :nom, email = :email, telephone = :tel, role = :role, numero_ordre = :ordre, actif = :actif';
                $params = [':nom' => $nomComplet, ':email' => $email, ':tel' => $tel, ':role' => $role, ':ordre' => $numOrdre, ':actif' => $actif, ':id' => $id];
                if ($mdp !== '') {
                    if (strlen($mdp) < 6) {
                        throw new RuntimeException('Le nouveau mot de passe doit contenir au moins 6 caractères.');
                    }
                    $sql .= ', mot_de_passe_hash = :hash';
                    $params[':hash'] = password_hash($mdp, PASSWORD_BCRYPT);
                }
                $sql .= ' WHERE id = :id';
                $pdo->prepare($sql)->execute($params);
                auditLog('MODIFICATION_UTILISATEUR', 'securite', 'Mise à jour des droits/infos de ' . $nomComplet, 'utilisateur', $id);
                setFlash('success', 'Utilisateur mis à jour.');
            }
        } catch (Throwable $e) {
            setFlash('danger', $e->getMessage());
        }
        header('Location: utilisateurs.php');
        exit;
    }
}

$utilisateurs = $pdo->query('SELECT * FROM utilisateurs ORDER BY role ASC, nom_complet ASC')->fetchAll();
$journauxAudit = $pdo->query('SELECT * FROM journal_audit ORDER BY id DESC LIMIT 120')->fetchAll();

$editId = (int)($_GET['edit'] ?? 0);
$userEdit = null;
if ($editId > 0 && $isAdmin) {
    $st = $pdo->prepare('SELECT * FROM utilisateurs WHERE id = :id');
    $st->execute([':id' => $editId]);
    $userEdit = $st->fetch() ?: null;
}

$pageTitle = 'Utilisateurs, Rôles & Journal d\'Audit Sécurité';
$pageSubtitle = 'Habilitations du personnel (Loi n° 90/035) et traçabilité horodatée des opérations sensibles (EF-24 à EF-26 / ENF-03 à ENF-05)';
require_once __DIR__ . '/includes/header.php';
?>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">Personnel de l'officine et habilitations (EF-25 / RG-11)</h2>
        <?php if ($isAdmin): ?>
            <button type="button" class="btn btn-primary" onclick="openModal('modalUser')">+ Nouvel utilisateur</button>
        <?php endif; ?>
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Identifiant</th>
                    <th>Nom complet</th>
                    <th>Rôle & Droits</th>
                    <th>N° Ordre ONPC</th>
                    <th>Dernière connexion</th>
                    <th>Statut</th>
                    <?php if ($isAdmin): ?><th class="text-right">Action</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($utilisateurs as $u): ?>
                    <tr>
                        <td class="font-mono"><strong><?= e($u['identifiant']) ?></strong></td>
                        <td>
                            <strong><?= e($u['nom_complet']) ?></strong>
                            <div class="text-muted"><?= e($u['email'] ?: '') ?> <?= $u['telephone'] ? '• ' . e($u['telephone']) : '' ?></div>
                        </td>
                        <td><span class="badge badge-info"><?= e(labelRole($u['role'])) ?></span></td>
                        <td class="font-mono"><?= e($u['numero_ordre'] ?: '—') ?></td>
                        <td><?= formatDate($u['derniere_connexion'], true) ?></td>
                        <td>
                            <?php if ((int)$u['actif'] === 1): ?>
                                <span class="badge badge-success">Actif</span>
                            <?php else: ?>
                                <span class="badge badge-danger">Désactivé</span>
                            <?php endif; ?>
                        </td>
                        <?php if ($isAdmin): ?>
                        <td class="text-right">
                            <a href="utilisateurs.php?edit=<?= (int)$u['id'] ?>" class="btn btn-outline btn-sm">Modifier</a>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Journal d'audit infalsifiable -->
<div class="card">
    <div class="card-header">
        <h2 class="card-title">Journal d'audit des opérations sensibles (EF-26 / ENF-05)</h2>
        <button type="button" class="btn btn-outline btn-sm no-print" onclick="window.print()">Imprimer le journal</button>
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Horodatage</th>
                    <th>Utilisateur (Rôle)</th>
                    <th>Module</th>
                    <th>Code Action</th>
                    <th>Description détaillée</th>
                    <th>IP</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($journauxAudit as $ja): ?>
                    <tr>
                        <td class="font-mono"><?= formatDate($ja['date_action'], true) ?></td>
                        <td>
                            <strong><?= e($ja['identifiant_saisi'] ?: 'système') ?></strong>
                            <?php if ($ja['role_utilisateur']): ?>
                                <div class="text-muted"><?= e($ja['role_utilisateur']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge badge-neutral"><?= e($ja['module']) ?></span></td>
                        <td class="font-mono"><?= e($ja['action_code']) ?></td>
                        <td><?= e($ja['description']) ?></td>
                        <td class="font-mono text-muted"><?= e($ja['adresse_ip']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($isAdmin): ?>
<div class="modal-backdrop <?= $userEdit ? 'open' : '' ?>" id="modalUser">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="card-title"><?= $userEdit ? 'Modifier l\'utilisateur' : 'Créer un compte utilisateur' ?></h3>
            <button type="button" class="alert-close" onclick="closeModal('modalUser')">×</button>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="<?= $userEdit ? 'modifier' : 'creer' ?>">
            <?php if ($userEdit): ?>
                <input type="hidden" name="id" value="<?= (int)$userEdit['id'] ?>">
            <?php endif; ?>
            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-group">
                        <label>Identifiant de connexion *</label>
                        <input type="text" name="identifiant" class="form-control font-mono" <?= $userEdit ? 'readonly' : 'required' ?> value="<?= e($userEdit['identifiant'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Nom complet *</label>
                        <input type="text" name="nom_complet" class="form-control" required value="<?= e($userEdit['nom_complet'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Rôle dans l'officine (EF-25) *</label>
                        <select name="role" class="form-control">
                            <?php foreach (['admin', 'vendeur', 'magasinier', 'inspecteur'] as $r): ?>
                                <option value="<?= $r ?>" <?= ($userEdit['role'] ?? 'vendeur') === $r ? 'selected' : '' ?>><?= e(labelRole($r)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>N° Ordre des Pharmaciens (ONPC)</label>
                        <input type="text" name="numero_ordre" class="form-control font-mono" value="<?= e($userEdit['numero_ordre'] ?? '') ?>" placeholder="Ex: ONPC-1402">
                    </div>
                    <div class="form-group">
                        <label>Téléphone</label>
                        <input type="text" name="telephone" class="form-control" value="<?= e($userEdit['telephone'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Email</label>
                        <input type="email" name="email" class="form-control" value="<?= e($userEdit['email'] ?? '') ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label><?= $userEdit ? 'Nouveau mot de passe (laisser vide pour conserver l\'actuel)' : 'Mot de passe initial (haché Bcrypt — ENF-03) *' ?></label>
                    <input type="password" name="mot_de_passe" class="form-control" <?= $userEdit ? '' : 'required minlength="6"' ?>>
                </div>
                <label style="display:flex;align-items:center;gap:6px;margin-top:8px;">
                    <input type="checkbox" name="actif" value="1" <?= !isset($userEdit) || !empty($userEdit['actif']) ? 'checked' : '' ?>>
                    <span>Compte actif (autorisé à se connecter)</span>
                </label>
            </div>
            <div class="modal-footer">
                <a href="utilisateurs.php" class="btn btn-outline">Annuler</a>
                <button type="submit" class="btn btn-primary">Enregistrer</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
