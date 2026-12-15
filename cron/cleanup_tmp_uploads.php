#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Nattlig städning av kvarlämnade temporära uppladdningar i /storage/tmp_uploads/.
 * Skyddsnät utöver den omedelbara unlink()-raderingen efter godkänd/avbruten import (FR-4.5 / NFR-1).
 *
 * Exempel på cPanel Cron (varje natt kl 02:30):
 *   30 2 * * * /usr/local/bin/php /home/cpaneluser/min-ekonomi/cron/cleanup_tmp_uploads.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;

$tmpDir = Config::isLoaded()
    ? rtrim((string) Config::get('storage.tmp_uploads_path', MIN_EKONOMI_ROOT . '/storage/tmp_uploads'), '/\\')
    : MIN_EKONOMI_ROOT . '/storage/tmp_uploads';

$maxAgeHours = Config::isLoaded()
    ? max(1, (int) Config::get('storage.tmp_upload_max_age_hrs', 24))
    : 24;

if (!is_dir($tmpDir)) {
    echo sprintf("[%s] Katalog saknas (%s), inget att städa.\n", date('Y-m-d H:i:s'), basename($tmpDir));
    exit(0);
}

$cutoffTs = time() - ($maxAgeHours * 3600);
$deleted = 0;
$kept = 0;

$entries = scandir($tmpDir);
if (!is_array($entries)) {
    fwrite(STDERR, "FEL: Kunde inte läsa temporärkatalogen.\n");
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

echo sprintf(
    "[%s] Städning av tmp_uploads klar (> %dh): %d raderade, %d behållna.\n",
    date('Y-m-d H:i:s'),
    $maxAgeHours,
    $deleted,
    $kept
);
