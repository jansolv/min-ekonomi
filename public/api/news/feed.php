<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\News\DailyNewsSweepService;
use MinEkonomi\Services\News\NewsSweepException;

Response::requireMethod('GET');

$ctx = TenantGuard::requireFamilyContext(false);
$familyId = $ctx->requireFamilyId();

$service = new DailyNewsSweepService();

try {
    $result = $service->getFeed($familyId, [
        'asset_id'  => $_GET['asset_id'] ?? null,
        'scope'     => $_GET['scope'] ?? 'ALL',
        'sector_id' => $_GET['sector_id'] ?? null,
        'sentiment' => $_GET['sentiment'] ?? 'ALL',
        'days'      => $_GET['days'] ?? 30,
        'q'         => $_GET['q'] ?? '',
        'limit'     => $_GET['limit'] ?? 60,
    ]);
    Response::ok($result);
} catch (NewsSweepException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Kunde inte hämta nyhetsflödet: ' . $e->getMessage(), 500, 'NEWS_FEED_ERROR');
}
