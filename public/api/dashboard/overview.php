<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Dashboard\DashboardAnalyticsService;

Response::requireMethod('GET');
$ctx = TenantGuard::requireFamilyContext(false);
TenantGuard::releaseSessionLock();

try {
    $service = new DashboardAnalyticsService();
    $overview = $service->getOverview($ctx->requireFamilyId(), $_GET, $ctx->userId);
    Response::ok($overview);
} catch (\Throwable $e) {
    Response::handleException($e);
}
