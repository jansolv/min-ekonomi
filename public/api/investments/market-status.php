<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Investments\AssetRegistryService;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PriceSyncService;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    if ($method === 'GET') {
        $ctx = TenantGuard::requireFamilyContext(false);
        TenantGuard::releaseSessionLock();
        $service = new AssetRegistryService();
        Response::ok($service->getMarketStatus($ctx));
    }

    if ($method === 'POST') {
        $ctx = TenantGuard::requireFamilyAdmin(true);
        $familyId = $ctx->requireFamilyId();
        $body = Response::readJsonBody();
        $action = strtolower(trim((string) ($body['action'] ?? 'sync')));
        $syncService = new PriceSyncService();

        if ($action === 'backfill_90d' || $action === 'backfill_1y') {
            $range = PriceSyncService::normalizeHistoryRange(isset($body['range']) ? (string) $body['range'] : '1y');
            $targetAssetId = isset($body['family_asset_id']) && (int) $body['family_asset_id'] > 0
                ? (int) $body['family_asset_id']
                : null;

            if ($targetAssetId === null) {
                $hist = $syncService->backfillMarketHistoryForFamily($familyId, $range, true);
                $totalInserted = (int) ($hist['asset_days_inserted'] ?? 0) + (int) ($hist['omxspi_days_inserted'] ?? 0);
                $processed = is_array($hist['details'] ?? null) ? $hist['details'] : [];
                $assetsCount = (int) ($hist['assets_processed'] ?? count($processed));
            } else {
                $pdo = Database::connection();
                $hasSym = CorporateActionEngine::hasColumn($pdo, 'family_assets', 'price_symbol');
                $symCol = $hasSym ? 'fa.price_symbol' : 'NULL AS price_symbol';
                $stmt = $pdo->prepare(
                    "SELECT fa.id, fa.global_asset_id, fa.name, fa.currency, {$symCol}, ga.yahoo_symbol
                     FROM family_assets fa
                     LEFT JOIN global_assets ga ON ga.id = fa.global_asset_id
                     WHERE fa.family_id = :fid AND fa.id = :aid"
                );
                $stmt->execute([':fid' => $familyId, ':aid' => $targetAssetId]);
                $rows = $stmt->fetchAll();

                $totalInserted = 0;
                $processed = [];
                foreach ($rows as $row) {
                    $gid = $row['global_asset_id'] !== null ? (int) $row['global_asset_id'] : 0;
                    if ($gid <= 0) {
                        continue;
                    }
                    $sym = trim((string) ($row['price_symbol'] ?: ($row['yahoo_symbol'] ?? '')));
                    $cnt = $syncService->backfillHistoryForAsset($gid, $sym !== '' ? $sym : null, (string) $row['currency'], $range, true);
                    $totalInserted += $cnt;
                    $processed[] = [
                        'family_asset_id' => (int) $row['id'],
                        'name'            => (string) $row['name'],
                        'inserted_days'   => $cnt,
                    ];
                }
                $assetsCount = count($processed);
                $hist = null;
            }

            (new CorporateActionEngine())->recalculateForFamily($familyId, true);
            Auth::auditLog(
                $familyId,
                $ctx->userId,
                $ctx->actorRole(),
                $range === '3mo' ? 'MARKET_BACKFILL_90D' : 'MARKET_BACKFILL_1Y',
                'global_asset',
                null,
                ['range' => $range, 'assets_count' => $assetsCount, 'inserted_days' => $totalInserted]
            );

            Response::ok([
                'action'        => $action,
                'range'         => $range,
                'assets_count'  => $assetsCount,
                'inserted_days' => $totalInserted,
                'market_history'=> $hist,
                'details'       => $processed,
            ]);
        }

        $res = $syncService->syncAll(true);
        (new CorporateActionEngine())->recalculateForFamily($familyId, true);
        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'MARKET_PRICES_SYNCED',
            'global_asset',
            null,
            [
                'assets_synced'   => $res['assets_synced'],
                'assets_fallback' => $res['assets_fallback'],
                'fx_updated'      => $res['fx_updated'],
            ]
        );
        Response::ok($res);
    }

    Response::error('HTTP-metoden stöds inte.', 405, 'METHOD_NOT_ALLOWED');
} catch (Throwable $e) {
    Response::error('Marknadsdatafel: ' . $e->getMessage(), 500, 'MARKET_STATUS_ERROR');
}
