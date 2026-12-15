<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Response;

Response::requireMethod('POST');

$body = Response::readJsonBody();
$token = trim((string) ($body['token'] ?? ''));
$controlCode = trim((string) ($body['control_code'] ?? ''));

if ($token === '' || !preg_match('/^\d{2}$/', $controlCode)) {
    Response::error('Ange giltig inloggningslänk och 2-siffrig kontrollkod.', 400, 'INVALID_CREDENTIALS');
}

try {
    $ctx = Auth::verifyMagicLink($token, $controlCode);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 401, 'MAGIC_LINK_VERIFICATION_FAILED');
}

Response::ok([
    'authenticated' => true,
    'user'          => $ctx->toPublicArray(),
    'csrf_token'    => $ctx->csrfToken,
]);
