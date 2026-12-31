<?php

declare(strict_types=1);

/**
 * Min Ekonomi — CLI-diagnostik för dagliga hopp i utvecklingsgrafen (/investments)
 *
 * Exempel:
 *   php scripts/diagnose_graph_jumps.php --family=1 --pension=only --threshold=4.0 --limit=10
 *   php scripts/diagnose_graph_jumps.php --family=1 --masked=8575 --threshold=4.0 --limit=15
 *   php scripts/diagnose_graph_jumps.php --family=1 --account-id=44 --limit=15
 */

if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST'])) {
    http_response_code(403);
    exit('Endast CLI-körning tillåten.');
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PortfolioOverviewService;

$opts = getopt('', ['family::', 'pension::', 'account::', 'account-id::', 'masked::', 'user::', 'threshold::', 'limit::']);
$familyId = isset($opts['family']) && ctype_digit((string) $opts['family']) ? (int) $opts['family'] : 1;
$pensionMode = AccountVisibilityService::normalizePensionMode((string) ($opts['pension'] ?? 'exclude'));
$rawAccountArg = $opts['account-id'] ?? $opts['account'] ?? null;
$accountId = $rawAccountArg !== null && ctype_digit((string) $rawAccountArg) && (int) $rawAccountArg > 0
    ? (int) $rawAccountArg
    : null;
$maskedSuffix = isset($opts['masked']) ? trim((string) $opts['masked']) : '';
$userId = isset($opts['user']) && ctype_digit((string) $opts['user']) && (int) $opts['user'] > 0
    ? (int) $opts['user']
    : null;
$threshold = isset($opts['threshold']) && is_numeric($opts['threshold']) ? max(0.1, (float) $opts['threshold']) : 4.0;
$limit = isset($opts['limit']) && ctype_digit((string) $opts['limit']) ? max(1, min(50, (int) $opts['limit'])) : 10;

$pdo = Database::connection();

if ($accountId === null && $maskedSuffix !== '') {
    $mStmt = $pdo->prepare(
        'SELECT id, account_category FROM accounts WHERE family_id = :fid AND account_number_masked LIKE :suf ORDER BY id ASC LIMIT 1'
    );
    $mStmt->execute([':fid' => $familyId, ':suf' => '%' . $maskedSuffix]);
    $mRow = $mStmt->fetch();
    if (is_array($mRow)) {
        $accountId = (int) $mRow['id'];
        if (strtoupper((string) ($mRow['account_category'] ?? '')) === 'PENSION' && $pensionMode === 'exclude') {
            $pensionMode = 'include';
        }
    }
}

if ($userId === null) {
    $uStmt = $pdo->prepare(
        "SELECT user_id FROM family_members WHERE family_id = :fid ORDER BY CASE role WHEN 'FAMILY_ADMIN' THEN 0 ELSE 1 END, user_id ASC LIMIT 1"
    );
    $uStmt->execute([':fid' => $familyId]);
    $foundUid = $uStmt->fetchColumn();
    $userId = $foundUid !== false ? (int) $foundUid : null;
}

$visibility = new AccountVisibilityService($pdo);
$visibleIds = $visibility->getVisibleAccountIds($familyId, $userId, $pensionMode, false);
if ($accountId !== null) {
    $visibleIds = in_array($accountId, $visibleIds, true) ? [$accountId] : [];
}

if ($visibleIds === []) {
    $errStream = defined('STDERR') ? STDERR : fopen('php://stderr', 'wb');
    if (is_resource($errStream)) {
        fwrite($errStream, "[diagnose_graph_jumps] Inga synliga konton för family_id={$familyId}, pension_mode={$pensionMode}\n");
    }
    exit(1);
}

$overviewSvc = new PortfolioOverviewService($pdo);
$overview = $overviewSvc->getOverview($familyId, $accountId, false, null, $userId, $pensionMode, null, 'ALL');
$full = $overview['performance_series']['full_series'] ?? [];
$labels = $full['labels'] ?? [];
$portPct = $full['portfolio_pct'] ?? [];

if (count($labels) < 2) {
    echo sprintf("[%s] Färre än 2 datapunkter i serien (family_id=%d, pension_mode=%s).\n", date('Y-m-d H:i:s'), $familyId, $pensionMode);
    exit(0);
}

$engine = new CorporateActionEngine($pdo);
$calc = $engine->recalculateForFamily($familyId, false, null);
$cashTimeline = $calc['account_cash_timeline'] ?? [];
$extCfTimeline = $calc['account_ext_cf_timeline'] ?? [];
$intCfTimeline = $calc['account_int_cf_timeline'] ?? [];
$secTfEvents = $calc['account_sec_transfer_events'] ?? [];

$ph = implode(',', array_fill(0, count($visibleIds), '?'));
$snapStmt = $pdo->prepare(
    "SELECT account_id, snapshot_date, total_market_value_sek
     FROM investment_performance_snapshots
     WHERE family_id = ? AND account_id IN ({$ph})
     ORDER BY snapshot_date ASC, id ASC"
);
$snapStmt->execute(array_merge([$familyId], $visibleIds));
$mvByAccDate = [];
foreach ($snapStmt->fetchAll() ?: [] as $r) {
    $mvByAccDate[(int) $r['account_id']][(string) $r['snapshot_date']] = DecimalMath::normalize((string) $r['total_market_value_sek'], 2);
}

$resolveValOnDate = static function (string $targetDate) use ($visibleIds, $mvByAccDate, $cashTimeline): array {
    $mv = '0.00';
    $cash = '0.00';
    foreach ($visibleIds as $aid) {
        $lastMv = '0.00';
        foreach ($mvByAccDate[$aid] ?? [] as $dt => $val) {
            if ($dt <= $targetDate) {
                $lastMv = $val;
            } else {
                break;
            }
        }
        $lastCash = '0.00';
        foreach ($cashTimeline[$aid] ?? [] as $dt => $bal) {
            if ($dt <= $targetDate) {
                $lastCash = $bal;
            } else {
                break;
            }
        }
        $mv = DecimalMath::add($mv, $lastMv, 2);
        $cash = DecimalMath::add($cash, $lastCash, 2);
    }
    return [
        'mv'    => $mv,
        'cash'  => $cash,
        'total' => DecimalMath::add($mv, $cash, 2),
    ];
};

$jumps = [];
for ($i = 1, $n = count($labels); $i < $n; $i++) {
    $prevIdx = 100.0 + (float) ($portPct[$i - 1] ?? 0.0);
    $curIdx = 100.0 + (float) ($portPct[$i] ?? 0.0);
    if ($prevIdx <= 0.0) {
        continue;
    }
    $dailyPct = (($curIdx / $prevIdx) - 1.0) * 100.0;
    if (abs($dailyPct) > $threshold) {
        $prevDate = (string) $labels[$i - 1];
        $curDate = (string) $labels[$i];
        $vPrev = $resolveValOnDate($prevDate);
        $vCur = $resolveValOnDate($curDate);
        $extCf = '0.00';
        $intCf = '0.00';
        $secCount = 0;
        foreach ($visibleIds as $aid) {
            $extCf = DecimalMath::add($extCf, (string) ($extCfTimeline[$aid][$curDate] ?? '0.00'), 2);
            $intCf = DecimalMath::add($intCf, (string) ($intCfTimeline[$aid][$curDate] ?? '0.00'), 2);
            $secCount += count($secTfEvents[$aid][$curDate] ?? []);
        }
        $jumps[] = [
            'date'      => $curDate,
            'prev_date' => $prevDate,
            'daily_pct' => $dailyPct,
            'cum_pct'   => (float) ($portPct[$i] ?? 0.0),
            'v_prev'    => $vPrev,
            'v_cur'     => $vCur,
            'ext_cf'    => $extCf,
            'int_cf'    => $intCf,
            'sec_count' => $secCount,
        ];
    }
}

usort($jumps, static fn (array $a, array $b): int => abs($b['daily_pct']) <=> abs($a['daily_pct']));
$topJumps = array_slice($jumps, 0, $limit);

echo sprintf(
    "[%s] Diagnostik family_id=%d, pension_mode=%s, account_id=%s, konton=[%s], punkter=%d, hopp > %.1f%%: %d\n",
    date('Y-m-d H:i:s'),
    $familyId,
    $pensionMode,
    $accountId !== null ? (string) $accountId : 'ALL',
    implode(',', $visibleIds),
    count($labels),
    $threshold,
    count($jumps)
);

if ($topJumps === []) {
    echo "Inga dagliga hopp över tröskelvärdet hittades.\n";
    exit(0);
}

$txStmt = $pdo->prepare(
    "SELECT it.transaction_date, it.account_id, a.display_name AS account_name, fa.name AS asset_name, fa.ticker, fa.global_asset_id,
            it.broker_type_raw, it.canonical_behavior_code, it.quantity, it.price_native,
            it.amount_sek, it.fx_rate, it.currency
     FROM investment_transactions it
     LEFT JOIN accounts a ON a.id = it.account_id
     LEFT JOIN family_assets fa ON fa.id = it.family_asset_id
     WHERE it.family_id = ? AND it.is_quarantined = 0
       AND it.transaction_date >= ? AND it.transaction_date <= ?
       AND it.account_id IN ({$ph})
     ORDER BY it.transaction_date ASC, it.account_id ASC, it.intra_day_seq ASC, it.id ASC"
);

// Förladda alla transaktioner & kurser för enkel per-innehav market_value_sek-diff (t-1 -> t)
$allTxStmt = $pdo->prepare(
    "SELECT it.account_id, it.family_asset_id, it.transaction_date, it.canonical_behavior_code,
            it.quantity, it.amount_sek, it.fx_rate, it.currency,
            fa.name AS asset_name, fa.ticker, fa.global_asset_id, fa.parent_asset_id, fa.status
     FROM investment_transactions it
     LEFT JOIN family_assets fa ON fa.id = it.family_asset_id
     WHERE it.family_id = ? AND it.is_quarantined = 0 AND it.account_id IN ({$ph})
     ORDER BY it.transaction_date ASC, it.intra_day_seq ASC, it.id ASC"
);
$allTxStmt->execute(array_merge([$familyId], $visibleIds));
$allVisibleTxs = $allTxStmt->fetchAll() ?: [];

$gidsStmt = $pdo->prepare(
    'SELECT DISTINCT global_asset_id, name, ticker, currency FROM family_assets WHERE family_id = :fid AND global_asset_id IS NOT NULL'
);
$gidsStmt->execute([':fid' => $familyId]);
$globalMeta = [];
foreach ($gidsStmt->fetchAll() ?: [] as $gm) {
    $globalMeta[(int) $gm['global_asset_id']] = $gm;
}

$computeHoldingsSnapshot = static function (string $asOfDate) use ($pdo, $allVisibleTxs): array {
    $state = [];
    foreach ($allVisibleTxs as $t) {
        if ((string) $t['transaction_date'] > $asOfDate) {
            break;
        }
        $aid = (int) ($t['family_asset_id'] ?? 0);
        if ($aid <= 0) {
            continue;
        }
        $rid = !empty($t['parent_asset_id']) ? (int) $t['parent_asset_id'] : $aid;
        if (!isset($state[$rid])) {
            $state[$rid] = [
                'name'   => (string) ($t['asset_name'] ?? ('#' . $rid)),
                'ticker' => (string) ($t['ticker'] ?? ''),
                'gid'    => !empty($t['global_asset_id']) ? (int) $t['global_asset_id'] : null,
                'status' => strtoupper((string) ($t['status'] ?? 'ACTIVE')),
                'qty'    => '0.000000',
                'cost'   => '0.00',
            ];
        }
        $code = strtoupper((string) ($t['canonical_behavior_code'] ?? ''));
        $qty = DecimalMath::normalize((string) ($t['quantity'] ?? '0'), 6);
        $amt = DecimalMath::abs(DecimalMath::normalize((string) ($t['amount_sek'] ?? '0'), 2), 2);
        if (in_array($code, ['BUY', 'TRADE_BUY', 'SECURITY_QTY_ADJUST', 'SECURITY_TRANSFER', 'SECURITY_TRANSFER_IN', 'SECURITY_TRANSFER_OUT', 'SPLIT', 'REVERSE_SPLIT', 'SPLIT_ISIN_CHANGE', 'INTERNAL_TRANSFER'], true)) {
            $state[$rid]['qty'] = DecimalMath::add($state[$rid]['qty'], $qty, 6);
            $state[$rid]['cost'] = DecimalMath::add($state[$rid]['cost'], $amt, 2);
        } elseif (in_array($code, ['SELL', 'TRADE_SELL', 'REDEMPTION', 'REDEMPTION_EXPIRATION'], true)) {
            $next = DecimalMath::sub($state[$rid]['qty'], DecimalMath::abs($qty, 6), 6);
            $state[$rid]['qty'] = DecimalMath::compare($next, '0.000001', 6) > 0 ? $next : '0.000000';
            if ($state[$rid]['qty'] === '0.000000') {
                $state[$rid]['cost'] = '0.00';
            }
        }
    }

    $out = [];
    foreach ($state as $rid => $st) {
        if (DecimalMath::compare($st['qty'], '0.000001', 6) <= 0 || $st['status'] === 'DELISTED_FROZEN') {
            continue;
        }
        $mv = $st['cost'];
        $source = 'COST_BASIS';
        if ($st['gid'] !== null) {
            $ps = $pdo->prepare(
                "SELECT close_price, currency, price_date FROM daily_prices WHERE global_asset_id = :gid AND price_date <= :dt AND (close_price + 0) > 0 ORDER BY price_date DESC LIMIT 1"
            );
            $ps->execute([':gid' => $st['gid'], ':dt' => $asOfDate]);
            $pr = $ps->fetch();
            if (is_array($pr)) {
                $ccy = strtoupper((string) ($pr['currency'] ?? 'SEK'));
                $fx = '1.000000';
                if ($ccy !== 'SEK') {
                    $fs = $pdo->prepare(
                        "SELECT rate FROM fx_rates WHERE base_currency = :c AND quote_currency = 'SEK' AND rate_date <= :dt ORDER BY rate_date DESC LIMIT 1"
                    );
                    $fs->execute([':c' => $ccy, ':dt' => $asOfDate]);
                    $fr = $fs->fetchColumn();
                    if ($fr !== false && DecimalMath::compare((string) $fr, '0', 6) > 0) {
                        $fx = DecimalMath::normalize((string) $fr, 6);
                    }
                }
                $mv = DecimalMath::mul(DecimalMath::mul($st['qty'], (string) $pr['close_price'], 6), $fx, 2);
                $source = 'DAILY_PRICE(' . $pr['price_date'] . ')';
            } else {
                $source = 'NO_PRIOR_DAILY_PRICE';
            }
        }
        $out[$rid] = [
            'name'   => $st['name'],
            'ticker' => $st['ticker'],
            'qty'    => $st['qty'],
            'mv'     => $mv,
            'source' => $source,
        ];
    }
    return $out;
};

foreach ($topJumps as $idx => $j) {
    echo str_repeat('-', 96) . "\n";
    echo sprintf(
        "#%d %s (jmf %s) | Daglig: %+.2f%% | Ack: %+.2f%%\n",
        $idx + 1,
        $j['date'],
        $j['prev_date'],
        $j['daily_pct'],
        $j['cum_pct']
    );
    echo sprintf(
        "   V_{t-1}: %s kr (innehav %s + kassa %s) -> V_t: %s kr (innehav %s + kassa %s)\n",
        $j['v_prev']['total'],
        $j['v_prev']['mv'],
        $j['v_prev']['cash'],
        $j['v_cur']['total'],
        $j['v_cur']['mv'],
        $j['v_cur']['cash']
    );
    echo sprintf(
        "   CF_t: ext=%s kr, int=%s kr, värdepappersflyttar=%d st\n",
        $j['ext_cf'],
        $j['int_cf'],
        $j['sec_count']
    );

    // Per-innehav market_value_sek-diff & värderingskälla (t-1 -> t)
    $hPrev = $computeHoldingsSnapshot($j['prev_date']);
    $hCur = $computeHoldingsSnapshot($j['date']);
    $hKeys = array_unique(array_merge(array_keys($hPrev), array_keys($hCur)));
    $hDiffs = [];
    foreach ($hKeys as $hk) {
        $pm = $hPrev[$hk]['mv'] ?? '0.00';
        $cm = $hCur[$hk]['mv'] ?? '0.00';
        $diff = DecimalMath::sub($cm, $pm, 2);
        $psrc = $hPrev[$hk]['source'] ?? 'NONE';
        $csrc = $hCur[$hk]['source'] ?? 'NONE';
        if (abs((float) $diff) >= 1.0 || $psrc !== $csrc) {
            $label = $hCur[$hk]['ticker'] ?? $hPrev[$hk]['ticker'] ?? '';
            $name = $hCur[$hk]['name'] ?? $hPrev[$hk]['name'] ?? ('#' . $hk);
            $hDiffs[] = sprintf(
                '     ~ %s%s: %s -> %s kr (diff %s kr) [%s -> %s]',
                $name,
                $label !== '' ? " ({$label})" : '',
                $pm,
                $cm,
                $diff,
                $psrc,
                $csrc
            );
        }
    }
    if ($hDiffs !== []) {
        echo "   Innehavsdifferenser (t-1 -> t):\n" . implode("\n", $hDiffs) . "\n";
    }

    $winStart = date('Y-m-d', strtotime($j['date'] . ' -2 days'));
    $winEnd = date('Y-m-d', strtotime($j['date'] . ' +2 days'));
    $txStmt->execute(array_merge([$familyId, $winStart, $winEnd], $visibleIds));
    $dayTxs = $txStmt->fetchAll() ?: [];
    if ($dayTxs !== []) {
        echo "   Transaktioner (t ± 2 dagar: {$winStart}..{$winEnd}):\n";
        foreach ($dayTxs as $t) {
            $mark = ((string) $t['transaction_date'] === $j['date']) ? ' [*]' : '';
            echo sprintf(
                "     - %s%s [%s] %s | %s (%s) | qty=%s | px=%s | amt=%s SEK | fx=%s %s\n",
                (string) $t['transaction_date'],
                $mark,
                (string) ($t['account_name'] ?? ('#' . $t['account_id'])),
                (string) ($t['asset_name'] ?? '—'),
                (string) $t['broker_type_raw'],
                (string) $t['canonical_behavior_code'],
                (string) $t['quantity'],
                (string) ($t['price_native'] ?? '—'),
                (string) $t['amount_sek'],
                (string) ($t['fx_rate'] ?? '1.000000'),
                (string) ($t['currency'] ?? 'SEK')
            );
        }
    } else {
        echo "   Transaktioner (t ± 2 dagar): (inga)\n";
    }

    if ($globalMeta !== []) {
        $gIds = array_keys($globalMeta);
        $gPh = implode(',', array_fill(0, count($gIds), '?'));
        $pStmt = $pdo->prepare(
            "SELECT global_asset_id, price_date, close_price, currency
             FROM daily_prices
             WHERE global_asset_id IN ({$gPh}) AND price_date IN (?, ?) AND (close_price + 0) > 0"
        );
        $pStmt->execute(array_merge($gIds, [$j['prev_date'], $j['date']]));
        $pMap = [];
        foreach ($pStmt->fetchAll() ?: [] as $pr) {
            $pMap[(int) $pr['global_asset_id']][(string) $pr['price_date']] = $pr;
        }
        $bigMoves = [];
        foreach ($pMap as $gid => $datesMap) {
            if (!isset($datesMap[$j['date']])) {
                continue;
            }
            $curP = (float) $datesMap[$j['date']]['close_price'];
            $prevP = isset($datesMap[$j['prev_date']]) ? (float) $datesMap[$j['prev_date']]['close_price'] : null;
            if ($prevP === null) {
                $bigMoves[] = sprintf('     * %s: FÖRSTA KURS %s %s', (string) ($globalMeta[$gid]['ticker'] ?: $globalMeta[$gid]['name']), $datesMap[$j['date']]['close_price'], $datesMap[$j['date']]['currency']);
            } elseif ($prevP > 0.0) {
                $chg = (($curP / $prevP) - 1.0) * 100.0;
                if (abs($chg) > 4.0) {
                    $bigMoves[] = sprintf('     * %s: %+.2f%% (%s -> %s %s)', (string) ($globalMeta[$gid]['ticker'] ?: $globalMeta[$gid]['name']), $chg, $datesMap[$j['prev_date']]['close_price'], $datesMap[$j['date']]['close_price'], $datesMap[$j['date']]['currency']);
                }
            }
        }
        if ($bigMoves !== []) {
            echo "   Större kursrörelser (>4% / ny kurs):\n" . implode("\n", $bigMoves) . "\n";
        }
    }

    $fxStmt = $pdo->prepare(
        "SELECT base_currency, rate_date, rate FROM fx_rates WHERE quote_currency = 'SEK' AND rate_date IN (:d1, :d2)"
    );
    $fxStmt->execute([':d1' => $j['prev_date'], ':d2' => $j['date']]);
    $fxMap = [];
    foreach ($fxStmt->fetchAll() ?: [] as $fr) {
        $fxMap[(string) $fr['base_currency']][(string) $fr['rate_date']] = (float) $fr['rate'];
    }
    $fxMoves = [];
    foreach ($fxMap as $ccy => $dMap) {
        if (isset($dMap[$j['prev_date']], $dMap[$j['date']]) && $dMap[$j['prev_date']] > 0.0) {
            $chg = (($dMap[$j['date']] / $dMap[$j['prev_date']]) - 1.0) * 100.0;
            if (abs($chg) > 2.0) {
                $fxMoves[] = sprintf('     * %s/SEK: %+.2f%% (%.4f -> %.4f)', $ccy, $chg, $dMap[$j['prev_date']], $dMap[$j['date']]);
            }
        }
    }
    if ($fxMoves !== []) {
        echo "   Större FX-rörelser (>2%):\n" . implode("\n", $fxMoves) . "\n";
    }
}
echo str_repeat('-', 96) . "\n";
