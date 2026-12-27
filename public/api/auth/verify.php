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
    Response::ok(Auth::inspectMagicLink($rawToken, $viewerIsStandalone));
}

$body = Response::readJsonBody();
$token = trim((string) ($body['token'] ?? ''));
$action = trim((string) ($body['action'] ?? 'login_here'));

if ($token === '') {
    Response::error('Ogiltig inloggningslänk.', 400, 'INVALID_CREDENTIALS');
}

if (!in_array($action, ['approve', 'login_here'], true)) {
    Response::error('Ogiltig åtgärd. Använd approve eller login_here.', 400, 'INVALID_ACTION');
}

try {
    if ($action === 'approve') {
        Response::ok(Auth::approveMagicLink($token));
    }

    $ctx = Auth::verifyMagicLink($token);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 401, 'MAGIC_LINK_VERIFICATION_FAILED');
}

Response::ok([
    'action'        => 'login_here',
    'status'        => 'consumed',
    'authenticated' => true,
    'user'          => $ctx->toPublicArray(),
    'csrf_token'    => $ctx->csrfToken,
]);
