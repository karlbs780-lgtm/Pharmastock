<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/fefo.php';

if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

function verifyCsrf(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!$token || !hash_equals(csrfToken(), (string)$token)) {
        http_response_code(419);
        die('Jeton de sécurité CSRF invalide ou expiré. Veuillez actualiser la page.');
    }
}

function currentUser(): ?array
{
    return $_SESSION['user'] ?? null;
}

function isLoggedIn(): bool
{
    return !empty($_SESSION['user']['id']);
}

function hasRole(string|array $roles): bool
{
    $user = currentUser();
    if (!$user) {
        return false;
    }
    $allowed = is_array($roles) ? $roles : [$roles];
    return in_array($user['role'], $allowed, true);
}

/**
 * Exige une authentification valide et vérifie si la base est installée
 */
function requireLogin(): void
{
    try {
        db()->query('SELECT 1 FROM utilisateurs LIMIT 1');
    } catch (Throwable) {
        header('Location: install.php');
        exit;
    }

    if (!isLoggedIn()) {
        header('Location: login.php');
        exit;
    }

    // Expiration automatique après inactivité prolongée
    $now = time();
    if (!empty($_SESSION['last_activity_ts']) && ($now - (int)$_SESSION['last_activity_ts']) > SESSION_TIMEOUT_SECONDS) {
        session_unset();
        session_destroy();
        session_start();
        setFlash('warning', 'Votre session a expiré par mesure de sécurité après une période d\'inactivité. Veuillez vous reconnecter.');
        header('Location: login.php');
        exit;
    }
    $_SESSION['last_activity_ts'] = $now;

    // RG-05 : Synchronisation automatique en temps réel des lots périmés vers la quarantaine
    if (empty($_SESSION['quarantaine_sync_ts']) || (time() - (int)$_SESSION['quarantaine_sync_ts']) > 300) {
        synchroniserQuarantaineLotsPerimes((int)$_SESSION['user']['id']);
        $_SESSION['quarantaine_sync_ts'] = time();
    }
}

/**
 * Contrôle d'accès strict par rôle (EF-25, ENF-04, RG-11)
 */
function requireRole(array $roles): void
{
    requireLogin();
    if (!hasRole($roles)) {
        auditLog(
            'ACCES_REFUSE',
            'securite',
            'Tentative d\'accès non autorisée à ' . ($_SERVER['REQUEST_URI'] ?? 'ressource protégée')
        );
        setFlash('danger', 'Accès restreint : votre rôle (' . labelRole(currentUser()['role']) . ') ne permet pas cette opération (RG-11 / EF-25).');
        header('Location: index.php');
        exit;
    }
}
