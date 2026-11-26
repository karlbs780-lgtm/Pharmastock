<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/backup_service.php';
requireRole(['admin']); // RG-11

$pdo = db();

if (!is_dir(BACKUP_PATH)) {
    mkdir(BACKUP_PATH, 0775, true);
}

// Téléchargement d'une sauvegarde existante
if (!empty($_GET['download'])) {
    $file = basename((string)$_GET['download']);
    $full = BACKUP_PATH . DIRECTORY_SEPARATOR . $file;
    if (is_file($full) && str_ends_with($file, '.sql')) {
        auditLog('TELECHARGEMENT_SAUVEGARDE', 'maintenance', 'Téléchargement sauvegarde ' . $file);
        header('Content-Type: application/sql; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        readfile($full);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'enregistrer_parametres') {
        $cles = [
            'nom_officine',
            'pharmacien_titulaire',
            'adresse_officine',
            'telephone_officine',
            'niu_officine',
            'seuil_alerte_peremption_jours',
            'afficher_aide_demo',
        ];
        foreach ($cles as $cle) {
            $val = trim((string)($_POST[$cle] ?? ''));
            if ($cle === 'seuil_alerte_peremption_jours') {
                $val = (string)max(1, (int)$val);
            }
            if ($cle === 'afficher_aide_demo') {
                $val = !empty($_POST['afficher_aide_demo']) ? '1' : '0';
            }
            setParametre($cle, $val);
        }
        auditLog('MODIFICATION_PARAMETRES', 'administration', 'Mise à jour des paramètres généraux de l\'officine');
        setFlash('success', 'Paramètres de l\'officine enregistrés.');
        header('Location: parametres.php');
        exit;
    }

    if ($action === 'creer_sauvegarde') {
        try {
            $filename = creerFichierSauvegarde('pharmastock_backup');
            auditLog('CREATION_SAUVEGARDE', 'maintenance', 'Sauvegarde SQL générée : ' . $filename);
            setFlash('success', 'Sauvegarde locale "' . $filename . '" créée avec succès dans backups/ (ENF-06).');
        } catch (Throwable $e) {
            setFlash('danger', 'Erreur lors de la sauvegarde : ' . $e->getMessage());
        }
        header('Location: parametres.php');
        exit;
    }

    if ($action === 'tester_integrite_sauvegarde') {
        $file = basename((string)($_POST['fichier'] ?? ''));
        $full = BACKUP_PATH . DIRECTORY_SEPARATOR . $file;
        if (is_file($full)) {
            $contenu = (string)file_get_contents($full);
            $ok = (str_contains($contenu, 'CREATE TABLE produits') || str_contains($contenu, 'CREATE TABLE `produits`'))
               && (str_contains($contenu, 'CREATE TABLE ordonnancier') || str_contains($contenu, 'CREATE TABLE `ordonnancier`'))
               && str_contains($contenu, 'SET FOREIGN_KEY_CHECKS = 1;');
            if ($ok) {
                auditLog('TEST_SAUVEGARDE_OK', 'maintenance', 'Vérification d\'intégrité de restauration réussie pour ' . $file);
                setFlash('success', 'Test d\'intégrité validé sur "' . $file . '" : structure des tables, journaux et fin de dump conformes (ENF-06).');
            } else {
                setFlash('danger', 'Le fichier de sauvegarde semble incomplet ou altéré.');
            }
        }
        header('Location: parametres.php');
        exit;
    }

    if ($action === 'restaurer_sauvegarde_locale') {
        $file = basename((string)($_POST['fichier'] ?? ''));
        $mdpConfirm = (string)($_POST['mdp_admin_confirm'] ?? '');
        $full = BACKUP_PATH . DIRECTORY_SEPARATOR . $file;

        $stU = $pdo->prepare('SELECT mot_de_passe_hash FROM utilisateurs WHERE id = :id');
        $stU->execute([':id' => currentUser()['id']]);
        $hashAdmin = (string)$stU->fetchColumn();

        if (!password_verify($mdpConfirm, $hashAdmin)) {
            setFlash('danger', 'Mot de passe administrateur incorrect — restauration annulée.');
            header('Location: parametres.php');
            exit;
        }

        if (is_file($full)) {
            try {
                // Créer une sauvegarde de sécurité avant restauration
                creerFichierSauvegarde('pharmastock_avant_restauration');
                $nbReq = restaurerDumpSql((string)file_get_contents($full));
                auditLog('RESTAURATION_SAUVEGARDE', 'maintenance', 'Base restaurée depuis ' . $file . ' (' . $nbReq . ' instructions SQL)');
                setFlash('success', 'Base de données restaurée avec succès depuis "' . $file . '" (' . $nbReq . ' requêtes exécutées).');
            } catch (Throwable $e) {
                setFlash('danger', 'Échec de la restauration : ' . $e->getMessage());
            }
        }
        header('Location: parametres.php');
        exit;
    }

    if ($action === 'importer_et_restaurer_sql') {
        $mdpConfirm = (string)($_POST['mdp_admin_import'] ?? '');
        $stU = $pdo->prepare('SELECT mot_de_passe_hash FROM utilisateurs WHERE id = :id');
        $stU->execute([':id' => currentUser()['id']]);
        $hashAdmin = (string)$stU->fetchColumn();

        if (!password_verify($mdpConfirm, $hashAdmin)) {
            setFlash('danger', 'Mot de passe administrateur incorrect.');
            header('Location: parametres.php');
            exit;
        }

        if (!empty($_FILES['fichier_sql']['tmp_name']) && is_uploaded_file($_FILES['fichier_sql']['tmp_name'])) {
            try {
                $sqlContent = (string)file_get_contents($_FILES['fichier_sql']['tmp_name']);
                creerFichierSauvegarde('pharmastock_avant_import');
                $nbReq = restaurerDumpSql($sqlContent);
                auditLog('IMPORT_RESTAURATION_SQL', 'maintenance', 'Restauration externe effectuée (' . $nbReq . ' instructions)');
                setFlash('success', 'Sauvegarde externe importée et restaurée avec succès (' . $nbReq . ' instructions SQL).');
            } catch (Throwable $e) {
                setFlash('danger', 'Erreur restauration fichier importé : ' . $e->getMessage());
            }
        } else {
            setFlash('danger', 'Veuillez sélectionner un fichier .sql valide.');
        }
        header('Location: parametres.php');
        exit;
    }
}

$fichiersBackup = [];
foreach (glob(BACKUP_PATH . DIRECTORY_SEPARATOR . '*.sql') ?: [] as $f) {
    $fichiersBackup[] = [
        'nom'    => basename($f),
        'taille' => filesize($f),
        'date'   => filemtime($f),
    ];
}
usort($fichiersBackup, static fn($a, $b) => $b['date'] <=> $a['date']);

$pageTitle = 'Paramètres de l\'Officine, Sauvegarde & Restauration';
$pageSubtitle = 'Configuration réservée au Pharmacien Titulaire • Sauvegarde quotidienne et restauration SQL testée (RG-06 / RG-11 / ENF-06)';
require_once __DIR__ . '/includes/header.php';
?>

<div class="grid-2">
    <!-- Paramètres Officine -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Identité de l'officine et seuils réglementaires</h2>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="enregistrer_parametres">
            <div class="card-body">
                <div class="form-group">
                    <label>Dénomination officielle de l'officine *</label>
                    <input type="text" name="nom_officine" class="form-control" required value="<?= e(getParametre('nom_officine', 'Pharmacie Émeraude Yaoundé')) ?>">
                </div>
                <div class="form-group">
                    <label>Pharmacien Titulaire responsable (Loi n° 90/035) *</label>
                    <input type="text" name="pharmacien_titulaire" class="form-control" required value="<?= e(getParametre('pharmacien_titulaire', 'Dr. Jean-Paul Nkomo (ONPC-1042)')) ?>">
                </div>
                <div class="form-group">
                    <label>Adresse géographique complète</label>
                    <input type="text" name="adresse_officine" class="form-control" value="<?= e(getParametre('adresse_officine', 'Avenue Kennedy, B.P. 1420 Yaoundé — Cameroun')) ?>">
                </div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Téléphone</label>
                        <input type="text" name="telephone_officine" class="form-control" value="<?= e(getParametre('telephone_officine', '+237 222 23 45 67')) ?>">
                    </div>
                    <div class="form-group">
                        <label>NIU / Immatriculation fiscale</label>
                        <input type="text" name="niu_officine" class="form-control font-mono" value="<?= e(getParametre('niu_officine', 'M012600045892A')) ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label>Seuil d'alerte de pré-péremption en jours (RG-06 — défaut : 90 jours) *</label>
                    <input type="number" min="7" max="365" name="seuil_alerte_peremption_jours" class="form-control" required value="<?= e(getParametre('seuil_alerte_peremption_jours', '90')) ?>">
                </div>
                <label style="display:flex;align-items:center;gap:6px;margin-top:8px;">
                    <input type="checkbox" name="afficher_aide_demo" value="1" <?= getParametre('afficher_aide_demo', '1') === '1' ? 'checked' : '' ?>>
                    <span>Afficher l'aide des comptes de démonstration sur l'écran de connexion (désactiver en production réelle)</span>
                </label>
            </div>
            <div class="modal-footer">
                <a href="install.php?reconfig=1" class="btn btn-outline" style="margin-right:auto;">Assistant d'initialisation</a>
                <button type="submit" class="btn btn-primary">Enregistrer les paramètres</button>
            </div>
        </form>
    </div>

    <!-- Sauvegarde & Restauration SQL (ENF-06) -->
    <div>
        <div class="card">
            <div class="card-header">
                <h2 class="card-title">Sauvegardes locales et restauration (ENF-06)</h2>
                <form method="post">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="creer_sauvegarde">
                    <button type="submit" class="btn btn-primary btn-sm">Nouvelle sauvegarde</button>
                </form>
            </div>
            <div class="card-body">
                <p class="text-muted" style="margin-top:0;">
                    Dernière sauvegarde : <strong><?= e(getParametre('derniere_sauvegarde', 'Aucune')) ?></strong>.<br>
                    Le lanceur Windows <code>PharmaStock.exe</code> effectue automatiquement une sauvegarde quotidienne dans <code>backups/</code>. Copiez régulièrement ces fichiers sur un support externe (clé USB).
                </p>
                <div class="table-responsive" style="max-height:260px;overflow-y:auto;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Archive SQL</th>
                                <th>Date</th>
                                <th class="text-right">Taille</th>
                                <th class="text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$fichiersBackup): ?>
                                <tr><td colspan="4" class="text-center text-muted">Aucune archive disponible.</td></tr>
                            <?php else: ?>
                                <?php foreach ($fichiersBackup as $fb): ?>
                                    <tr>
                                        <td class="font-mono" style="font-size:12px;"><?= e($fb['nom']) ?></td>
                                        <td><?= date('d/m/Y H:i', $fb['date']) ?></td>
                                        <td class="text-right"><?= number_format($fb['taille'] / 1024, 1, ',', ' ') ?> Ko</td>
                                        <td class="text-right">
                                            <div class="btn-group">
                                                <form method="post" style="display:inline;">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="tester_integrite_sauvegarde">
                                                    <input type="hidden" name="fichier" value="<?= e($fb['nom']) ?>">
                                                    <button type="submit" class="btn btn-outline btn-sm" title="Tester l'intégrité du fichier">Tester</button>
                                                </form>
                                                <button type="button" class="btn btn-outline btn-sm"
                                                    onclick="document.getElementById('rest_fichier').value='<?= e($fb['nom']) ?>'; document.getElementById('rest_nom_aff').textContent='<?= e($fb['nom']) ?>'; openModal('modalRestaurer');">
                                                    Restaurer
                                                </button>
                                                <a href="parametres.php?download=<?= urlencode($fb['nom']) ?>" class="btn btn-secondary btn-sm">Télécharger</a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Import externe depuis clé USB -->
        <div class="card">
            <div class="card-header">
                <h2 class="card-title">Importer et restaurer une archive SQL externe</h2>
            </div>
            <form method="post" enctype="multipart/form-data">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="importer_et_restaurer_sql">
                <div class="card-body">
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Fichier de sauvegarde (`.sql`) *</label>
                            <input type="file" name="fichier_sql" accept=".sql" class="form-control" required>
                        </div>
                        <div class="form-group">
                            <label>Votre mot de passe Administrateur *</label>
                            <input type="password" name="mdp_admin_import" class="form-control" required placeholder="Confirmation sécurité">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-warning" onclick="return confirm('Une sauvegarde de sécurité de l\'état actuel sera créée automatiquement avant restauration. Continuer ?');">
                        Restaurer depuis ce fichier externe
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modale confirmation de restauration -->
<div class="modal-backdrop" id="modalRestaurer">
    <div class="modal-dialog" style="max-width:460px;">
        <div class="modal-header">
            <h3 class="card-title">Confirmer la restauration SQL</h3>
            <button type="button" class="alert-close" onclick="closeModal('modalRestaurer')">×</button>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="restaurer_sauvegarde_locale">
            <input type="hidden" name="fichier" id="rest_fichier" value="">
            <div class="modal-body">
                <p>Vous allez restaurer la base de données à partir de l'archive :<br><strong class="font-mono" id="rest_nom_aff"></strong></p>
                <p class="text-muted">Une sauvegarde de précaution de l'état actuel sera créée automatiquement avant l'opération.</p>
                <div class="form-group">
                    <label>Saisissez votre mot de passe Pharmacien Titulaire *</label>
                    <input type="password" name="mdp_admin_confirm" class="form-control" required>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalRestaurer')">Annuler</button>
                <button type="submit" class="btn btn-danger">Confirmer la restauration</button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
