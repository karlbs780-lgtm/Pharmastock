<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Connecteur PDO sécurisé garantissant l'infalsifiabilité des journaux réglementaires (RG-09 / ENF-05).
 * Bloque toute tentative de UPDATE, DELETE ou TRUNCATE sur `ordonnancier`, `mouvements_stock` et `journal_audit`.
 */
final class PharmaStockPDO extends PDO
{
    private function verifierImmuabilite(string $sql): void
    {
        if (preg_match('/^\s*(UPDATE|DELETE\s+FROM|DELETE|TRUNCATE\s+TABLE|TRUNCATE)\s+`?(ordonnancier|mouvements_stock|journal_audit)`?\b/i', $sql, $m)) {
            $ex = new PDOException(
                sprintf(
                    'SQLSTATE[45000]: RG-09 / ENF-05 : Opération "%s" strictement interdite sur le registre immuable "%s". Passez une écriture complémentaire.',
                    strtoupper($m[1]),
                    strtolower($m[2])
                ),
                45000
            );
            $ex->errorInfo = ['45000', 1644, $ex->getMessage()];
            throw $ex;
        }
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->verifierImmuabilite($query);
        return parent::prepare($query, $options);
    }

    public function exec(string $statement): int|false
    {
        $this->verifierImmuabilite($statement);
        return parent::exec($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->verifierImmuabilite($query);
        if ($fetchMode === null) {
            return parent::query($query);
        }
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

/**
 * Connexion PDO Singleton avec mode d'erreur strict (Exceptions)
 */
final class Database
{
    private static ?PharmaStockPDO $instance = null;

    public static function getConnection(bool $withDbName = true): PharmaStockPDO
    {
        if (self::$instance !== null && $withDbName) {
            return self::$instance;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;%scharset=%s',
            DB_HOST,
            DB_PORT,
            $withDbName ? 'dbname=' . DB_NAME . ';' : '',
            DB_CHARSET
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        $pdo = new PharmaStockPDO($dsn, DB_USER, DB_PASS, $options);

        if ($withDbName) {
            self::$instance = $pdo;
        }

        return $pdo;
    }
}

function db(): PharmaStockPDO
{
    return Database::getConnection(true);
}
