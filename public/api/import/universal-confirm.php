<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\UniversalImportGate;

Response::requireMethod('POST');

$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$action = strtolower(trim((string) ($body['action'] ?? 'preview')));
$stagingToken = trim((string) ($body['staging_token'] ?? ''));

if ($stagingToken === '') {
    Response::error('staging_token saknas.', 400, 'MISSING_STAGING_TOKEN');
}

$gate = new UniversalImportGate();

try {
    if ($action === 'preview') {
        $adjustedProfile = is_array($body['profile'] ?? null) ? $body['profile'] : [];
        foreach (['snapshot_date', 'rows', 'source_name', 'target_domain', 'invert_amount_sign'] as $passKey) {
            if (array_key_exists($passKey, $body)) {
                $adjustedProfile[$passKey] = $body[$passKey];
            }
        }
        $res = $gate->previewStagingSession($ctx, $stagingToken, $adjustedProfile);
        Response::ok($res);
    }

    if ($action === 'commit') {
        if (!$ctx->isFamilyAdmin()) {
            Response::error('Endast Familjeadministratör kan bekräfta nya formatprofiler eller kontobeslut.', 403, 'FORBIDDEN_FAMILY_ADMIN_ONLY');
        }
        $res = $gate->confirmStagingSession($ctx, $stagingToken, $body);
        Response::ok($res, [], 201);
    }

    if ($action === 'cancel') {
        $res = $gate->cancelStagingSession($ctx, $stagingToken);
        Response::ok($res);
    }

    Response::error('Ogiltig åtgärd. Använd preview, commit eller cancel.', 400, 'INVALID_ACTION');
} catch (RuntimeException|InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'UNIVERSAL_CONFIRM_ERROR');
} catch (Throwable $e) {
    Response::handleException($e);
}
