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

try {
    $result = Auth::requestMagicLink($email);
} catch (RuntimeException $e) {
    $status = $e->getCode() === 429 ? 429 : 400;
    Response::error($e->getMessage(), $status, $status === 429 ? 'RATE_LIMITED' : 'MAGIC_LINK_ERROR');
}

Response::ok([
    'message'     => 'Om din e-postadress är registrerad har vi skickat en inloggningslänk. Kolla din inkorg och klicka på länken för att logga in.',
    'ttl_minutes' => $result['ttl_minutes'],
]);
