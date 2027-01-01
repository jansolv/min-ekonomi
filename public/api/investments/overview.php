<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Investments\PortfolioOverviewService;

Response::requireMethod('GET');

$ctx = TenantGuard::requireFamilyContext(false);
TenantGuard::releaseSessionLock();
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

$period = isset($_GET['period']) && trim((string) $_GET['period']) !== ''
    ? strtoupper(trim((string) $_GET['period']))
    : 'ALL';
$fromDate = isset($_GET['from_date']) && trim((string) $_GET['from_date']) !== ''
    ? trim((string) $_GET['from_date'])
    : null;
$toDate = isset($_GET['to_date']) && trim((string) $_GET['to_date']) !== ''
    ? trim((string) $_GET['to_date'])
    : null;
$compareDate = isset($_GET['compare_date']) && trim((string) $_GET['compare_date']) !== ''
    ? trim((string) $_GET['compare_date'])
    : null;
$rawValueDate = $_GET['value_date'] ?? $_GET['valuation_date'] ?? '';
$valueDate = trim((string) $rawValueDate) !== ''
    ? trim((string) $rawValueDate)
    : null;

$service = new PortfolioOverviewService();
try {
    $overview = $service->getOverview(
        $familyId,
        $accountId,
        $includeExited,
        $statusFilter,
        $ctx->userId,
        $pensionMode,
        null,
        $period,
        $fromDate,
        $toDate,
        $compareDate,
        $valueDate
    );
    Response::ok($overview);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400, 'INVALID_PERIOD_RANGE');
} catch (RuntimeException $e) {
    $status = $e->getCode() === 403 ? 403 : 404;
    Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'INVESTMENTS_ERROR');
}
