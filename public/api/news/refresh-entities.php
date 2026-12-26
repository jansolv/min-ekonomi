<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\News\EntityDiscoveryService;
use MinEkonomi\Services\News\NewsSweepException;

Response::requireMethod('POST');

if (function_exists('set_time_limit')) {
    @set_time_limit(200);
}

$ctx = TenantGuard::requireFamilyAdmin(true);
$body = Response::readJsonBody();

$assetIdRaw = $body['asset_id'] ?? $body['family_asset_id'] ?? null;
$assetId = is_numeric($assetIdRaw) && (int) $assetIdRaw > 0 ? (int) $assetIdRaw : null;
$force = filter_var($body['force'] ?? false, FILTER_VALIDATE_BOOLEAN);

$service = new EntityDiscoveryService();

try {
    $result = $service->refreshStaleProfiles($ctx->requireFamilyId(), $assetId, $force, $ctx->userId);
    Response::ok($result);
} catch (NewsSweepException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Entitetsupptäckten misslyckades: ' . $e->getMessage(), 502, 'ENTITY_DISCOVERY_ERROR');
}
