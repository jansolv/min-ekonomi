#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Nattlig städning av kvarlämnade temporära uppladdningar i /storage/tmp_uploads/.
 * Skyddsnät utöver den omedelbara unlink()-raderingen efter godkänd/avbruten import (FR-4.5 / NFR-1).
 *
 * Kompatibel med både cli och cgi-fcgi under Miss Hosting cPanel Cron.
 * Exempel på cPanel Cron (varje natt kl 02:30):
 *   30 2 * * * /usr/local/bin/php -q /home/cpaneluser/min-ekonomi/cron/cleanup_tmp_uploads.php >> /home/cpaneluser/min-ekonomi/storage/logs/cron_cleanup_tmp.log 2>&1
 */

if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST'])) {
    http_response_code(403);
    exit("Forbidden: Cron/CLI only.\n");
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;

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

$defaultTmpDir = dirname(__DIR__) . '/storage/tmp_uploads';
$tmpDir = Config::isLoaded()
    ? rtrim((string) Config::get('storage.tmp_uploads_path', $defaultTmpDir), '/\\')
    : $defaultTmpDir;

$maxAgeHours = Config::isLoaded()
    ? max(1, (int) Config::get('storage.tmp_upload_max_age_hrs', 24))
    : 24;

if (!is_dir($tmpDir)) {
    $writeOut(sprintf('Katalog saknas (%s), inget att städa.', basename($tmpDir)));
    exit(0);
}

$cutoffTs = time() - ($maxAgeHours * 3600);
$deleted = 0;
$kept = 0;

$entries = scandir($tmpDir);
if (!is_array($entries)) {
    $writeErr('Kunde inte läsa temporärkatalogen: ' . $tmpDir);
    exit(1);
}

foreach ($entries as $entry) {
    if ($entry === '.' || $entry === '..' || $entry === '.gitkeep' || $entry === '.htaccess') {
        continue;
    }

    $fullPath = $tmpDir . DIRECTORY_SEPARATOR . $entry;
    if (!is_file($fullPath)) {
        continue;
    }

    $mtime = @filemtime($fullPath);
    if ($mtime !== false && $mtime < $cutoffTs) {
        if (@unlink($fullPath)) {
            $deleted++;
        }
    } else {
        $kept++;
    }
}

$writeOut(sprintf(
    'Städning av tmp_uploads klar (> %dh): %d raderade, %d behållna.',
    $maxAgeHours,
    $deleted,
    $kept
));

// Utökning Fas 1.4.5 / v2.20.0: markera/rensa utgångna krypterade import_staging_sessions och nollställ source_document_enc
try {
    $pdo = \MinEkonomi\Core\Database::connection();
    $clearedSourceDocs = 0;
    try {
        $expStmt = $pdo->prepare(
            "UPDATE import_staging_sessions
             SET status = 'EXPIRED', payload_enc = '', source_document_enc = NULL
             WHERE status = 'AWAITING_CONFIRMATION' AND expires_at < CURRENT_TIMESTAMP"
        );
        $expStmt->execute();
        $expiredCount = $expStmt->rowCount();

        $clearStmt = $pdo->prepare(
            "UPDATE import_staging_sessions
             SET source_document_enc = NULL
             WHERE status IN ('EXPIRED', 'CANCELLED', 'COMMITTED')
               AND source_document_enc IS NOT NULL"
        );
        $clearStmt->execute();
        $clearedSourceDocs = $clearStmt->rowCount();
    } catch (\Throwable) {
        // Bakåtkompatibel fallback om kolumnen source_document_enc ännu inte migrerats
        $expStmt = $pdo->prepare(
            "UPDATE import_staging_sessions
             SET status = 'EXPIRED', payload_enc = ''
             WHERE status = 'AWAITING_CONFIRMATION' AND expires_at < CURRENT_TIMESTAMP"
        );
        $expStmt->execute();
        $expiredCount = $expStmt->rowCount();
    }

    $delStmt = $pdo->prepare(
        "DELETE FROM import_staging_sessions
         WHERE status IN ('EXPIRED', 'CANCELLED', 'COMMITTED')
           AND expires_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 7 DAY)"
    );
    $delStmt->execute();
    $purgedCount = $delStmt->rowCount();

    $writeOut(sprintf(
        'Städning av import_staging_sessions klar: %d utgångna markerade, %d krypterade källdokument rensade, %d äldre raderade.',
        $expiredCount,
        $clearedSourceDocs,
        $purgedCount
    ));
} catch (\Throwable $e) {
    $writeOut('Städning av import_staging_sessions hoppades över: ' . $e->getMessage());
}
