<?php
declare(strict_types=1);

/**
 * Routeur de sécurité pour le serveur embarqué de PharmaStock (mode desktop monoposte)
 * Bloque strictement tout accès HTTP aux dossiers internes, sauvegardes SQL et fichiers système.
 */

$uri = urldecode((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));

// Interdire tout accès aux répertoires sensibles ou fichiers cachés / SQL / INI / scripts système
$forbiddenPatterns = [
    '#^/(config|database|backups|includes|launcher|Livrable)(/|$)#i',
    '#^/\.#',
    '#\.(sql|ini|bat|cs|md|log|sh)$#i',
    '#^/cli_backup\.php$#i',
    '#^/router\.php$#i',
];

foreach ($forbiddenPatterns as $pattern) {
    if (preg_match($pattern, $uri)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        echo '403 Accès interdit — Ressource interne protégée par PharmaStock.';
        return true;
    }
}

$filePath = __DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $uri);
if ($uri !== '/' && is_file($filePath)) {
    return false; // Laisser PHP servir la ressource statique ou la page .php autorisée
}

if ($uri === '/' || $uri === '') {
    require __DIR__ . DIRECTORY_SEPARATOR . 'index.php';
    return true;
}

http_response_code(404);
header('Content-Type: text/html; charset=UTF-8');
echo '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><title>Page introuvable — PharmaStock</title><link rel="stylesheet" href="/assets/css/style.css"></head><body><div class="auth-page"><div class="auth-card"><h2>Page introuvable (404)</h2><p class="text-muted">La ressource demandée n\'existe pas dans PharmaStock.</p><a href="/index.php" class="btn btn-primary btn-block">Retour au tableau de bord</a></div></div></body></html>';
return true;
