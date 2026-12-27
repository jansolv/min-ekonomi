<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Help\UserGuideService;

Response::requireMethod('GET');

// Kräver aktiv inloggad session (SYSTEM_ADMIN, FAMILY_ADMIN eller FAMILY_MEMBER).
$ctx = TenantGuard::requireAuth(false);

try {
    $service = new UserGuideService();
    $guide = $service->getGuide();

    $guide['viewer_role'] = ($ctx->isSystemAdmin && $ctx->familyRole === null)
        ? 'SYSTEM_ADMIN'
        : ($ctx->familyRole ?? 'USER');
    $guide['is_system_admin'] = $ctx->isSystemAdmin;

    Response::ok($guide);
} catch (Throwable $e) {
    $errorId = Response::logException($e, 'help_guide_load_failed');
    Response::error(
        'Kunde inte ladda användarhandledningen just nu.',
        500,
        'GUIDE_LOAD_ERROR',
        [],
        $errorId
    );
}
