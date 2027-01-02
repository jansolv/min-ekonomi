<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Pension\PensionPayoutProjectionService;

Response::requireMethod('GET');

$ctx = TenantGuard::requireFamilyContext(false);
TenantGuard::releaseSessionLock();

$fromYear = isset($_GET['from_year']) && ctype_digit((string) $_GET['from_year']) ? (int) $_GET['from_year'] : null;
$toYear = isset($_GET['to_year']) && ctype_digit((string) $_GET['to_year']) ? (int) $_GET['to_year'] : null;
$ownerUserId = isset($_GET['owner_user_id']) && ctype_digit((string) $_GET['owner_user_id']) && (int) $_GET['owner_user_id'] > 0
    ? (int) $_GET['owner_user_id']
    : null;
$displayModeOverride = null;
if (isset($_GET['display_mode']) && is_string($_GET['display_mode'])) {
    $rawDm = strtoupper(trim($_GET['display_mode']));
    if ($rawDm === 'REAL' || $rawDm === 'NOMINAL') {
        $displayModeOverride = $rawDm;
    }
}

$service = new PensionPayoutProjectionService();

try {
    $data = $service->getProjection(
        $ctx->requireFamilyId(),
        $ctx->userId,
        $fromYear,
        $toYear,
        $ownerUserId,
        null,
        $displayModeOverride
    );
    Response::ok($data);
} catch (RuntimeException $e) {
    $status = $e->getCode() === 403 ? 403 : 404;
    Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'PROJECTION_ERROR');
} catch (\Throwable $e) {
    Response::handleException($e);
}
