<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Investments\CorporateActionEngine;

Response::requireMethod('POST');

$ctx = TenantGuard::requireFamilyContext(true);
$familyId = $ctx->requireFamilyId();
$body = Response::readJsonBody();

$familyAssetId = (int) ($body['family_asset_id'] ?? 0);
$rawIsin = strtoupper(preg_replace('/\s+/', '', (string) ($body['isin'] ?? '')) ?? '');
$rawYahoo = trim((string) ($body['yahoo_symbol'] ?? ''));

if ($familyAssetId <= 0) {
    Response::error('Ogiltigt family_asset_id.', 422, 'INVALID_ASSET_ID');
}
if (preg_match('/^[A-Z]{2}[A-Z0-9]{10}$/', $rawIsin) !== 1) {
    Response::error('ISIN måste bestå av 12 tecken (t.ex. SE0000123456).', 422, 'INVALID_ISIN');
}

$pdo = Database::connection();
$visibility = new AccountVisibilityService($pdo);

try {
    // Hämta tillgången inom samma familj
    $aStmt = $pdo->prepare(
        'SELECT id, global_asset_id, name, asset_type, currency, isin
         FROM family_assets
         WHERE id = :id AND family_id = :fid
         LIMIT 1'
    );
    $aStmt->execute([':id' => $familyAssetId, ':fid' => $familyId]);
    $asset = $aStmt->fetch();
    if (!is_array($asset)) {
        Response::error('Fonden hittades inte i din familj.', 404, 'ASSET_NOT_FOUND');
    }

    // Strikt ägarkontroll: tillgången måste ligga på minst ett PENSION-konto som användaren äger
    $accIds = [];
    if (CorporateActionEngine::hasTable($pdo, 'position_snapshots')) {
        $psStmt = $pdo->prepare(
            "SELECT DISTINCT ps.account_id
             FROM position_snapshots ps
             INNER JOIN accounts a ON a.id = ps.account_id AND a.family_id = ps.family_id
             WHERE ps.family_id = :fid AND ps.family_asset_id = :faid AND a.account_category = 'PENSION'"
        );
        $psStmt->execute([':fid' => $familyId, ':faid' => $familyAssetId]);
        foreach ($psStmt->fetchAll() ?: [] as $r) {
            $accIds[] = (int) $r['account_id'];
        }
    }
    if (CorporateActionEngine::hasTable($pdo, 'investment_transactions')) {
        $txStmt = $pdo->prepare(
            "SELECT DISTINCT it.account_id
             FROM investment_transactions it
             INNER JOIN accounts a ON a.id = it.account_id AND a.family_id = it.family_id
             WHERE it.family_id = :fid AND it.family_asset_id = :faid AND a.account_category = 'PENSION'"
        );
        $txStmt->execute([':fid' => $familyId, ':faid' => $familyAssetId]);
        foreach ($txStmt->fetchAll() ?: [] as $r) {
            $accIds[] = (int) $r['account_id'];
        }
    }
    $accIds = array_values(array_unique($accIds));

    $canManage = false;
    foreach ($accIds as $aid) {
        if ($visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $aid)) {
            $canManage = true;
            break;
        }
    }
    if (!$canManage) {
        Response::error('Endast ägaren av pensionskontot får ange eller ändra fondens ISIN.', 403, 'FORBIDDEN');
    }

    $oldGlobalId = $asset['global_asset_id'] !== null ? (int) $asset['global_asset_id'] : null;
    $newGlobalId = $oldGlobalId;

    Database::transaction(function (PDO $tx) use (
        $familyId,
        $familyAssetId,
        $asset,
        $rawIsin,
        $rawYahoo,
        $oldGlobalId,
        &$newGlobalId
    ): void {
        // Kontrollera om global_assets redan har en rad med detta ISIN
        $gStmt = $tx->prepare('SELECT id FROM global_assets WHERE isin = :isin LIMIT 1');
        $gStmt->execute([':isin' => $rawIsin]);
        $existingGid = $gStmt->fetchColumn();

        if ($existingGid !== false) {
            $newGlobalId = (int) $existingGid;
            if ($rawYahoo !== '') {
                $tx->prepare('UPDATE global_assets SET yahoo_symbol = :ysym, is_active = 1 WHERE id = :gid')
                    ->execute([':ysym' => mb_substr($rawYahoo, 0, 32), ':gid' => $newGlobalId]);
            } else {
                $tx->prepare('UPDATE global_assets SET is_active = 1 WHERE id = :gid')
                    ->execute([':gid' => $newGlobalId]);
            }

            // Kopiera ev. MINPENSION_SNAPSHOT-kurser till den delade global_assets-raden om datumet saknas
            if ($oldGlobalId !== null && $oldGlobalId !== $newGlobalId && CorporateActionEngine::hasTable($tx, 'daily_prices')) {
                $oldPrices = $tx->prepare(
                    "SELECT price_date, close_price, currency, source
                     FROM daily_prices
                     WHERE global_asset_id = :ogid AND (close_price + 0) > 0"
                );
                $oldPrices->execute([':ogid' => $oldGlobalId]);
                $chkDst = $tx->prepare('SELECT id FROM daily_prices WHERE global_asset_id = :ngid AND price_date = :dt LIMIT 1');
                $insDst = $tx->prepare(
                    'INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source)
                     VALUES (:ngid, :dt, :price, :ccy, :src)'
                );
                foreach ($oldPrices->fetchAll() ?: [] as $op) {
                    $chkDst->execute([':ngid' => $newGlobalId, ':dt' => (string) $op['price_date']]);
                    if ($chkDst->fetchColumn() === false) {
                        $insDst->execute([
                            ':ngid'  => $newGlobalId,
                            ':dt'    => (string) $op['price_date'],
                            ':price' => (string) $op['close_price'],
                            ':ccy'   => (string) $op['currency'],
                            ':src'   => (string) $op['source'],
                        ]);
                    }
                }
            }
        } elseif ($oldGlobalId !== null) {
            if ($rawYahoo !== '') {
                $tx->prepare('UPDATE global_assets SET isin = :isin, yahoo_symbol = :ysym, is_active = 1 WHERE id = :gid')
                    ->execute([':isin' => $rawIsin, ':ysym' => mb_substr($rawYahoo, 0, 32), ':gid' => $oldGlobalId]);
            } else {
                $tx->prepare('UPDATE global_assets SET isin = :isin, is_active = 1 WHERE id = :gid')
                    ->execute([':isin' => $rawIsin, ':gid' => $oldGlobalId]);
            }
            $newGlobalId = $oldGlobalId;
        } else {
            $tx->prepare(
                "INSERT INTO global_assets (isin, yahoo_symbol, name, asset_type, currency, is_active)
                 VALUES (:isin, :ysym, :name, :atype, :ccy, 1)"
            )->execute([
                ':isin'  => $rawIsin,
                ':ysym'  => $rawYahoo !== '' ? mb_substr($rawYahoo, 0, 32) : null,
                ':name'  => (string) $asset['name'],
                ':atype' => (string) ($asset['asset_type'] ?? 'FUND'),
                ':ccy'   => (string) ($asset['currency'] ?? 'SEK'),
            ]);
            $newGlobalId = (int) $tx->lastInsertId();
        }

        // Uppdatera family_assets
        $hasPriceSym = CorporateActionEngine::hasColumn($tx, 'family_assets', 'price_symbol');
        if ($hasPriceSym && $rawYahoo !== '') {
            $tx->prepare(
                'UPDATE family_assets SET isin = :isin, global_asset_id = :gid, price_symbol = :psym WHERE id = :id AND family_id = :fid'
            )->execute([
                ':isin' => $rawIsin,
                ':gid'  => $newGlobalId,
                ':psym' => mb_substr($rawYahoo, 0, 64),
                ':id'   => $familyAssetId,
                ':fid'  => $familyId,
            ]);
        } else {
            $tx->prepare(
                'UPDATE family_assets SET isin = :isin, global_asset_id = :gid WHERE id = :id AND family_id = :fid'
            )->execute([
                ':isin' => $rawIsin,
                ':gid'  => $newGlobalId,
                ':id'   => $familyAssetId,
                ':fid'  => $familyId,
            ]);
        }
    });

    Auth::auditLog(
        $familyId,
        $ctx->userId,
        $ctx->actorRole(),
        'PENSION_FUND_ISIN_UPDATED',
        'family_asset',
        (string) $familyAssetId,
        ['isin' => $rawIsin, 'yahoo_symbol' => $rawYahoo !== '' ? $rawYahoo : null, 'global_asset_id' => $newGlobalId]
    );

    Response::ok([
        'family_asset_id' => $familyAssetId,
        'global_asset_id' => $newGlobalId,
        'isin'            => $rawIsin,
        'yahoo_symbol'    => $rawYahoo !== '' ? $rawYahoo : null,
    ]);
} catch (\Throwable $e) {
    Response::handleException($e);
}
