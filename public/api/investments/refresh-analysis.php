<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\News\NewsSweepException;
use MinEkonomi\Services\News\WeeklyNewsletterService;

Response::requireMethod('POST');

if (function_exists('set_time_limit')) {
    @set_time_limit(180);
}

// Tillgänglig för både FAMILY_ADMIN och FAMILY_MEMBER (spåras på medlemmens user_id)
$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$assetIdRaw = $body['family_asset_id'] ?? $body['asset_id'] ?? 0;
$assetId = is_numeric($assetIdRaw) ? (int) $assetIdRaw : 0;
if ($assetId <= 0) {
    Response::error('Ange ett giltigt family_asset_id.', 422, 'INVALID_ASSET_ID');
}

$service = new WeeklyNewsletterService();

try {
    $result = $service->refreshSingleAssetAnalysis($ctx, $assetId);
    Response::ok($result);
} catch (NewsSweepException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Kunde inte uppdatera bolagsanalysen: ' . $e->getMessage(), 502, 'REFRESH_ANALYSIS_ERROR');
}
