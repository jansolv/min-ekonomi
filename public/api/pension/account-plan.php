<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Pension\PensionPayoutProjectionService;

Response::requireMethod('POST');

$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$accountId = (int) ($body['account_id'] ?? 0);
if ($accountId <= 0) {
    Response::error('Ogiltigt account_id.', 422, 'INVALID_ACCOUNT_ID');
}

$service = new PensionPayoutProjectionService();

try {
    $saved = $service->saveAccountPlan($ctx, $accountId, $body);
    Response::ok(['plan' => $saved]);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $code = (int) $e->getCode();
    $status = in_array($code, [403, 404, 500], true) ? $code : 422;
    $errCode = match ($status) {
        403     => 'FORBIDDEN',
        404     => 'NOT_FOUND',
        500     => 'SERVER_ERROR',
        default => 'PENSION_PLAN_ERROR',
    };
    Response::error($e->getMessage(), $status, $errCode);
} catch (\Throwable $e) {
    Response::handleException($e);
}
