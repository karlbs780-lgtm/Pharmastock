<?php
declare(strict_types=1);

/**
 * Script CLI de sauvegarde automatique quotidienne (ENF-06)
 * Appelé automatiquement par le lanceur Windows PharmaStock.exe ou le Planificateur de tâches.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Exécution réservée au mode CLI.');
}

require_once __DIR__ . '/includes/backup_service.php';

$force = in_array('--force', $argv ?? [], true);

try {
    db()->query('SELECT 1 FROM utilisateurs LIMIT 1');
} catch (Throwable) {
    exit(0); // Base non encore installée
}

if (!is_dir(BACKUP_PATH)) {
    mkdir(BACKUP_PATH, 0775, true);
}

$todayPattern = BACKUP_PATH . DIRECTORY_SEPARATOR . 'pharmastock_*_' . date('Ymd') . '_*.sql';
$alreadyToday = !empty(glob($todayPattern));

if (!$force && $alreadyToday) {
    echo "[OK] Sauvegarde quotidienne du " . date('d/m/Y') . " deja presente.\n";
    exit(0);
}

try {
    $file = creerFichierSauvegarde($force ? 'pharmastock_manuel' : 'pharmastock_auto');
    auditLog('SAUVEGARDE_AUTO', 'maintenance', 'Sauvegarde SQL automatique générée : ' . $file, null, null, null, 1, 'systeme');
    echo "[SUCCES] Sauvegarde creee : {$file}\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "[ERREUR] " . $e->getMessage() . "\n");
    exit(1);
}
