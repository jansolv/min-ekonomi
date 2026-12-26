<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\AI\ChatException;
use MinEkonomi\Services\AI\ChatService;

$method = Response::requireMethod(['GET', 'POST', 'DELETE']);
$ctx = TenantGuard::requireFamilyContext($method !== 'GET');
$service = new ChatService();

try {
    if ($method === 'GET') {
        $sid = isset($_GET['session_id']) && ctype_digit((string) $_GET['session_id'])
            ? (int) $_GET['session_id']
            : null;
        Response::ok($service->listHistory($ctx, $sid));
    }

    if ($method === 'POST') {
        $body = Response::readJsonBody();
        $action = strtolower(trim((string) ($body['action'] ?? 'new')));
        if ($action === 'new') {
            $mode = (string) ($body['model_mode'] ?? 'standard');
            $rawCtxAsset = $body['context_asset_id'] ?? $body['context_family_asset_id'] ?? null;
            $contextAssetId = is_numeric($rawCtxAsset) && (int) $rawCtxAsset > 0 ? (int) $rawCtxAsset : null;
            Response::ok(['session' => $service->createSession($ctx, $mode, $contextAssetId)], [], 201);
        }
        if ($action === 'delete') {
            $sid = isset($body['session_id']) && is_numeric($body['session_id']) ? (int) $body['session_id'] : null;
            $all = !empty($body['delete_all']);
            Response::ok($service->deleteSession($ctx, $sid, $all));
        }
        Response::error('Ogiltig åtgärd.', 400, 'INVALID_ACTION');
    }

    // DELETE
    $body = Response::readJsonBody();
    $sid = isset($_GET['session_id']) && ctype_digit((string) $_GET['session_id'])
        ? (int) $_GET['session_id']
        : (isset($body['session_id']) && is_numeric($body['session_id']) ? (int) $body['session_id'] : null);
    $all = (($_GET['delete_all'] ?? '') === '1') || !empty($body['delete_all']);
    Response::ok($service->deleteSession($ctx, $sid, $all));
} catch (ChatException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400, 'INVALID_REQUEST');
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 404, 'CHAT_SESSION_ERROR');
} catch (\Throwable $e) {
    Response::handleException($e);
}
