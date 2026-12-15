<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Response;

Response::requireMethod('GET');

$ctx = Auth::currentContext();

if ($ctx === null) {
    Response::ok([
        'authenticated' => false,
        'user'          => null,
        'csrf_token'    => null,
    ]);
}

Response::ok([
    'authenticated' => true,
    'user'          => $ctx->toPublicArray(),
    'csrf_token'    => $ctx->csrfToken,
]);
