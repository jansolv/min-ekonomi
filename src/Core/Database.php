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
     * Returnerar true om felet indikerar en tappad MySQL-anslutning (felkod 2006 / 2013).
     */
    public static function isConnectionLostException(\Throwable $e): bool
    {
        if ($e instanceof \PDOException) {
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if ($driverCode === 2006 || $driverCode === 2013) {
                return true;
            }
        }
        $msg = strtolower($e->getMessage());
        return str_contains($msg, 'server has gone away')
            || str_contains($msg, 'lost connection')
            || str_contains($msg, 'error: 2006')
            || str_contains($msg, 'error: 2013');
    }

    /**
     * Returnerar true om den globala anslutningen finns och har en pågående transaktion.
     */
    public static function hasActiveTransaction(): bool
    {
        if (!(self::$connection instanceof PDO)) {
            return false;
        }
        try {
            return self::$connection->inTransaction();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Returnerar alltid en levande PDO-anslutning:
     * - Om en injicerad SQLite-PDO skickas in (t.ex. CLI-tester i minnet) behålls den.
     * - I produktion (MySQL eller null) hämtas alltid aktuell levande anslutning via ensureAlive(),
     *   så inga tjänster kan råka hålla kvar en stängd/gammal PDO efter Database::reset()/reconnect().
     */
    public static function resolveLive(?PDO $injectedPdo = null): PDO
    {
        if ($injectedPdo !== null) {
            try {
                $driver = strtolower((string) $injectedPdo->getAttribute(PDO::ATTR_DRIVER_NAME));
                if ($driver === 'sqlite') {
                    return $injectedPdo;
                }
            } catch (\Throwable) {
                // Faller vidare till ensureAlive() om den injicerade handtaget är trasigt
            }
        }
        return self::ensureAlive();
    }

    /**
     * Verifierar att nuvarande PDO-anslutning lever (SELECT 1) och återansluter vid 2006/2013.
     */
    public static function ensureAlive(): PDO
    {
        $pdo = self::connection();
        try {
            if ($pdo->inTransaction()) {
                return $pdo;
            }
            $pdo->query('SELECT 1');
            return $pdo;
        } catch (\Throwable $e) {
            if (self::isConnectionLostException($e)) {
                return self::reconnect();
            }
            throw $e;
        }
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
