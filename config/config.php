<?php
declare(strict_types=1);

/**
 * Configuration générale de PharmaStock — Version Livrable Production
 * Lit automatiquement `config/pharmastock.ini` s'il existe (sans toucher au code PHP).
 */

date_default_timezone_set('Africa/Douala');

define('ROOT_PATH', dirname(__DIR__));
define('BACKUP_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'backups');

$iniPath = __DIR__ . DIRECTORY_SEPARATOR . 'pharmastock.ini';
$ini = is_file($iniPath) ? (parse_ini_file($iniPath, false, INI_SCANNER_RAW) ?: []) : [];

define('APP_NAME', 'PharmaStock');
define('APP_VERSION', '1.0.0');
define('APP_SUBTITLE', 'Logiciel de Gestion de Stock & Conformité DPML — Officine de Pharmacie');
define('CURRENCY_LABEL', $ini['CURRENCY'] ?? 'FCFA');

define('DB_HOST', (string)($ini['DB_HOST'] ?? getenv('PHARMASTOCK_DB_HOST') ?: '127.0.0.1'));
define('DB_PORT', (string)($ini['DB_PORT'] ?? getenv('PHARMASTOCK_DB_PORT') ?: '3306'));
define('DB_NAME', (string)($ini['DB_NAME'] ?? getenv('PHARMASTOCK_DB_NAME') ?: 'pharmastock_php'));
define('DB_USER', (string)($ini['DB_USER'] ?? getenv('PHARMASTOCK_DB_USER') ?: 'root'));
define('DB_PASS', (string)($ini['DB_PASS'] ?? (getenv('PHARMASTOCK_DB_PASS') !== false ? getenv('PHARMASTOCK_DB_PASS') : '')));
define('DB_CHARSET', 'utf8mb4');

// Durée maximale d'inactivité de session en secondes (par défaut 2 heures)
define('SESSION_TIMEOUT_SECONDS', (int)($ini['SESSION_TIMEOUT'] ?? 7200));
