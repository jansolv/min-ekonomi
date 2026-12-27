<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\GlobalImportProfileService;

$method = Response::requireMethod(['GET', 'POST', 'PATCH', 'DELETE']);

// Strikt RBAC: endast SYSTEM_ADMIN (plus CSRF-kontroll på alla muterande anrop)
$ctx = TenantGuard::requireSystemAdmin(true);
$service = new GlobalImportProfileService();

try {
    if ($method === 'GET') {
        Response::ok($service->listDashboard($ctx));
    }

    $body = Response::readJsonBody();

    if ($method === 'POST') {
        $action = strtolower(trim((string) ($body['action'] ?? 'promote')));

        if ($action === 'promote' || $action === 'promote_to_global') {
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
                    sprintf('En global mall ("%s") finns redan för detta formatfingeravtryck. Bekräfta överskrivning för att uppdatera den.', (string) ($result['existing_source_name'] ?? '')),
                    409,
                    'GLOBAL_PROFILE_EXISTS',
                    $result
                );
            }
            $status = in_array((string) ($result['action'] ?? ''), ['UPDATED', 'MERGED'], true) ? 200 : 201;
            Response::ok($result, [], $status);
        }

        if ($action === 'import_json') {
            $template = $body['template'] ?? $body;
            if (is_string($template)) {
                $decoded = json_decode($template, true);
                if (!is_array($decoded)) {
                    Response::error('Ogiltig JSON i mallen.', 400, 'INVALID_TEMPLATE_JSON');
                }
                $template = $decoded;
            }
            if (!is_array($template)) {
                Response::error('Malldata saknas eller är ogiltig.', 400, 'INVALID_TEMPLATE_JSON');
            }
            $overwrite = !empty($body['overwrite']);
            $result = $service->importGlobalJson($ctx, $template, $overwrite);
            if (!empty($result['conflict'])) {
                Response::error(
                    sprintf('En global mall ("%s") finns redan för detta formatfingeravtryck. Markera överskrivning för att uppdatera den.', (string) ($result['existing_source_name'] ?? '')),
                    409,
                    'GLOBAL_PROFILE_EXISTS',
                    $result
                );
            }
            $status = ($result['action'] ?? '') === 'UPDATED' ? 200 : 201;
            Response::ok($result, [], $status);
        }

        Response::error('Ogiltig åtgärd. Använd promote eller import_json.', 400, 'INVALID_ACTION');
    }

    if ($method === 'PATCH') {
        $profileId = (int) ($body['id'] ?? 0);
        if ($profileId <= 0) {
            Response::error('Ogiltigt profil-ID.', 400, 'INVALID_PROFILE_ID');
        }
        $updated = $service->updateGlobalProfile($ctx, $profileId, $body);
        Response::ok(['profile' => $updated]);
    }

    // DELETE
    $profileId = (int) ($_GET['id'] ?? $body['id'] ?? 0);
    if ($profileId <= 0) {
        Response::error('Ogiltigt profil-ID.', 400, 'INVALID_PROFILE_ID');
    }
    $deleted = $service->deleteGlobalProfile($ctx, $profileId);
    Response::ok($deleted);
} catch (RuntimeException|InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'GLOBAL_PROFILE_ERROR');
} catch (\Throwable $e) {
    Response::handleException($e);
}
