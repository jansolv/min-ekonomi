<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\AvanzaAccountGate;
use MinEkonomi\Services\Import\AvanzaCsvImporter;
use MinEkonomi\Services\Import\AvanzaPositionsImporter;

Response::requireMethod('POST');

$ctx = TenantGuard::requireFamilyAdmin(true);
$body = Response::readJsonBody();

$batchId = (int) ($body['batch_id'] ?? $body['import_batch_id'] ?? 0);
if ($batchId <= 0) {
    Response::error('Ogiltigt batch-ID.', 400, 'INVALID_BATCH_ID');
}

$action = strtoupper(trim((string) ($body['action'] ?? 'RESOLVE')));
$gate = new AvanzaAccountGate();

try {
    if ($action === 'CANCEL') {
        $res = $gate->cancelStagedBatch($ctx, $batchId);
        Response::ok($res);
    }

    $decisions = $body['decisions'] ?? [];
    if (!is_array($decisions) || $decisions === []) {
        Response::error('Beslut krävs för okända konton innan importen kan slutföras.', 400, 'DECISIONS_REQUIRED');
    }

    $resolved = $gate->resolveGateDecisions($ctx, $batchId, $decisions);
    $batch = $resolved['batch'];
    $stagingPath = (string) $resolved['staging_path'];
    $summary = $resolved['summary'];
    $sourceType = (string) $batch['source_type'];
    $originalFilename = (string) $batch['original_filename'];

    if ($sourceType === 'AVANZA_POSITIONS') {
        $importer = new AvanzaPositionsImporter(null, null, $gate);
        $receipt = $importer->importFromTempFile(
            $ctx,
            $stagingPath,
            $originalFilename,
            is_string($summary['snapshot_date'] ?? null) ? $summary['snapshot_date'] : null,
            $batchId
        );
    } else {
        $importer = new AvanzaCsvImporter(null, null, $gate);
        $receipt = $importer->importFromTempFile($ctx, $stagingPath, $originalFilename, $batchId);
    }

    $receipt['added_accounts'] = $resolved['added_accounts'];
    $receipt['linked_accounts'] = $resolved['linked_accounts'] ?? [];
    $receipt['ignored_accounts'] = $resolved['ignored_accounts'];

    Response::ok($receipt, [], 201);
} catch (RuntimeException|InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'AVANZA_GATE_ERROR');
}
