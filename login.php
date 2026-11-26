<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

// Vérifier si la base est initialisée
try {
    db()->query('SELECT 1 FROM utilisateurs LIMIT 1');
} catch (Throwable) {
    header('Location: install.php');
    exit;
}

if (isLoggedIn()) {
    header('Location: index.php');
    exit;
}

$erreur = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $identifiant = trim((string)($_POST['identifiant'] ?? ''));
    $motDePasse  = (string)($_POST['mot_de_passe'] ?? '');

    if ($identifiant === '' || $motDePasse === '') {
        $erreur = 'Veuillez renseigner votre identifiant et votre mot de passe.';
    } else {
        $stmt = db()->prepare('SELECT * FROM utilisateurs WHERE identifiant = :ident LIMIT 1');
        $stmt->execute([':ident' => $identifiant]);
        $u = $stmt->fetch();

        if ($u && (int)$u['actif'] === 1 && password_verify($motDePasse, $u['mot_de_passe_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id'           => (int)$u['id'],
                'identifiant'  => $u['identifiant'],
                'nom_complet'  => $u['nom_complet'],
                'role'         => $u['role'],
                'numero_ordre' => $u['numero_ordre'],
            ];

            db()->prepare('UPDATE utilisateurs SET derniere_connexion = NOW() WHERE id = :id')
                ->execute([':id' => $u['id']]);

            auditLog('CONNEXION_REUSSIE', 'securite', 'Connexion réussie de ' . $u['nom_complet'], 'utilisateur', $u['id']);
            synchroniserQuarantaineLotsPerimes((int)$u['id']);

            header('Location: index.php');
            exit;
        }

        auditLog(
            'CONNEXION_ECHOUEE',
            'securite',
            'Échec d\'authentification pour l\'identifiant "' . $identifiant . '"',
            'utilisateur',
            $u['id'] ?? null,
            null,
            null,
            $identifiant
        );
        $erreur = 'Identifiant invalide, mot de passe incorrect ou compte désactivé.';
    }
}

$nomOfficine = getParametre('nom_officine', 'Pharmacie Centrale Cameroun');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Connexion — <?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/x-icon" href="assets/PharmaStock.ico">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<div class="auth-page">
    <div class="auth-card">
        <div style="display:flex;align-items:center;gap:12px;margin-bottom:20px;padding-bottom:14px;border-bottom:1px solid var(--line-200);">
            <div class="brand-logo">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2">
                    <path d="M12 5v14M5 12h14"/>
                </svg>
            </div>
            <div>
                <div style="font-size:16px;font-weight:700;color:var(--ink-900);letter-spacing:0.05em;">PHARMASTOCK</div>
                <div style="font-size:12px;color:var(--ink-500);"><?= e($nomOfficine) ?> • Référentiel DPML</div>
            </div>
        </div>

        <h2 style="margin:0 0 5px;font-size:15.5px;font-weight:600;color:var(--ink-900);">Authentification du personnel habilité</h2>
        <p style="margin:0 0 16px;font-size:12px;color:var(--ink-500);">Accès contrôlé conformément à la Loi n° 90/035 (EF-24 / ENF-04).</p>

        <?php if ($erreur): ?>
            <div class="alert alert-danger"><?= e($erreur) ?></div>
        <?php endif; ?>

        <form method="post" autocomplete="off">
            <?= csrfField() ?>
            <div class="form-group">
                <label for="identifiant">Identifiant utilisateur</label>
                <input type="text" id="identifiant" name="identifiant" class="form-control" required autofocus value="<?= e($_POST['identifiant'] ?? '') ?>" placeholder="Ex: admin">
            </div>
            <div class="form-group">
                <label for="mot_de_passe">Mot de passe</label>
                <input type="password" id="mot_de_passe" name="mot_de_passe" class="form-control" required placeholder="••••••••">
            </div>
            <button type="submit" class="btn btn-primary btn-lg btn-block" style="margin-top:8px;">Se connecter à l'officine</button>
        </form>

        <?php if (getParametre('afficher_aide_demo', '1') === '1'): ?>
        <div class="section-note" style="margin-top:20px;margin-bottom:0;font-size:12px;">
            <div style="font-weight:600;color:var(--ink-800);margin-bottom:6px;">Comptes de démonstration préconfigurés :</div>
            <div style="display:grid;gap:3px;color:var(--ink-600);">
                <div>• <code>admin</code> / <code>Admin@2026</code> — Pharmacien Titulaire</div>
                <div>• <code>vendeur</code> / <code>Vendeur@2026</code> — Pharmacien / Vendeur</div>
                <div>• <code>magasinier</code> / <code>Stock@2026</code> — Gestionnaire de stock</div>
                <div>• <code>inspecteur</code> / <code>Dpml@2026</code> — Inspection DPML (lecture/export)</div>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
