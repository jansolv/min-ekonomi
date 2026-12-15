<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\BankImportService;

$method = Response::requireMethod(['GET', 'POST', 'PATCH']);

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $batchId = isset($_GET['batch_id']) && ctype_digit((string) $_GET['batch_id'])
        ? (int) $_GET['batch_id']
        : null;

    $service = new BankImportService();
    $rows = $service->listQuarantineRows($ctx->requireFamilyId(), $batchId);

    Response::ok(['rows' => $rows]);
}

$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$stagingId = (int) ($body['staging_id'] ?? $body['id'] ?? 0);
$action = strtoupper(trim((string) ($body['action'] ?? '')));

if ($stagingId <= 0 || $action === '') {
    Response::error('staging_id och action (IMPORT eller DISCARD) krävs.', 400, 'INVALID_QUARANTINE_REQUEST');
}

$service = new BankImportService();

try {
    $result = $service->resolveQuarantineRow($ctx, $stagingId, $action, $body);
    Response::ok($result);
} catch (RuntimeException|InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'QUARANTINE_ERROR');
}
