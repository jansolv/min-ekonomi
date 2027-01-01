#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Daglig global kurs- och valutakurssynk (global_assets, daily_prices, fx_rates).
 * Kompatibel med både cli och cgi-fcgi under Miss Hosting cPanel Cron.
 *
 * Exempel på cPanel Cron (vardagar kl 18:15):
 *   15 18 * * 1-5 /usr/local/bin/php -q /home/cpaneluser/min-ekonomi/cron/sync_prices.php >> /home/cpaneluser/min-ekonomi/storage/logs/cron_sync_prices.log 2>&1
 */

if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST'])) {
    http_response_code(403);
    exit("Forbidden: Cron/CLI only.\n");
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Services\Investments\PriceSyncService;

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

try {
    $service = new PriceSyncService();
    $res = $service->syncAll(false);
    $writeOut(sprintf(
        'Kurssynk klar (%s): FX +%d (fallback %d, fel %d) | Tillgångar +%d (fallback %d, saknade %d, utan symbol/ISIN %d).',
        $res['date'],
        $res['fx_updated'],
        $res['fx_fallback'],
        $res['fx_failed'],
        $res['assets_synced'],
        $res['assets_fallback'],
        $res['assets_failed'],
        (int) ($res['assets_unmapped'] ?? 0)
    ));
    exit(0);
} catch (\Throwable $e) {
    $writeErr('Kurssynk misslyckades: ' . $e->getMessage());
    exit(1);
}
