<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\News\NewsSweepException;
use MinEkonomi\Services\News\WeeklyNewsletterService;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$service = new WeeklyNewsletterService();

try {
    if ($method === 'GET') {
        $ctx = TenantGuard::requireFamilyContext(false);
        Response::ok($service->getSettings($ctx->requireFamilyId()));
    }

    if ($method === 'POST' || $method === 'PATCH' || $method === 'PUT') {
        $ctx = TenantGuard::requireFamilyAdmin(true);
        $body = Response::readJsonBody();
        $updated = $service->saveSettings($ctx->requireFamilyId(), $body, $ctx->userId);
        Response::ok($updated);
    }

    Response::error('HTTP-metoden stöds inte.', 405, 'METHOD_NOT_ALLOWED');
} catch (NewsSweepException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Kunde inte hantera veckobrevsinställningar: ' . $e->getMessage(), 500, 'NEWSLETTER_SETTINGS_ERROR');
}
