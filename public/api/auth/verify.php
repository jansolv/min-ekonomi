<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Response;

$method = Response::requireMethod(['GET', 'POST']);

if ($method === 'GET') {
    // Skanningsskyddad inspektion: förbrukar ALDRIG token (skyddar mot e-postskannrar/prefetch)
    $rawToken = trim((string) ($_GET['token'] ?? ''));
    $viewerIsStandalone = false;
    if (array_key_exists('is_standalone', $_GET)) {
        $viewerIsStandalone = filter_var($_GET['is_standalone'], FILTER_VALIDATE_BOOLEAN);
    } elseif (isset($_GET['client_mode']) && is_string($_GET['client_mode'])) {
        $viewerIsStandalone = strtolower(trim($_GET['client_mode'])) === 'pwa';
    }
    try {
        Response::ok(Auth::inspectMagicLink($rawToken, $viewerIsStandalone));
    } catch (Throwable $e) {
        Response::handleException($e);
    }
}

$body = Response::readJsonBody();
$token = trim((string) ($body['token'] ?? ''));
$rawMode = trim((string) ($body['mode'] ?? $body['action'] ?? 'login_here'));

if ($token === '') {
    Response::error('Ogiltig inloggningslänk.', 400, 'INVALID_CREDENTIALS');
}

if (!in_array($rawMode, ['approve_remote', 'approve', 'login_here'], true)) {
    Response::error('Ogiltig åtgärd. Använd approve_remote eller login_here.', 400, 'INVALID_ACTION');
}

try {
    if ($rawMode === 'approve_remote' || $rawMode === 'approve') {
        Response::ok(Auth::approveMagicLink($token));
    }

    $ctx = Auth::verifyMagicLink($token);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 401, 'MAGIC_LINK_VERIFICATION_FAILED');
} catch (Throwable $e) {
    Response::handleException($e);
}

Response::ok([
    'mode'          => 'login_here',
    'action'        => 'login_here',
    'status'        => 'consumed',
    'authenticated' => true,
    'user'          => $ctx->toPublicArray(),
    'csrf_token'    => $ctx->csrfToken,
]);
