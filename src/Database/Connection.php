<?php
declare(strict_types=1);

namespace NightWatch\Database;

use NightWatch\Config;
use NightWatch\Support\TimeUtil;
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
     * Retries transient connection-saturation errors (e.g. shared-hosting max_user_connections bursts).
     */
    public static function get(int $retryBudgetMs = 1500): PDO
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

        $deadlineMs = TimeUtil::nowMs() + max(0, $retryBudgetMs);
        while (true) {
            try {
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
            } catch (PDOException $e) {
                self::$pdo = null;
                if (!self::isTransientConnectError($e) || TimeUtil::nowMs() >= $deadlineMs) {
                    throw $e;
                }
                usleep(random_int(15000, 40000));
            }
        }
    }

    /**
     * Explicitly drop the cached PDO handle so idle polling workers free DB connection slots.
     */
    public static function disconnect(): void
    {
        self::$pdo = null;
    }

    /**
     * Ping database connectivity for readiness checks.
     */
    public static function ping(): bool
    {
        try {
            self::get(400)->query('SELECT 1');
            return true;
        } catch (PDOException) {
            self::$pdo = null;
            return false;
        }
    }

    private static function isTransientConnectError(PDOException $e): bool
    {
        $driverCode = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
        if (in_array($driverCode, [1040, 1203, 2002, 2003, 2006, 2013], true)) {
            return true;
        }
        $msg = $e->getMessage();
        return stripos($msg, 'max_user_connections') !== false
            || stripos($msg, 'too many connections') !== false
            || stripos($msg, 'server has gone away') !== false
            || stripos($msg, 'lost connection') !== false;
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
