<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PriceSyncService;

Response::requireMethod('POST');

$ctx = TenantGuard::requireAuth(true);
if (!$ctx->isFamilyAdmin() && !$ctx->isSystemAdmin) {
    Response::error('Åtkomst nekad. Kräver Familjeadministratör eller Systemadministratör.', 403, 'FORBIDDEN_ADMIN_ONLY');
}

$body = Response::readJsonBody();
$force = array_key_exists('force', $body) ? (bool) $body['force'] : true;
$historyRange = PriceSyncService::normalizeHistoryRange(isset($body['history_range']) ? (string) $body['history_range'] : '1y');

try {
    $syncService = new PriceSyncService();
    $syncRes = $syncService->syncAll($force, null, $historyRange);

    if ($ctx->activeFamilyId !== null && $ctx->activeFamilyId > 0) {
        (new CorporateActionEngine())->recalculateForFamily($ctx->activeFamilyId, true);
        Auth::auditLog(
            $ctx->activeFamilyId,
            $ctx->userId,
            $ctx->actorRole(),
            'MARKET_PRICES_SYNCED',
            'global_asset',
            null,
            [
                'assets_synced'   => $syncRes['assets_synced'],
                'assets_fallback' => $syncRes['assets_fallback'],
                'assets_failed'   => $syncRes['assets_failed'],
                'assets_unmapped' => (int) ($syncRes['assets_unmapped'] ?? 0),
                'fx_updated'      => $syncRes['fx_updated'],
            ]
        );
    }

    Response::ok($syncRes);
} catch (Throwable $e) {
    Response::error('Kurssynk misslyckades: ' . $e->getMessage(), 500, 'PRICE_SYNC_ERROR');
}
