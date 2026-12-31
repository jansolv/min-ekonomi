<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Budget\BudgetAndForecastEngine;

Response::requireMethod('POST');
$ctx = TenantGuard::requireFamilyAdmin(true);
$body = Response::readJsonBody();
$engine = new BudgetAndForecastEngine();

$action = strtolower(trim((string) ($body['action'] ?? 'create_revision')));

try {
    if ($action === 'create_revision') {
        $year = (int) ($body['budget_year'] ?? date('Y'));
        $effectiveFromMonth = (int) ($body['effective_from_month'] ?? 0);
        $label = (string) ($body['label'] ?? '');
        $note = isset($body['note']) ? (string) $body['note'] : null;
        $prefillSource = strtolower(trim((string) ($body['prefill_source'] ?? BudgetAndForecastEngine::PREFILL_CURRENT)));

        $revision = $engine->createRevision($ctx, $year, $effectiveFromMonth, $label, $note, $prefillSource);
        Response::ok(['revision' => $revision], [], 201);
    }

    if ($action === 'create_from_actuals') {
        $targetYear = (int) ($body['target_year'] ?? $body['budget_year'] ?? date('Y'));
        $result = $engine->createBudgetFromActuals($ctx, $targetYear);
        Response::ok($result, [], 201);
    }

    if ($action === 'copy_year' || $action === 'copy_previous_year') {
        $targetYear = (int) ($body['target_year'] ?? date('Y'));
        $sourceYear = isset($body['source_year']) && $body['source_year'] !== '' && $body['source_year'] !== null
            ? (int) $body['source_year']
            : null;

        $result = $engine->copyFromYear($ctx, $targetYear, $sourceYear);
        Response::ok($result, [], 201);
    }

    Response::error('Okänd åtgärd (ange create_revision, create_from_actuals, copy_year eller copy_previous_year).', 400, 'INVALID_ACTION');
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 409, 'BUDGET_REVISION_ERROR');
}
