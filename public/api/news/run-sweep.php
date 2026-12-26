<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\News\DailyNewsSweepService;
use MinEkonomi\Services\News\NewsSweepException;

Response::requireMethod('POST');

if (function_exists('set_time_limit')) {
    @set_time_limit(240);
}

$ctx = TenantGuard::requireFamilyAdmin(true);
$body = Response::readJsonBody();

$assetIdRaw = $body['asset_id'] ?? $body['family_asset_id'] ?? null;
$assetId = is_numeric($assetIdRaw) && (int) $assetIdRaw > 0 ? (int) $assetIdRaw : null;
$lookbackHours = isset($body['lookback_hours']) && is_numeric($body['lookback_hours']) ? (int) $body['lookback_hours'] : 48;
$mode = isset($body['mode']) ? strtoupper(trim((string) $body['mode'])) : 'ALL';
$refreshEntities = array_key_exists('refresh_missing_entities', $body)
    ? filter_var($body['refresh_missing_entities'], FILTER_VALIDATE_BOOLEAN)
    : true;

$service = new DailyNewsSweepService();

try {
    $result = $service->runSweep($ctx->requireFamilyId(), [
        'asset_id'                 => $assetId,
        'mode'                     => $mode,
        'lookback_hours'           => $lookbackHours,
        'refresh_missing_entities' => $refreshEntities,
        'user_id'                  => $ctx->userId,
    ]);
    Response::ok($result);
} catch (NewsSweepException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Nyhetssvepet misslyckades: ' . $e->getMessage(), 502, 'NEWS_SWEEP_ERROR');
}
