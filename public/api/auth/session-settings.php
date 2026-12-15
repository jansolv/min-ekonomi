<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;

$method = Response::requireMethod(['GET', 'PATCH', 'POST']);
$ctx = TenantGuard::requireAuth(true);

if ($method === 'GET') {
    Response::ok([
        'idle_timeout_minutes' => $ctx->idleTimeoutMinutes,
        'min_minutes'          => Auth::MIN_IDLE_TIMEOUT,
        'max_minutes'          => Auth::MAX_IDLE_TIMEOUT,
    ]);
}

$body = Response::readJsonBody();
$minutes = (int) ($body['idle_timeout_minutes'] ?? 0);

try {
    $updated = Auth::updateIdleTimeout($ctx, $minutes);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 400, 'INVALID_SESSION_TIMEOUT');
}

Response::ok([
    'idle_timeout_minutes' => $updated,
    'message'              => sprintf('Sessionstimeout uppdaterad till %d minuter.', $updated),
]);
