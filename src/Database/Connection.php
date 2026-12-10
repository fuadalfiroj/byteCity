<?php
declare(strict_types=1);

namespace NightWatch\Database;

use NightWatch\Config;
use PDO;
use PDOException;

/**
 * Pure-PHP PDO connection manager for MySQL / MariaDB.
 */
final class Connection
{
    private static ?PDO $pdo = null;

    /**
     * Get the shared request-scoped PDO connection configured for strict binary UTF-8 and native integers.
     */
    public static function get(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $cfg = Config::load()['db'];
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $cfg['host'],
            $cfg['port'],
            $cfg['name']
        );

        self::$pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => 5,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES 'utf8mb4' COLLATE 'utf8mb4_bin'",
        ]);

        self::$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        self::$pdo->exec("SET SESSION innodb_lock_wait_timeout = 8, SESSION time_zone = '+06:00'");

        return self::$pdo;
    }

    /**
     * Ping database connectivity for readiness checks.
     */
    public static function ping(): bool
    {
        try {
            self::get()->query('SELECT 1');
            return true;
        } catch (PDOException) {
            self::$pdo = null;
            return false;
        }
    }

    /**
     * Ensure schema tables exist (useful for automated fresh-DB bootstrap).
     */
    public static function ensureSchema(PDO $pdo): void
    {
        $schemaPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'schema.sql';
        $sql = file_get_contents($schemaPath);
        if ($sql === false) {
            throw new \RuntimeException('Unable to read sql/schema.sql');
        }
        $statements = array_filter(array_map('trim', explode(';', $sql)));
        foreach ($statements as $stmt) {
            if ($stmt !== '') {
                $pdo->exec($stmt);
            }
        }
    }
}
