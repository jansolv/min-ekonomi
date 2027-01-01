<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Pension\PensionOverviewService;

Response::requireMethod('GET');

// Tillgänglig för både FAMILY_ADMIN och FAMILY_MEMBER (alltid filtrerad på sessionens user_id + fullmakter)
$ctx = TenantGuard::requireFamilyContext(false);
TenantGuard::releaseSessionLock();

$ownerUserId = isset($_GET['owner_user_id']) && ctype_digit((string) $_GET['owner_user_id']) && (int) $_GET['owner_user_id'] > 0
    ? (int) $_GET['owner_user_id']
    : null;
$accountId = isset($_GET['account_id']) && ctype_digit((string) $_GET['account_id']) && (int) $_GET['account_id'] > 0
    ? (int) $_GET['account_id']
    : null;
$period = isset($_GET['period']) ? PensionOverviewService::normalizePeriod((string) $_GET['period']) : 'ALL';
$fromDate = isset($_GET['from_date']) && trim((string) $_GET['from_date']) !== ''
    ? trim((string) $_GET['from_date'])
    : null;
$toDate = isset($_GET['to_date']) && trim((string) $_GET['to_date']) !== ''
    ? trim((string) $_GET['to_date'])
    : null;

$service = new PensionOverviewService();

try {
    $data = $service->getOverview(
        $ctx->requireFamilyId(),
        $ctx->userId,
        $ownerUserId,
        $accountId,
        $period,
        $fromDate,
        $toDate
    );
    Response::ok($data);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $status = $e->getCode() === 403 ? 403 : 404;
    Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'PENSION_ERROR');
} catch (\Throwable $e) {
    Response::handleException($e);
}
