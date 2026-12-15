<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Response;

Response::requireMethod('POST');

$body = Response::readJsonBody();
$email = trim((string) ($body['email'] ?? ''));

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    Response::error('Ange en giltig e-postadress.', 400, 'INVALID_EMAIL');
}

$result = Auth::requestMagicLink($email);

Response::ok([
    'message'     => 'Om din e-postadress är registrerad har vi skickat en inloggningslänk och en 2-siffrig kontrollkod.',
    'ttl_minutes' => $result['ttl_minutes'],
]);
