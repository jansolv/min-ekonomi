<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\ExcelSeedImporter;

Response::requireMethod(['POST']);

// Kräver FAMILY_ADMIN + CSRF-token, strikt scoped till serververifierad active_family_id
$ctx = TenantGuard::requireFamilyAdmin(true);

$importer = new ExcelSeedImporter();

try {
    $reset = $importer->resetSeedData($ctx);
    Response::ok([
        'reset'   => $reset,
        'message' => 'Kategorier, kategoriregler och budgetar har rensats för familjen.',
    ]);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 409, 'SEED_RESET_BLOCKED');
}
