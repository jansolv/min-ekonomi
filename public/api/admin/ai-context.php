<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\AI\ChatContextBuilder;
use MinEkonomi\Services\AI\ChatException;

$method = Response::requireMethod(['GET', 'POST', 'PUT']);
$builder = new ChatContextBuilder();

try {
    if ($method === 'GET') {
        $ctx = TenantGuard::requireFamilyContext(false);
        $data = $builder->getBaseContext($ctx->requireFamilyId());
        $data['can_edit'] = $ctx->isFamilyAdmin();
        Response::ok($data);
    }

    $ctx = TenantGuard::requireFamilyAdmin(true);
    $body = Response::readJsonBody();
    $rawText = (string) ($body['ai_base_context'] ?? $body['content'] ?? '');
    $saved = $builder->saveBaseContext($ctx, $rawText);
    $saved['can_edit'] = true;
    $saved['message'] = $saved['ai_base_context'] !== null
        ? 'Familjens AI-baskontext sparades.'
        : 'Familjens AI-baskontext rensades.';
    Response::ok($saved);
} catch (ChatException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (\Throwable $e) {
    Response::handleException($e);
}
