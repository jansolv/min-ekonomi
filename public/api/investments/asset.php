<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Investments\PortfolioOverviewService;

Response::requireMethod('GET');

$ctx = TenantGuard::requireFamilyContext(false);
TenantGuard::releaseSessionLock();
$familyId = $ctx->requireFamilyId();

$assetId = isset($_GET['id']) && ctype_digit((string) $_GET['id']) ? (int) $_GET['id'] : 0;
if ($assetId <= 0) {
    Response::error('Ogiltigt värdepappers-ID.', 400, 'INVALID_ASSET_ID');
}

$service = new PortfolioOverviewService();

try {
    $detail = $service->getAssetDetail($familyId, $assetId, $ctx->userId, $ctx->actorRole());
    Response::ok($detail);
} catch (RuntimeException $e) {
    $status = $e->getCode() === 403 ? 403 : 404;
    Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'ASSET_NOT_FOUND');
}
