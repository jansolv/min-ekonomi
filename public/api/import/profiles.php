<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\ImportProfileMatcher;
use MinEkonomi\Services\Import\UniversalImportGate;

$method = Response::requireMethod(['GET', 'PATCH', 'DELETE']);

$matcher = new ImportProfileMatcher();

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $familyId = $ctx->requireFamilyId();

    $gate = new UniversalImportGate();

    Response::ok([
        'profiles'         => $matcher->listProfiles($familyId, true),
        'aliases'          => $matcher->listAliases($familyId),
        'pending_sessions' => $gate->listPendingStagingSessions($familyId, $ctx->userId, $ctx->isFamilyAdmin()),
        'can_manage'       => $ctx->isFamilyAdmin(),
        'is_system_admin'  => $ctx->isSystemAdmin,
    ]);
}

if ($method === 'PATCH') {
    $ctx = TenantGuard::requireAuth(true);
    $body = Response::readJsonBody();
    $profileId = (int) ($body['id'] ?? 0);
    if ($profileId <= 0) {
        Response::error('Ogiltigt profil-ID.', 400, 'INVALID_PROFILE_ID');
    }

    try {
        $updated = $matcher->updateProfile($ctx, $profileId, $body);
        Response::ok(['profile' => $updated]);
    } catch (RuntimeException|InvalidArgumentException $e) {
        Response::error($e->getMessage(), 422, 'PROFILE_UPDATE_ERROR');
    }
}

// DELETE: radera formatprofil eller kontoalias (?type=alias&id=...)
$ctx = TenantGuard::requireAuth(true);
$body = Response::readJsonBody();
$type = strtolower(trim((string) ($_GET['type'] ?? $body['type'] ?? 'profile')));
$id = (int) ($_GET['id'] ?? $body['id'] ?? 0);

if ($id <= 0) {
    Response::error('Ogiltigt ID.', 400, 'INVALID_ID');
}

try {
    if ($type === 'alias') {
        if (!$ctx->isFamilyAdmin()) {
            Response::error('Endast Familjeadministratör kan radera kontoalias.', 403, 'FORBIDDEN_FAMILY_ADMIN_ONLY');
        }
        $matcher->deleteAlias($ctx, $id);
        Response::ok(['deleted' => true, 'type' => 'alias', 'id' => $id]);
    }

    $matcher->deleteProfile($ctx, $id);
    Response::ok(['deleted' => true, 'type' => 'profile', 'id' => $id]);
} catch (RuntimeException|InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'PROFILE_DELETE_ERROR');
}
