<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Budget\BudgetAndForecastEngine;

$method = Response::requireMethod(['GET', 'POST']);
$engine = new BudgetAndForecastEngine();

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $year = isset($_GET['year']) && ctype_digit((string) $_GET['year'])
        ? (int) $_GET['year']
        : (int) date('Y');
    $fromMonth = isset($_GET['from_month']) && ctype_digit((string) $_GET['from_month'])
        ? (int) $_GET['from_month']
        : 1;

    try {
        $result = $engine->generateSuggestionsFromActuals($ctx->requireFamilyId(), $year, $fromMonth);
        Response::ok($result);
    } catch (InvalidArgumentException $e) {
        Response::error($e->getMessage(), 400, 'VALIDATION_ERROR');
    }
}

// POST: skapa v1 från föregående 12 månaders utfall (endast FAMILY_ADMIN) eller förhandsgranska (mode = 'preview')
$ctx = TenantGuard::requireFamilyAdmin(true);
$body = Response::readJsonBody();

$year = (int) ($body['budget_year'] ?? $body['target_year'] ?? date('Y'));
$mode = strtolower(trim((string) ($body['mode'] ?? 'create_v1')));
$fromMonth = isset($body['from_month']) && $body['from_month'] !== '' && $body['from_month'] !== null
    ? (int) $body['from_month']
    : 1;

try {
    if ($mode === 'preview') {
        $result = $engine->generateSuggestionsFromActuals($ctx->requireFamilyId(), $year, $fromMonth);
        Response::ok($result);
    }

    if ($mode !== 'create_v1') {
        Response::error('Ogiltigt läge (ange create_v1 eller preview).', 400, 'INVALID_MODE');
    }

    $result = $engine->createBudgetFromActuals($ctx, $year);
    Response::ok($result, [], 201);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 409, 'BUDGET_SUGGEST_ERROR');
}
