#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Veckovis ren PHP/PDO databasbackup (.sql.gz) utan externa beroenden.
 * Sparar komprimerad dump i /storage/backups/ (exkluderar config/.env.php enligt NFR-6)
 * och gallrar automatiskt backuper äldre än storage.backup_retention_weeks (standard 12 veckor).
 *
 * Kompatibel med både cli och cgi-fcgi under Miss Hosting cPanel Cron.
 * Exempel på cPanel Cron (varje söndag kl 03:15):
 *   15 3 * * 0 /usr/local/bin/php -q /home/cpaneluser/min-ekonomi/cron/backup_db.php >> /home/cpaneluser/min-ekonomi/storage/logs/cron_backup_db.log 2>&1
 */

if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST'])) {
    http_response_code(403);
    exit("Forbidden: Cron/CLI only.\n");
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;

$writeOut = static function (string $message): void {
    $line = sprintf("[%s] %s\n", date('Y-m-d H:i:s'), $message);
    if (defined('STDOUT')) {
        fwrite(STDOUT, $line);
    } else {
        echo $line;
    }
};

$writeErr = static function (string $message): void {
    $line = sprintf("[%s] FEL: %s\n", date('Y-m-d H:i:s'), $message);
    if (defined('STDERR')) {
        fwrite(STDERR, $line);
    } else {
        file_put_contents('php://stderr', $line);
    }
};

if (!Config::isLoaded()) {
    $writeErr('config/.env.php saknas.');
    exit(1);
}

if (!function_exists('gzopen')) {
    $writeErr('PHP-tillägget zlib krävs för komprimerad databasbackup.');
    exit(1);
}

$defaultBackupsDir = dirname(__DIR__) . '/storage/backups';
$backupsDir = rtrim((string) Config::get('storage.backups_path', $defaultBackupsDir), '/\\');
$retentionWeeks = max(1, (int) Config::get('storage.backup_retention_weeks', 12));

if (!is_dir($backupsDir) && !@mkdir($backupsDir, 0750, true)) {
    $writeErr('Kunde inte skapa backupkatalog: ' . $backupsDir);
    exit(1);
}

$timestamp = date('Ymd_His');
$filename = sprintf('min_ekonomi_%s.sql.gz', $timestamp);
$targetPath = $backupsDir . DIRECTORY_SEPARATOR . $filename;
$tmpPath = $targetPath . '.tmp';
$gz = false;

try {
    $pdo = Database::connection();

    $gz = gzopen($tmpPath, 'wb9');
    if ($gz === false) {
        throw new RuntimeException('Kunde inte öppna backupfil för skrivning.');
    }

    $write = static function (string $chunk) use ($gz): void {
        if (gzwrite($gz, $chunk) === false) {
            throw new RuntimeException('Kunde inte skriva till gzip-ström.');
        }
    };

    $write("-- Min Ekonomi Databasbackup (ren PHP/PDO)\n");
    $write('-- Skapad: ' . date('c') . "\n");
    $write("-- OBS: Krypteringsnycklar i config/.env.php inkluderas INTE (NFR-6).\n\n");
    $write("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;\n");
    $write("SET FOREIGN_KEY_CHECKS = 0;\n");
    $write("SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");

    $tablesStmt = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
    $tables = $tablesStmt->fetchAll(PDO::FETCH_NUM);
    $tableCount = 0;
    $totalRows = 0;

    foreach ($tables as $tRow) {
        $tableName = (string) $tRow[0];
        $escapedTable = '`' . str_replace('`', '``', $tableName) . '`';

        $createStmt = $pdo->query('SHOW CREATE TABLE ' . $escapedTable);
        $createRow = $createStmt->fetch(PDO::FETCH_NUM);
        if (!is_array($createRow) || !isset($createRow[1])) {
            continue;
        }

        $tableCount++;
        $write("-- -------------------------------------------------------------\n");
        $write("-- Tabell: {$tableName}\n");
        $write("-- -------------------------------------------------------------\n");
        $write("DROP TABLE IF EXISTS {$escapedTable};\n");
        $write((string) $createRow[1] . ";\n\n");

        // Hämta rader i block om 500 för låg minnesförbrukning på delat webbhotell
        $offset = 0;
        $batchSize = 500;
        $columnsHeader = null;

        while (true) {
            $dataStmt = $pdo->query(sprintf(
                'SELECT * FROM %s LIMIT %d OFFSET %d',
                $escapedTable,
                $batchSize,
                $offset
            ));
            $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }

            if ($columnsHeader === null) {
                $cols = array_map(
                    static fn (string $c): string => '`' . str_replace('`', '``', $c) . '`',
                    array_keys($rows[0])
                );
                $columnsHeader = implode(', ', $cols);
            }

            $valueTuples = [];
            foreach ($rows as $row) {
                $vals = [];
                foreach ($row as $val) {
                    if ($val === null) {
                        $vals[] = 'NULL';
                    } elseif (is_int($val) || is_float($val)) {
                        $vals[] = (string) $val;
                    } else {
                        $vals[] = $pdo->quote((string) $val);
                    }
                }
                $valueTuples[] = '(' . implode(', ', $vals) . ')';
                $totalRows++;
            }

            $write(sprintf(
                "INSERT INTO %s (%s) VALUES\n%s;\n",
                $escapedTable,
                $columnsHeader,
                implode(",\n", $valueTuples)
            ));

            if (count($rows) < $batchSize) {
                break;
            }
            $offset += $batchSize;
        }

        $write("\n");
    }

    $write("SET FOREIGN_KEY_CHECKS = 1;\n");
    gzclose($gz);
    $gz = false;

    if (!@rename($tmpPath, $targetPath)) {
        throw new RuntimeException('Kunde inte slutföra namnbyte av backupfil.');
    }
    @chmod($targetPath, 0600);

    // Gallra backuper äldre än retentionWeeks (behåll alltid den nyskapade)
    $cutoffTs = time() - ($retentionWeeks * 7 * 86400);
    $deleted = 0;
    $files = glob($backupsDir . DIRECTORY_SEPARATOR . 'min_ekonomi_*.sql.gz') ?: [];

    foreach ($files as $file) {
        if (realpath($file) === realpath($targetPath)) {
            continue;
        }
        $mtime = @filemtime($file);
        if ($mtime !== false && $mtime < $cutoffTs) {
            if (@unlink($file)) {
                $deleted++;
            }
        }
    }

    $sizeKb = round(((int) @filesize($targetPath)) / 1024, 1);
    $writeOut(sprintf(
        'Backup klar: %s (%d tabeller, %d rader, %.1f KB). Gallrade gamla backuper: %d.',
        $filename,
        $tableCount,
        $totalRows,
        $sizeKb,
        $deleted
    ));
} catch (Throwable $e) {
    if (is_resource($gz)) {
        gzclose($gz);
    }
    @unlink($tmpPath);
    $writeErr('Databasbackup misslyckades: ' . $e->getMessage());
    exit(1);
}
