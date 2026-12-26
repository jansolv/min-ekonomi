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

$rawAssetId = $body['family_asset_id'] ?? $body['asset_id'] ?? null;
$assetId = is_numeric($rawAssetId) && (int) $rawAssetId > 0 ? (int) $rawAssetId : null;

$lookbackHours = isset($body['lookback_hours']) && is_numeric($body['lookback_hours'])
    ? (int) $body['lookback_hours']
    : DailyNewsSweepService::DEFAULT_LOOKBACK_HOURS;

$mode = isset($body['mode']) ? strtoupper(trim((string) $body['mode'])) : 'ALL';
$refreshEntities = array_key_exists('refresh_missing_entities', $body)
    ? filter_var($body['refresh_missing_entities'], FILTER_VALIDATE_BOOLEAN)
    : true;

$options = [
    'family_asset_id'          => $assetId,
    'asset_id'                 => $assetId,
    'lookback_hours'           => $lookbackHours,
    'refresh_missing_entities' => $refreshEntities,
    'user_id'                  => $ctx->userId,
];

if ($assetId !== null) {
    // Okalen-paritet: specifikt bolag kör alltid exakt 1 ASSETS-anrop utan MACRO
    $options['mode'] = 'ASSETS';
    $options['include_macro'] = false;
} else {
    $options['mode'] = $mode;
    if (array_key_exists('include_macro', $body)) {
        $options['include_macro'] = filter_var($body['include_macro'], FILTER_VALIDATE_BOOLEAN);
    }
}

$service = new DailyNewsSweepService();

try {
    $result = $service->runSweep($ctx->requireFamilyId(), $options);
    Response::ok($result, [], 200);
} catch (NewsSweepException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Nyhetssvepet misslyckades: ' . $e->getMessage(), 502, 'NEWS_SWEEP_ERROR');
}
