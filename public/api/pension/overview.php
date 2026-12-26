<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Pension\PensionOverviewService;

Response::requireMethod('GET');

// Tillgänglig för både FAMILY_ADMIN och FAMILY_MEMBER (alltid filtrerad på sessionens user_id + fullmakter)
$ctx = TenantGuard::requireFamilyContext(false);

$ownerUserId = isset($_GET['owner_user_id']) && ctype_digit((string) $_GET['owner_user_id']) && (int) $_GET['owner_user_id'] > 0
    ? (int) $_GET['owner_user_id']
    : null;
$accountId = isset($_GET['account_id']) && ctype_digit((string) $_GET['account_id']) && (int) $_GET['account_id'] > 0
    ? (int) $_GET['account_id']
    : null;

$service = new PensionOverviewService();

try {
    $data = $service->getOverview($ctx->requireFamilyId(), $ctx->userId, $ownerUserId, $accountId);
    Response::ok($data);
} catch (RuntimeException $e) {
    $status = $e->getCode() === 403 ? 403 : 404;
    Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'PENSION_ERROR');
} catch (\Throwable $e) {
    Response::handleException($e);
}
