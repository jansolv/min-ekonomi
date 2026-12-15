<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\AvanzaAccountGate;

$method = Response::requireMethod(['GET', 'DELETE']);

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyAdmin(false);
    $gate = new AvanzaAccountGate();
    Response::ok([
        'ignored_accounts' => $gate->listIgnoredAccounts($ctx->requireFamilyId()),
    ]);
}

$ctx = TenantGuard::requireFamilyAdmin(true);
$body = Response::readJsonBody();
$ignoredId = (int) ($body['id'] ?? $_GET['id'] ?? 0);
if ($ignoredId <= 0) {
    Response::error('Ogiltigt ID för ignorerat konto.', 400, 'INVALID_ID');
}

$gate = new AvanzaAccountGate();
try {
    $gate->deleteIgnoredAccount($ctx, $ignoredId);
    Response::ok(['deleted' => true, 'id' => $ignoredId]);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 404, 'IGNORED_ACCOUNT_NOT_FOUND');
}
