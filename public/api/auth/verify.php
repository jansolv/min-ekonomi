<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Response;

$method = Response::requireMethod(['GET', 'POST']);

if ($method === 'GET') {
    // Skanningsskyddad inspektion: förbrukar ALDRIG token (skyddar mot e-postskannrar/prefetch)
    $rawToken = trim((string) ($_GET['token'] ?? ''));
    Response::ok(Auth::inspectMagicLink($rawToken));
}

$body = Response::readJsonBody();
$token = trim((string) ($body['token'] ?? ''));

if ($token === '') {
    Response::error('Ogiltig inloggningslänk.', 400, 'INVALID_CREDENTIALS');
}

try {
    $ctx = Auth::verifyMagicLink($token);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 401, 'MAGIC_LINK_VERIFICATION_FAILED');
}

Response::ok([
    'authenticated' => true,
    'user'          => $ctx->toPublicArray(),
    'csrf_token'    => $ctx->csrfToken,
]);
