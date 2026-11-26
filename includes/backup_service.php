<?php
declare(strict_types=1);

/**
 * Utilitaire partagé de sauvegarde et restauration SQL (ENF-06)
 * N'utilise pas SHOW COLUMNS afin de rester 100% résilient même si les tables privilèges MariaDB de XAMPP sont endommagées.
 */

require_once __DIR__ . '/helpers.php';

function genererDumpSqlComplet(PDO $pdo): string
{
    $schemaPath = ROOT_PATH . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'schema.sql';
    $schemaSql = (string)file_get_contents($schemaPath);

    $out = "-- ===================================================================\n";
    $out .= "-- Sauvegarde complète PharmaStock v" . APP_VERSION . " — " . date('d/m/Y H:i:s') . "\n";
    $out .= "-- ===================================================================\n\n";
    $out .= $schemaSql . "\n\n";
    $out .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

    $tables = [
        'parametres',
        'utilisateurs',
        'categories',
        'produits',
        'fournisseurs',
        'commandes',
        'commande_lignes',
        'livraisons',
        'lots',
        'livraison_lignes',
        'litiges_fournisseurs',
        'clients',
        'ventes',
        'vente_lignes',
        'inventaires',
        'inventaire_lignes',
        'mouvements_stock',
        'ordonnancier',
        'journal_audit',
    ];

    foreach ($tables as $table) {
        $rows = $pdo->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            continue;
        }

        $insertCols = array_values(array_filter(
            array_keys($rows[0]),
            static fn(string $col): bool => !($table === 'inventaire_lignes' && $col === 'ecart')
        ));
        $colList = '`' . implode('`, `', $insertCols) . '`';

        foreach ($rows as $row) {
            $vals = [];
            foreach ($insertCols as $cName) {
                $v = $row[$cName];
                $vals[] = ($v === null) ? 'NULL' : $pdo->quote((string)$v);
            }
            $out .= "INSERT INTO `{$table}` ({$colList}) VALUES (" . implode(', ', $vals) . ");\n";
        }
        $out .= "\n";
    }

    $out .= "SET FOREIGN_KEY_CHECKS = 1;\n";
    return $out;
}

function creerFichierSauvegarde(string $prefixe = 'pharmastock_backup'): string
{
    if (!is_dir(BACKUP_PATH)) {
        mkdir(BACKUP_PATH, 0775, true);
    }
    $pdo = db();
    $sql = genererDumpSqlComplet($pdo);
    $filename = $prefixe . '_' . date('Ymd_His') . '.sql';
    file_put_contents(BACKUP_PATH . DIRECTORY_SEPARATOR . $filename, $sql);
    setParametre('derniere_sauvegarde', date('Y-m-d H:i:s'));
    return $filename;
}

/**
 * Restaure une sauvegarde SQL complète en utilisant une connexion PDO brute d'administration
 */
function restaurerDumpSql(string $sqlContent): int
{
    if (!str_contains($sqlContent, 'CREATE TABLE utilisateurs') && !str_contains($sqlContent, 'CREATE TABLE `utilisateurs`')) {
        throw new RuntimeException('Le fichier fourni n\'est pas une sauvegarde PharmaStock valide.');
    }

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
    $rawPdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    $cleanLines = [];
    foreach (explode("\n", $sqlContent) as $line) {
        $trim = trim($line);
        if ($trim === '' || str_starts_with($trim, '--')) {
            continue;
        }
        $cleanLines[] = $line;
    }

    $statements = preg_split('/;\s*(\r?\n|$)/', implode("\n", $cleanLines)) ?: [];
    $executed = 0;
    foreach ($statements as $stmt) {
        $s = trim($stmt);
        if ($s === '') {
            continue;
        }
        $rawPdo->exec($s);
        $executed++;
    }

    return $executed;
}
