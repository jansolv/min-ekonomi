<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\AI\ChatException;
use MinEkonomi\Services\AI\ChatService;

Response::requireMethod('POST');

if (function_exists('set_time_limit')) {
    @set_time_limit(180);
}

$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

try {
    $service = new ChatService();
    $res = $service->sendMessage($ctx, $body);
    Response::ok($res);
} catch (ChatException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400, 'INVALID_CHAT_REQUEST');
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 422, 'CHAT_ERROR');
} catch (\Throwable $e) {
    Response::handleException($e);
}
