<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Pension\PensionPayoutProjectionService;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET' && $method !== 'POST') {
    Response::error('Ogiltig HTTP-metod. Endast GET och POST stöds.', 405, 'METHOD_NOT_ALLOWED');
}

$service = new PensionPayoutProjectionService();

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    TenantGuard::releaseSessionLock();

    $ownerUserId = isset($_GET['owner_user_id']) && ctype_digit((string) $_GET['owner_user_id']) && (int) $_GET['owner_user_id'] > 0
        ? (int) $_GET['owner_user_id']
        : null;

    try {
        $profile = $service->getUserProfile($ctx->requireFamilyId(), $ctx->userId, $ownerUserId);
        Response::ok(['profile' => $profile]);
    } catch (RuntimeException $e) {
        $code = (int) $e->getCode();
        $status = $code === 403 ? 403 : 422;
        Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'PROFILE_ERROR');
    } catch (\Throwable $e) {
        Response::handleException($e);
    }
}

$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

try {
    $saved = $service->saveUserProfile($ctx, $body);
    Response::ok(['profile' => $saved]);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $code = (int) $e->getCode();
    $status = in_array($code, [403, 404, 500], true) ? $code : 422;
    $errCode = match ($status) {
        403     => 'FORBIDDEN',
        404     => 'NOT_FOUND',
        500     => 'SERVER_ERROR',
        default => 'PROFILE_ERROR',
    };
    Response::error($e->getMessage(), $status, $errCode);
} catch (\Throwable $e) {
    Response::handleException($e);
}
