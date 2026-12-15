<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Budget\BudgetAndForecastEngine;

$method = Response::requireMethod(['GET', 'PUT', 'PATCH', 'POST']);
$engine = new BudgetAndForecastEngine();

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $year = isset($_GET['year']) && ctype_digit((string) $_GET['year'])
        ? (int) $_GET['year']
        : (int) date('Y');
    $extraMode = (string) ($_GET['extraordinary'] ?? BudgetAndForecastEngine::EXTRAORDINARY_EXCLUDE);
    $asOfMonth = isset($_GET['as_of_month']) && ctype_digit((string) $_GET['as_of_month'])
        ? (int) $_GET['as_of_month']
        : null;

    try {
        $overview = $engine->getBudgetOverview($ctx->requireFamilyId(), $year, $extraMode, $asOfMonth);
        $overview['can_manage'] = $ctx->isFamilyAdmin();
        Response::ok($overview);
    } catch (InvalidArgumentException $e) {
        Response::error($e->getMessage(), 400, 'VALIDATION_ERROR');
    }
}

// PUT / PATCH / POST: spara en eller flera budgetceller (endast FAMILY_ADMIN)
$ctx = TenantGuard::requireFamilyAdmin(true);
$body = Response::readJsonBody();

$year = (int) ($body['budget_year'] ?? date('Y'));
$cells = $body['cells'] ?? [];
$versionId = isset($body['budget_version_id']) && $body['budget_version_id'] !== null && $body['budget_version_id'] !== ''
    ? (int) $body['budget_version_id']
    : null;

if (!is_array($cells) || $cells === []) {
    Response::error('Ange minst en budgetcell i fältet "cells".', 400, 'EMPTY_CELLS');
}

try {
    $result = $engine->saveCells($ctx, $year, $cells, $versionId);
    Response::ok($result);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 404, 'BUDGET_ERROR');
}
