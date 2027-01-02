<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Pension\PensionOptimizerService;

Response::requireMethod('POST');

$ctx = TenantGuard::requireFamilyContext(true);
// Släpp PHP-sessionslåset omedelbart så långa MindStudio-anrop aldrig låser användarens session
TenantGuard::releaseSessionLock();

$body = Response::readJsonBody();
$action = strtolower(trim((string) ($body['action'] ?? 'generate')));

$service = new PensionOptimizerService();

try {
    if ($action === 'save_proposal') {
        $saved = $service->saveProposal($ctx, $body);
        Response::ok([
            'scenario'              => $saved,
            'saved_overrides_count' => (int) ($saved['saved_overrides_count'] ?? ($saved['override_count'] ?? 0)),
        ]);
    }

    if ($action !== 'generate') {
        Response::error('Ogiltig åtgärd. Använd generate eller save_proposal.', 422, 'INVALID_ACTION');
    }

    $result = $service->generateProposal($ctx, $body);
    Response::ok($result);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $code = (int) $e->getCode();
    $status = in_array($code, [403, 404, 500, 502, 503], true) ? $code : 422;
    $errCode = match ($status) {
        403     => 'FORBIDDEN',
        404     => 'NOT_FOUND',
        503     => 'AI_NOT_CONFIGURED',
        502     => 'AI_INVALID_RESPONSE',
        500     => 'SERVER_ERROR',
        default => str_contains($e->getMessage(), 'account_overrides') ? 'AI_OPTIMIZER_EMPTY_OVERRIDES' : 'OPTIMIZE_ERROR',
    };
    Response::error($e->getMessage(), $status, $errCode);
} catch (\Throwable $e) {
    Response::handleException($e);
}
