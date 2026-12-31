<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\SnapshotBackfillService;

Response::requireMethod('PATCH');

$ctx = TenantGuard::requireFamilyContext(true);
$familyId = $ctx->requireFamilyId();
$body = Response::readJsonBody();

$pdo = Database::connection();

if (!CorporateActionEngine::hasColumn($pdo, 'investment_transactions', 'manual_cost_basis_sek')) {
    Response::error(
        'Databasmigreringen för manual_cost_basis_sek saknas. Kör database/migrations/2026_12_31_manual_cost_basis_in_kind.sql.',
        503,
        'MIGRATION_REQUIRED'
    );
}

$txId = isset($body['transaction_id']) && is_numeric($body['transaction_id'])
    ? (int) $body['transaction_id']
    : 0;
if ($txId <= 0) {
    Response::error('Ogiltigt transaktions-ID (transaction_id).', 422, 'INVALID_TRANSACTION_ID');
}

$stmt = $pdo->prepare(
    'SELECT it.id, it.account_id, it.family_asset_id, it.transaction_date, it.broker_type_raw,
            it.canonical_behavior_code, it.quantity, it.price_native, it.amount_sek, it.fx_rate,
            it.currency, it.manual_cost_basis_sek,
            a.account_category, a.owner_user_id,
            fa.asset_type, fa.name AS asset_name, fa.isin AS asset_isin, fa.parent_asset_id
     FROM investment_transactions it
     INNER JOIN accounts a ON a.id = it.account_id AND a.family_id = it.family_id
     LEFT JOIN family_assets fa ON fa.id = it.family_asset_id AND fa.family_id = it.family_id
     WHERE it.id = :tid AND it.family_id = :fid AND it.is_quarantined = 0
     LIMIT 1'
);
$stmt->execute([':tid' => $txId, ':fid' => $familyId]);
$txRow = $stmt->fetch();
if (!is_array($txRow)) {
    Response::error('Transaktionen hittades inte i din familj.', 404, 'TRANSACTION_NOT_FOUND');
}

$accountId = (int) $txRow['account_id'];
$visibility = new AccountVisibilityService($pdo);
if (!$visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $accountId)) {
    Response::error(
        'Du saknar behörighet att ändra anskaffningsvärdet för detta konto.',
        403,
        'FORBIDDEN'
    );
}

$sameDayStmt = $pdo->prepare(
    'SELECT id, account_id, family_asset_id, transaction_date, broker_type_raw,
            canonical_behavior_code, quantity, amount_sek
     FROM investment_transactions
     WHERE family_id = :fid
       AND account_id = :aid
       AND transaction_date = :dt
       AND is_quarantined = 0'
);
$sameDayStmt->execute([
    ':fid' => $familyId,
    ':aid' => $accountId,
    ':dt'  => (string) $txRow['transaction_date'],
]);
$sameDayTxs = $sameDayStmt->fetchAll() ?: [];

$isSubAsset = (strtoupper((string) ($txRow['asset_type'] ?? '')) === 'CORPORATE_ACTION_SUB')
    || ($txRow['parent_asset_id'] !== null && (
        CorporateActionEngine::isCorporateActionSubName((string) ($txRow['asset_name'] ?? ''))
        || CorporateActionEngine::isCorporateActionSubName((string) ($txRow['broker_type_raw'] ?? ''))
        || CorporateActionEngine::isCorporateActionSubIsin((string) ($txRow['asset_isin'] ?? ''))
    ));

if (!CorporateActionEngine::isExternalInKindDeposit($txRow, $sameDayTxs, $isSubAsset)) {
    Response::error(
        'Endast externa värdepappersinsättningar (quantity > 0 och amount_sek = 0) kan få manuellt anskaffningsvärde.',
        422,
        'INVALID_TRANSACTION_TYPE'
    );
}

$parseNonNegDecimal = static function (mixed $raw): ?string {
    if ($raw === null) {
        return null;
    }
    $clean = str_replace(["\u{00A0}", "\u{202F}", ' ', 'kr', 'KR', 'SEK', 'sek'], '', trim((string) $raw));
    if ($clean === '') {
        return null;
    }
    if (str_contains($clean, ',') && str_contains($clean, '.')) {
        if (strrpos($clean, ',') > strrpos($clean, '.')) {
            $clean = str_replace('.', '', $clean);
            $clean = str_replace(',', '.', $clean);
        } else {
            $clean = str_replace(',', '', $clean);
        }
    } elseif (str_contains($clean, ',')) {
        $clean = str_replace(',', '.', $clean);
    }
    $clean = str_replace("\u{2212}", '-', $clean);
    if (!preg_match('/^\d+(?:\.\d+)?$/', $clean)) {
        return '__INVALID__';
    }
    return $clean;
};

$absQty = DecimalMath::abs(DecimalMath::normalize((string) ($txRow['quantity'] ?? '0'), 6), 6);
$hasTotalKey = array_key_exists('manual_cost_basis_sek', $body);
$hasUnitKey = array_key_exists('unit_cost_sek', $body);
$forceReset = !empty($body['reset']);

$newManualValue = null;
if ($forceReset) {
    $newManualValue = null;
} elseif ($hasTotalKey) {
    $parsedTotal = $parseNonNegDecimal($body['manual_cost_basis_sek']);
    if ($parsedTotal === '__INVALID__') {
        Response::error('Ogiltigt belopp för manual_cost_basis_sek (ange ett tal >= 0).', 422, 'VALIDATION_ERROR');
    }
    if ($parsedTotal !== null) {
        $newManualValue = DecimalMath::normalize($parsedTotal, 2);
    } elseif ($hasUnitKey) {
        $parsedUnit = $parseNonNegDecimal($body['unit_cost_sek']);
        if ($parsedUnit === '__INVALID__') {
            Response::error('Ogiltigt värde för unit_cost_sek (ange ett tal >= 0).', 422, 'VALIDATION_ERROR');
        }
        if ($parsedUnit !== null) {
            $newManualValue = DecimalMath::mul(DecimalMath::normalize($parsedUnit, 6), $absQty, 2);
        }
    }
} elseif ($hasUnitKey) {
    $parsedUnit = $parseNonNegDecimal($body['unit_cost_sek']);
    if ($parsedUnit === '__INVALID__') {
        Response::error('Ogiltigt värde för unit_cost_sek (ange ett tal >= 0).', 422, 'VALIDATION_ERROR');
    }
    if ($parsedUnit !== null) {
        $newManualValue = DecimalMath::mul(DecimalMath::normalize($parsedUnit, 6), $absQty, 2);
    }
} else {
    Response::error('Ange manual_cost_basis_sek eller unit_cost_sek (eller null för Auto).', 422, 'VALIDATION_ERROR');
}

$upd = $pdo->prepare(
    'UPDATE investment_transactions
     SET manual_cost_basis_sek = :val
     WHERE id = :tid AND family_id = :fid'
);
$upd->execute([
    ':val' => $newManualValue,
    ':tid' => $txId,
    ':fid' => $familyId,
]);

if (CorporateActionEngine::hasTable($pdo, 'audit_logs')) {
    try {
        $audit = $pdo->prepare(
            'INSERT INTO audit_logs (family_id, user_id, actor_role, action, entity_type, entity_id, details_json)
             VALUES (:fid, :uid, :role, :action, :etype, :eid, :details)'
        );
        $audit->execute([
            ':fid'     => $familyId,
            ':uid'     => $ctx->userId,
            ':role'    => $ctx->actorRole(),
            ':action'  => $newManualValue === null ? 'IN_KIND_COST_BASIS_RESET' : 'IN_KIND_COST_BASIS_UPDATED',
            ':etype'   => 'investment_transaction',
            ':eid'     => $txId,
            ':details' => json_encode([
                'manual_cost_basis_sek' => $newManualValue,
            ], JSON_UNESCAPED_UNICODE),
        ]);
    } catch (Throwable) {
        // Ignorera om audit_logs har avvikande kolumnuppsättning i testdatabaser
    }
}

$engine = new CorporateActionEngine($pdo);
$calc = $engine->recalculateForFamily($familyId, true);

// Om familjen redan har historiska portföljsnapshots, räkna om TWR-serien från första snapshot/inbokningsdatum
if (CorporateActionEngine::hasTable($pdo, 'investment_performance_snapshots')) {
    try {
        $boundsStmt = $pdo->prepare(
            'SELECT MIN(snapshot_date) AS min_dt, MAX(snapshot_date) AS max_dt
             FROM investment_performance_snapshots
             WHERE family_id = :fid'
        );
        $boundsStmt->execute([':fid' => $familyId]);
        $bounds = $boundsStmt->fetch() ?: [];
        $minSnap = isset($bounds['min_dt']) && is_string($bounds['min_dt']) ? $bounds['min_dt'] : '';
        $maxSnap = isset($bounds['max_dt']) && is_string($bounds['max_dt']) ? $bounds['max_dt'] : '';
        if ($minSnap !== '' && $maxSnap !== '') {
            $txDate = (string) $txRow['transaction_date'];
            $fromDate = $txDate > $minSnap ? $txDate : $minSnap;
            if ($fromDate <= $maxSnap) {
                (new SnapshotBackfillService($pdo))->backfillForFamily($familyId, $minSnap, $maxSnap, '5Y');
            }
        }
    } catch (Throwable) {
        // Snapshot-backfill får aldrig blockera sparandet av manual_cost_basis_sek
    }
}

$run = $calc['tx_running_state'][$txId] ?? [];
$effCost = isset($run['effective_cost_basis_sek']) ? (string) $run['effective_cost_basis_sek'] : ($newManualValue ?? '0.00');
$effUnit = isset($run['effective_unit_cost_sek'])
    ? (string) $run['effective_unit_cost_sek']
    : (DecimalMath::compare($absQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0 ? DecimalMath::div($effCost, $absQty, 4) : '0.0000');
$source = isset($run['cost_basis_source']) && is_string($run['cost_basis_source'])
    ? $run['cost_basis_source']
    : ($newManualValue !== null ? 'MANUAL' : 'AUTO');

Response::ok([
    'transaction_id'           => $txId,
    'manual_cost_basis_sek'    => $newManualValue,
    'effective_cost_basis_sek' => $effCost,
    'effective_unit_cost_sek'  => $effUnit,
    'cost_basis_source'        => $source,
    'quantity'                 => $absQty,
    'avg_cost_sek_after'       => isset($run['avg_cost_sek_after']) ? DecimalMath::round((string) $run['avg_cost_sek_after'], 2) : '0.00',
], [], 200);
