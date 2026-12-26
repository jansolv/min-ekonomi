<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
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

$service = new PortfolioOverviewService();
$overview = $service->getOverview($familyId, $accountId, $includeExited, $statusFilter);

Response::ok($overview);
