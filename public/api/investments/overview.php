<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Investments\PortfolioOverviewService;

Response::requireMethod('GET');

$ctx = TenantGuard::requireFamilyContext(false);
$familyId = $ctx->requireFamilyId();

$accountId = isset($_GET['account_id']) && ctype_digit((string) $_GET['account_id']) && (int) $_GET['account_id'] > 0
    ? (int) $_GET['account_id']
    : null;
$includeExited = ($_GET['include_exited'] ?? '0') === '1';
$statusFilter = isset($_GET['status']) && trim((string) $_GET['status']) !== ''
    ? strtoupper(trim((string) $_GET['status']))
    : null;

$rawPensionMode = isset($_GET['pension_mode']) && trim((string) $_GET['pension_mode']) !== ''
    ? (string) $_GET['pension_mode']
    : ((($_GET['include_pension'] ?? '0') === '1') ? 'include' : 'exclude');
$pensionMode = AccountVisibilityService::normalizePensionMode($rawPensionMode);

$service = new PortfolioOverviewService();
try {
    $overview = $service->getOverview($familyId, $accountId, $includeExited, $statusFilter, $ctx->userId, $pensionMode);
    Response::ok($overview);
} catch (RuntimeException $e) {
    $status = $e->getCode() === 403 ? 403 : 404;
    Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'INVESTMENTS_ERROR');
}
