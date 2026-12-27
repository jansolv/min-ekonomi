<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\GlobalImportProfileService;

$method = Response::requireMethod(['GET', 'POST']);

// Strikt RBAC: endast SYSTEM_ADMIN (plus CSRF-kontroll på POST)
$ctx = TenantGuard::requireSystemAdmin(true);
$service = new GlobalImportProfileService();

try {
    if ($method === 'GET') {
        Response::ok($service->listDashboard($ctx));
    }

    $body = Response::readJsonBody();
    $action = strtolower(trim((string) ($body['action'] ?? 'promote_to_global')));

    if ($action === 'promote_to_global' || $action === 'promote') {
        $sourceProfileId = (int) ($body['source_profile_id'] ?? $body['id'] ?? 0);
        if ($sourceProfileId <= 0) {
            Response::error('Ogiltigt source_profile_id.', 400, 'INVALID_SOURCE_PROFILE_ID');
        }
        $options = $body;
        if ($action === 'promote_to_global' && !array_key_exists('merge_on_exists', $options)) {
            $options['merge_on_exists'] = true;
        }
        $result = $service->promoteFamilyProfile($ctx, $sourceProfileId, $options);
        if (!empty($result['conflict'])) {
            Response::error(
                sprintf(
                    'En global mall ("%s") finns redan för detta formatfingeravtryck. Bekräfta överskrivning eller slå ihop typmappningar.',
                    (string) ($result['existing_source_name'] ?? '')
                ),
                409,
                'GLOBAL_PROFILE_EXISTS',
                $result
            );
        }
        $status = in_array((string) ($result['action'] ?? ''), ['UPDATED', 'MERGED'], true) ? 200 : 201;
        Response::ok($result, [], $status);
    }

    Response::error('Ogiltig åtgärd. Använd promote_to_global.', 400, 'INVALID_ACTION');
} catch (RuntimeException|InvalidArgumentException $e) {
    $status = str_contains(mb_strtolower($e->getMessage(), 'UTF-8'), 'åtkomst nekad') ? 403 : 422;
    Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'GLOBAL_PROFILE_ERROR');
} catch (\Throwable $e) {
    Response::handleException($e);
}
