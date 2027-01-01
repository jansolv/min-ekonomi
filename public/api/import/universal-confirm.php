<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\UniversalImportGate;

Response::requireMethod('POST');

$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$action = strtolower(trim((string) ($body['action'] ?? 'preview')));
$stagingToken = trim((string) ($body['staging_token'] ?? ''));
$stagingSessionId = isset($body['staging_session_id']) && is_numeric($body['staging_session_id'])
    ? (int) $body['staging_session_id']
    : 0;

if (!in_array($action, ['resume', 'cancel'], true) && $stagingToken === '') {
    Response::error('staging_token saknas.', 400, 'MISSING_STAGING_TOKEN');
}

$gate = new UniversalImportGate();

try {
    if ($action === 'resume') {
        if ($stagingSessionId <= 0) {
            Response::error('staging_session_id saknas.', 400, 'MISSING_SESSION_ID');
        }
        $res = $gate->resumeStagingSessionById($ctx, $stagingSessionId);
        Response::ok($res);
    }

    if ($action === 'preview') {
        $adjustedProfile = is_array($body['profile'] ?? null) ? $body['profile'] : [];
        foreach (['snapshot_date', 'rows', 'pension_accounts', 'document_total_sek', 'blueprint', 'source_name', 'target_domain', 'invert_amount_sign', 'transaction_type_mappings', 'deduplicate_paired_issue_qty'] as $passKey) {
            if (array_key_exists($passKey, $body)) {
                $adjustedProfile[$passKey] = $body[$passKey];
            }
        }
        $res = $gate->previewStagingSession($ctx, $stagingToken, $adjustedProfile);
        Response::ok($res);
    }

    if ($action === 'refine_template') {
        $res = $gate->refineDocumentTemplate($ctx, $stagingToken, $body);
        Response::ok($res);
    }

    if ($action === 'commit') {
        $res = $gate->confirmStagingSession($ctx, $stagingToken, $body);
        Response::ok($res, [], 201);
    }

    if ($action === 'reanalyze_ai') {
        $res = $gate->reanalyzeStagingSessionWithAi($ctx, $stagingToken);
        Response::ok($res);
    }

    if ($action === 'cancel') {
        if ($stagingToken !== '') {
            $res = $gate->cancelStagingSession($ctx, $stagingToken);
        } elseif ($stagingSessionId > 0) {
            $res = $gate->cancelStagingSessionById($ctx, $stagingSessionId);
        } else {
            Response::error('staging_token eller staging_session_id saknas.', 400, 'MISSING_STAGING_TOKEN');
        }
        Response::ok($res);
    }

    Response::error('Ogiltig åtgärd. Använd preview, refine_template, commit, reanalyze_ai, resume eller cancel.', 400, 'INVALID_ACTION');
} catch (PDOException $e) {
    $errorId = Response::logError($e);
    $driverCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
    $sqlState = isset($e->errorInfo[0]) ? (string) $e->errorInfo[0] : (string) $e->getCode();
    $details = [];
    if (Config::isLoaded() && Config::isDebug()) {
        $details = [
            'sqlstate'    => $sqlState,
            'driver_code' => $driverCode,
            'file'        => basename($e->getFile()),
            'line'        => $e->getLine(),
            'detail'      => PiiScrubber::scrubString($e->getMessage()),
        ];
    }
    $hint = ($driverCode === 1153 || $driverCode === 2006)
        ? ' Kontrollera MySQL wait_timeout och max_allowed_packet.'
        : '';
    Response::error(
        sprintf('Databasfel efter dokumentanalys (felkod %d).%s Försök igen eller kontakta administratören.', $driverCode, $hint),
        500,
        'DATABASE_ERROR',
        $details,
        $errorId
    );
} catch (RuntimeException|InvalidArgumentException $e) {
    $status = $e->getCode() === 403 ? 403 : 422;
    Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'UNIVERSAL_CONFIRM_ERROR');
} catch (Throwable $e) {
    Response::handleException($e);
}
