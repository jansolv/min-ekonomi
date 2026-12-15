<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\BankImportService;

Response::requireMethod('POST');

// Kräver FAMILY_ADMIN + CSRF-token
$ctx = TenantGuard::requireFamilyAdmin(true);
$body = Response::readJsonBody();

$batchId = (int) ($body['import_batch_id'] ?? $body['batch_id'] ?? 0);
if ($batchId <= 0) {
    Response::error('Ogiltigt import_batch_id.', 400, 'INVALID_BATCH_ID');
}

$service = new BankImportService();

try {
    $result = $service->rollbackBatch($ctx, $batchId);
    Response::ok($result);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 422, 'ROLLBACK_ERROR');
}
