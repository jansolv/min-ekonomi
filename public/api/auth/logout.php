<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;

Response::requireMethod('POST');

$ctx = Auth::currentContext();
if ($ctx !== null) {
    TenantGuard::verifyCsrfIfMutating($ctx);
}

Auth::logout($ctx);

Response::ok([
    'logged_out' => true,
]);
