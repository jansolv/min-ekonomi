<?php

declare(strict_types=1);

namespace MinEkonomi\Core;

use PDO;
use RuntimeException;

/**
 * Central PDO-databasanslutning för MySQL 8.0+ / MariaDB 10.6+ (utf8mb4, prepared statements).
 */
final class Database
{
    private static ?PDO $connection = null;

    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $host = (string) Config::require('db.host');
        $port = (int) Config::get('db.port', 3306);
        $dbname = (string) Config::require('db.database');
        $username = (string) Config::require('db.username');
        $password = (string) Config::get('db.password', '');
        $charset = (string) Config::get('db.charset', 'utf8mb4');

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $host,
            $port,
            $dbname,
            $charset
        );

        $pdo = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);

        // Synka MySQL-sessionens tidszon med PHP:s konfigurerade tidszon
        $offset = date('P');
        $stmt = $pdo->prepare('SET time_zone = :tz');
        $stmt->execute([':tz' => $offset]);

        self::$connection = $pdo;

        return self::$connection;
    }

    public static function setConnection(?PDO $pdo): void
    {
        self::$connection = $pdo;
    }

    /**
     * Släpper nuvarande PDO-anslutning (inför långa externa AI-anrop så MySQL wait_timeout inte triggar).
     */
    public static function reset(): void
    {
        self::$connection = null;
    }

    /**
     * Stänger nuvarande PDO-singleton och öppnar en ny databasanslutning.
     */
    public static function reconnect(): PDO
    {
        self::reset();
        return self::connection();
    }

    /**
     * Kör en callback inuti en databastransaktion med automatisk commit/rollback.
     *
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::connection();
        $started = !$pdo->inTransaction();

        if ($started) {
            $pdo->beginTransaction();
        }

        try {
            $result = $callback($pdo);
            if ($started) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function ping(): bool
    {
        try {
            $pdo = self::connection();
            $val = $pdo->query('SELECT 1')->fetchColumn();
            return (int) $val === 1;
        } catch (\Throwable) {
            return false;
        }
    }
}
