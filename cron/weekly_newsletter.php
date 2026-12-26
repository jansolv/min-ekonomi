<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Miss Hosting cPanel Cron: Fredags-veckobrev (Fas 2.1c)
 *
 * CGI-FCGI-SÄKER (AGENTS.md #7):
 * - Blockerar HTTP-anrop utan hård PHP_SAPI !== 'cli'-spärr.
 * - DST-säker Europe/Stockholm-vakt (fredag kl. 08:00–08:59 om inte --force anges).
 * - Exklusiv flock i storage/logs/weekly_newsletter.lock.
 * - Isolerad try/catch per aktiv opt-in-familj (ett fel i Familj A stoppar aldrig Familj B).
 *
 * Rekommenderat cPanel Cron-jobb (DST-säkert, fredagar kl. 06:00 och 07:00 UTC):
 *   0 6,7 * * 5 /usr/local/bin/php -q <appmapp>/cron/weekly_newsletter.php >> <appmapp>/storage/logs/cron_weekly_newsletter.log 2>&1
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
use MinEkonomi\Services\News\WeeklyNewsletterService;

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
$lockPath = $logDir . DIRECTORY_SEPARATOR . 'weekly_newsletter.lock';
$lockFp = @fopen($lockPath, 'c+');
if ($lockFp === false) {
    $writeErr(sprintf("[%s] ERROR Kunde inte öppna låsfil %s\n", date('Y-m-d H:i:s'), $lockPath));
    exit(1);
}
if (!flock($lockFp, LOCK_EX | LOCK_NB)) {
    echo sprintf("[%s] SKIP weekly_newsletter.php körs redan i en annan process.\n", date('Y-m-d H:i:s'));
    fclose($lockFp);
    exit(0);
}

$force = false;
$onlyFamilyId = null;
foreach (array_slice($argv ?? [], 1) as $arg) {
    $argStr = (string) $arg;
    if ($argStr === '--force') {
        $force = true;
    } elseif (preg_match('/^--family-id=(\d+)$/', $argStr, $m)) {
        $onlyFamilyId = (int) $m[1];
    }
}

$exitCode = 0;
try {
    $stockholmTz = new DateTimeZone('Europe/Stockholm');
    $nowStockholm = new DateTimeImmutable('now', $stockholmTz);
    $dayOfWeek = $nowStockholm->format('N');
    $hourLocal = $nowStockholm->format('H');
    $currentYearWeek = $nowStockholm->format('o-\WW');

    if (!$force && ($dayOfWeek !== '5' || $hourLocal !== '08')) {
        echo sprintf(
            "[%s] SKIP DST/schema-vakt (Europe/Stockholm=%s, dag=%s, timme=%s — väntade fredag 08).\n",
            $nowStockholm->format('Y-m-d H:i:s'),
            $nowStockholm->format('Y-m-d H:i:s T'),
            $dayOfWeek,
            $hourLocal
        );
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
        exit(0);
    }

    $db = Database::ensureAlive();
    $sql = "SELECT f.id, f.name
            FROM families f
            INNER JOIN family_newsletter_settings fns ON fns.family_id = f.id
            WHERE f.is_active = 1 AND fns.newsletter_enabled = 1";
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
        echo sprintf("[%s] SKIP Inga opt-in-familjer för fredags-veckobrev.\n", date('Y-m-d H:i:s'));
    }

    $service = new WeeklyNewsletterService();

    foreach ($families as $fam) {
        $fid = (int) $fam['id'];
        $fname = (string) ($fam['name'] ?? "Familj #{$fid}");
        $started = microtime(true);
        try {
            if (!$force && $service->hasRegularNewsletterBeenSentForWeek($fid, $currentYearWeek)) {
                echo sprintf("[%s] SKIP weekly_newsletter family_id=%d (%s) redan skickat för %s.\n", date('Y-m-d H:i:s'), $fid, $fname, $currentYearWeek);
                continue;
            }
            $gen = $service->generateNewsletter($fid, null, false, $currentYearWeek);
            $send = $service->sendNewsletter($fid, (int) $gen['newsletter_id'], null, null);
            $elapsed = round(microtime(true) - $started, 1);
            $statusTag = ((int) $send['failed_count'] === 0) ? 'OK' : 'WARN';
            echo sprintf(
                "[%s] %s weekly_newsletter family_id=%d (%s) | week=%s cards=%d sent=%d failed=%d cost_sek=%s duration=%.1fs\n",
                date('Y-m-d H:i:s'),
                $statusTag,
                $fid,
                $fname,
                (string) $gen['year_week'],
                (int) $gen['cards_count'],
                (int) $send['sent_count'],
                (int) $send['failed_count'],
                (string) $gen['cost_sek'],
                $elapsed
            );
        } catch (Throwable $e) {
            $exitCode = 1;
            $writeErr(sprintf("[%s] ERROR weekly_newsletter family_id=%d (%s): %s\n", date('Y-m-d H:i:s'), $fid, $fname, $e->getMessage()));
        }
    }
} catch (Throwable $e) {
    $exitCode = 1;
    $writeErr(sprintf("[%s] FATAL weekly_newsletter: %s\n", date('Y-m-d H:i:s'), $e->getMessage()));
} finally {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}

exit($exitCode);
