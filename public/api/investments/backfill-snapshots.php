<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Investments\PriceSyncService;
use MinEkonomi\Services\Investments\SnapshotBackfillService;

Response::requireMethod('POST');

$ctx = TenantGuard::requireFamilyAdmin(true);
$familyId = $ctx->requireFamilyId();
$body = Response::readJsonBody();

$range = SnapshotBackfillService::normalizeRange(
    isset($body['range']) ? (string) $body['range'] : '1Y'
);
$syncHistory = array_key_exists('sync_history', $body) ? (bool) $body['sync_history'] : true;
$fromDate = isset($body['from_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) $body['from_date'])) === 1
    ? trim((string) $body['from_date'])
    : null;
$toDate = isset($body['to_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) $body['to_date'])) === 1
    ? trim((string) $body['to_date'])
    : null;

$priceRange = match ($range) {
    '3M'    => '3mo',
    '3Y'    => '3y',
    default => '1y',
};

@set_time_limit(180);

try {
    $marketHistory = null;
    if ($syncHistory) {
        $syncService = new PriceSyncService();
        $marketHistory = $syncService->backfillMarketHistoryForFamily($familyId, $priceRange, true);
    }

    // Säkerställ frisk PDO-anslutning efter ev. lång cURL-hämtning av kurshistorik
    $pdo = Database::ensureAlive();

    $backfillService = new SnapshotBackfillService($pdo);
    $snapshots = $backfillService->backfillForFamily($familyId, $fromDate, $toDate, $range);

    Auth::auditLog(
        $familyId,
        $ctx->userId,
        $ctx->actorRole(),
        'INVESTMENT_SNAPSHOTS_BACKFILLED',
        'investment_performance_snapshots',
        null,
        [
            'range'              => $range,
            'sync_history'       => $syncHistory,
            'days_processed'     => $snapshots['days_processed'],
            'snapshots_inserted' => $snapshots['snapshots_inserted'],
            'snapshots_updated'  => $snapshots['snapshots_updated'],
            'duplicates_removed' => $snapshots['duplicates_removed'],
            'final_twr_index'    => $snapshots['final_twr_index'],
        ]
    );

    Response::ok([
        'range'          => $range,
        'sync_history'   => $syncHistory,
        'market_history' => $marketHistory,
        'snapshots'      => $snapshots,
    ], [], 200);
} catch (Throwable $e) {
    $errorId = Response::logError($e);
    Response::error(
        'Kunde inte återskapa historisk portföljgraf: ' . $e->getMessage(),
        500,
        'SNAPSHOT_BACKFILL_ERROR',
        [],
        $errorId
    );
}
