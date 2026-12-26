<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Reports\ReportPdfGenerator;

Response::requireMethod('POST');

if (function_exists('set_time_limit')) {
    @set_time_limit(120);
}

$ctx = TenantGuard::requireFamilyAdmin(true);
$familyId = $ctx->requireFamilyId();

$generator = new ReportPdfGenerator(Database::connection());

try {
    $result = $generator->regenerateAllForFamily($familyId);
    Response::ok($result);
} catch (Throwable $e) {
    Response::error('Batch-regenerering av PDF:er misslyckades: ' . $e->getMessage(), 500, 'PDF_BATCH_ERROR');
}
