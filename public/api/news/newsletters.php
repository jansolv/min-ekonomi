<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\News\NewsSweepException;
use MinEkonomi\Services\News\WeeklyNewsletterService;

Response::requireMethod('GET');

$ctx = TenantGuard::requireFamilyContext(false);
$familyId = $ctx->requireFamilyId();
$yearWeek = isset($_GET['year_week']) ? trim((string) $_GET['year_week']) : null;

$service = new WeeklyNewsletterService();

try {
    Response::ok($service->listNewsletters($familyId, $yearWeek));
} catch (NewsSweepException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Kunde inte hämta veckobrev: ' . $e->getMessage(), 500, 'NEWSLETTERS_ERROR');
}
