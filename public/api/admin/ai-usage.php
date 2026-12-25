<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\AI\AiUsageService;

Response::requireMethod('GET');

$requestedScope = strtolower(trim((string) ($_GET['scope'] ?? '')));
if ($requestedScope === 'system') {
    $ctx = TenantGuard::requireSystemAdmin(false);
} else {
    $ctx = TenantGuard::requireFamilyContext(false);
}

try {
    $service = new AiUsageService();
    Response::ok($service->getUsageReport($ctx, $_GET));
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 403, 'FORBIDDEN');
} catch (\Throwable $e) {
    Response::handleException($e);
}
