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
        $service = new AssetRegistryService();
        Response::ok($service->getMarketStatus($ctx));
    }

    if ($method === 'POST') {
        $ctx = TenantGuard::requireFamilyAdmin(true);
        $familyId = $ctx->requireFamilyId();
        $body = Response::readJsonBody();
        $action = strtolower(trim((string) ($body['action'] ?? 'sync')));
        $syncService = new PriceSyncService();

        if ($action === 'backfill_90d') {
            $targetAssetId = isset($body['family_asset_id']) && (int) $body['family_asset_id'] > 0
                ? (int) $body['family_asset_id']
                : null;
            $pdo = Database::connection();
            $hasStatus = CorporateActionEngine::hasColumn($pdo, 'family_assets', 'status');
            $hasSym = CorporateActionEngine::hasColumn($pdo, 'family_assets', 'price_symbol');
            $where = $targetAssetId !== null
                ? 'fa.family_id = :fid AND fa.id = :aid'
                : ($hasStatus
                    ? "fa.family_id = :fid AND fa.status IN ('ACTIVE','WATCHLIST','INDIRECT_HOLDING') AND fa.parent_asset_id IS NULL"
                    : 'fa.family_id = :fid AND fa.is_active = 1 AND fa.parent_asset_id IS NULL');
            $symCol = $hasSym ? 'fa.price_symbol' : 'NULL AS price_symbol';
            $stmt = $pdo->prepare(
                "SELECT fa.id, fa.global_asset_id, fa.name, fa.currency, {$symCol}, ga.yahoo_symbol
                 FROM family_assets fa
                 LEFT JOIN global_assets ga ON ga.id = fa.global_asset_id
                 WHERE {$where}"
            );
            $params = [':fid' => $familyId];
            if ($targetAssetId !== null) {
                $params[':aid'] = $targetAssetId;
            }
            $stmt->execute($params);
            $rows = $stmt->fetchAll();

            $totalInserted = 0;
            $processed = [];
            foreach ($rows as $row) {
                $gid = $row['global_asset_id'] !== null ? (int) $row['global_asset_id'] : 0;
                if ($gid <= 0) {
                    continue;
                }
                $sym = trim((string) ($row['price_symbol'] ?: ($row['yahoo_symbol'] ?? '')));
                $cnt = $syncService->backfillHistoryForAsset($gid, $sym !== '' ? $sym : null, (string) $row['currency']);
                $totalInserted += $cnt;
                $processed[] = [
                    'family_asset_id' => (int) $row['id'],
                    'name'            => (string) $row['name'],
                    'inserted_days'   => $cnt,
                ];
            }

            (new CorporateActionEngine())->recalculateForFamily($familyId, true);
            Auth::auditLog(
                $familyId,
                $ctx->userId,
                $ctx->actorRole(),
                'MARKET_BACKFILL_90D',
                'global_asset',
                null,
                ['assets_count' => count($processed), 'inserted_days' => $totalInserted]
            );

            Response::ok([
                'action'        => 'backfill_90d',
                'assets_count'  => count($processed),
                'inserted_days' => $totalInserted,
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
