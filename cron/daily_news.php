<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Miss Hosting cPanel Cron: Dagligt nyhetssvep (Fas 2.1c)
 *
 * CGI-FCGI-SÄKER (AGENTS.md #7):
 * - Blockerar HTTP-anrop utan hård PHP_SAPI !== 'cli'-spärr.
 * - Använder __DIR__/dirname(__DIR__) och exklusiv flock i storage/logs/daily_news.lock.
 * - Kör endast aktiva familjer med opt-in news_sweep_enabled = 1 och minst en aktiv/bevakad/indirekt STOCK.
 * - Varje familj körs i isolerad try/catch så ett fel i Familj A aldrig stoppar Familj B.
 *
 * Rekommenderat cPanel Cron-jobb (vardagar kl. 06:30 och 18:30):
 *   30 6,18 * * 1-5 /usr/local/bin/php -q <appmapp>/cron/daily_news.php >> <appmapp>/storage/logs/cron_daily_news.log 2>&1
 */

if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST'])) {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo "403 Forbidden: Cron script cannot be executed over HTTP.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Services\News\DailyNewsSweepService;

$stderr = defined('STDERR') ? STDERR : @fopen('php://stderr', 'wb');
$writeErr = static function (string $line) use ($stderr): void {
    if (is_resource($stderr)) {
        @fwrite($stderr, $line);
    }
};

if (function_exists('set_time_limit')) {
    @set_time_limit(600);
}

$logDir = Config::storagePath('logs');
if (!is_dir($logDir)) {
    @mkdir($logDir, 0750, true);
}
$lockPath = $logDir . DIRECTORY_SEPARATOR . 'daily_news.lock';
$lockFp = @fopen($lockPath, 'c+');
if ($lockFp === false) {
    $writeErr(sprintf("[%s] ERROR Kunde inte öppna låsfil %s\n", date('Y-m-d H:i:s'), $lockPath));
    exit(1);
}
if (!flock($lockFp, LOCK_EX | LOCK_NB)) {
    echo sprintf("[%s] SKIP daily_news.php körs redan i en annan process.\n", date('Y-m-d H:i:s'));
    fclose($lockFp);
    exit(0);
}

$lookbackHours = 48;
$onlyFamilyId = null;
foreach (array_slice($argv ?? [], 1) as $arg) {
    $argStr = (string) $arg;
    if (preg_match('/^--lookback=(\d+)$/', $argStr, $m)) {
        $lookbackHours = max(24, min(168, (int) $m[1]));
    } elseif (preg_match('/^--family-id=(\d+)$/', $argStr, $m)) {
        $onlyFamilyId = (int) $m[1];
    }
}

$exitCode = 0;
try {
    $db = Database::ensureAlive();
    $sql = "SELECT DISTINCT f.id, f.name
            FROM families f
            INNER JOIN family_newsletter_settings fns ON fns.family_id = f.id
            INNER JOIN family_assets fa ON fa.family_id = f.id
            WHERE f.is_active = 1
              AND fns.news_sweep_enabled = 1
              AND fa.asset_type = 'STOCK'
              AND fa.status IN ('ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST')";
    $params = [];
    if ($onlyFamilyId !== null && $onlyFamilyId > 0) {
        $sql .= ' AND f.id = :fid';
        $params[':fid'] = $onlyFamilyId;
    }
    $sql .= ' ORDER BY f.id ASC';

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $families = $stmt->fetchAll() ?: [];

    if ($families === []) {
        echo sprintf("[%s] SKIP Inga opt-in-familjer med aktiva/bevakade aktier att svepa.\n", date('Y-m-d H:i:s'));
    }

    $sweepService = new DailyNewsSweepService();

    foreach ($families as $fam) {
        $fid = (int) $fam['id'];
        $fname = (string) ($fam['name'] ?? "Familj #{$fid}");
        $started = microtime(true);
        try {
            $summary = $sweepService->runSweep($fid, [
                'user_id'                  => null,
                'lookback_hours'           => $lookbackHours,
                'mode'                     => 'ALL',
                'refresh_missing_entities' => true,
            ]);
            $elapsed = round(microtime(true) - $started, 1);
            $errCnt = count($summary['errors'] ?? []);
            echo sprintf(
                "[%s] %s daily_news family_id=%d (%s) | batches=%d entities=%d inserted=%d dup=%d noise=%d links=%d cost_sek=%s errors=%d duration=%.1fs\n",
                date('Y-m-d H:i:s'),
                $errCnt === 0 ? 'OK' : 'WARN',
                $fid,
                $fname,
                (int) $summary['batches_run'],
                (int) $summary['entities_refreshed'],
                (int) $summary['articles_inserted'],
                (int) $summary['articles_skipped_duplicates'],
                (int) $summary['articles_filtered_noise'],
                (int) $summary['links_created'],
                (string) $summary['total_cost_sek'],
                $errCnt,
                $elapsed
            );
        } catch (Throwable $e) {
            $exitCode = 1;
            $writeErr(sprintf("[%s] ERROR daily_news family_id=%d (%s): %s\n", date('Y-m-d H:i:s'), $fid, $fname, $e->getMessage()));
        }
    }
} catch (Throwable $e) {
    $exitCode = 1;
    $writeErr(sprintf("[%s] FATAL daily_news: %s\n", date('Y-m-d H:i:s'), $e->getMessage()));
} finally {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}

exit($exitCode);
