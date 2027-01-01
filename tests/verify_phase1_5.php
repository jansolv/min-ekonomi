<?php

declare(strict_types=1);

/**
 * Verifieringstest för Fas 1.5 (Min Ekonomi v1.0.0):
 *   1. DashboardAnalyticsService (bcmath KPI:er, extraordinary toggle, real_estate toggle,
 *      budget_version current/initial, 3-nivåers drill-down & noll dubbelräkning på INVESTMENT)
 *   2. ChatContextBuilder (kompletta nyckeltal, 0 läckta kontonummer/personnummer/råa transaktioner)
 *   3. ChatService & MindStudioClient::financeChat (8-meddelandens historikfönster, AES-256-GCM
 *      kryptering i chat_messages, sanitisering av ogiltiga diagram, FINANCE_CHAT kostnadslogg
 *      & strikt tenant-isolering mellan familjer)
 *   4. AiUsageService (RBAC: FAMILY_ADMIN ser familjens total, FAMILY_MEMBER ser enbart sin egen)
 *
 * Körs med: php -d extension=pdo_sqlite tests/verify_phase1_5.php
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\AiUsageService;
use MinEkonomi\Services\AI\ChatContextBuilder;
use MinEkonomi\Services\AI\ChatService;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Dashboard\DashboardAnalyticsService;
use MinEkonomi\Services\Transactions\TransactionService;

$passed = 0;
$failed = 0;

$assert = static function (bool $cond, string $label) use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "[OK]   {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
};

Config::loadArray([
    'app'      => ['timezone' => 'Europe/Stockholm'],
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS'          => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY'          => 'base64:' . base64_encode(random_bytes(32)),
    ],
    'mindstudio' => [
        'api_base_url'          => 'https://api.mindstudio.ai/developer/v2',
        'api_key'               => 'test-key',
        'app_id'                => 'test-app',
        'chat_workflow'         => 'finance_chat',
        'workflows'             => ['finance_chat' => 'finance_chat'],
        'timeout_seconds'       => 30,
        'fallback_usd_sek_rate' => 10.50,
    ],
]);

$pdo = createPhase15TestDb();
Database::setConnection($pdo);
$crypto = new CryptoService();

// Seeda 2 familjer och 3 användare
$pdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'Familjen Alpha', 'alpha'), (2, 'Familjen Beta', 'beta')");
$pdo->exec("INSERT INTO users (id, email, display_name) VALUES
    (1, 'admin1@alpha.local', 'Alpha Admin'),
    (2, 'member1@alpha.local', 'Alpha Medlem'),
    (3, 'admin2@beta.local', 'Beta Admin')");
$pdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate) VALUES ('USD', 'SEK', '2026-12-25', '10.500000')");

$adminCtx = new TenantContext(1, 'admin1@alpha.local', 'Alpha Admin', false, 1, 'Familjen Alpha', 'FAMILY_ADMIN', 120, 'csrf-1');
$memberCtx = new TenantContext(2, 'member1@alpha.local', 'Alpha Medlem', false, 1, 'Familjen Alpha', 'FAMILY_MEMBER', 120, 'csrf-2');
$otherFamilyCtx = new TenantContext(3, 'admin2@beta.local', 'Beta Admin', false, 2, 'Familjen Beta', 'FAMILY_ADMIN', 120, 'csrf-3');

// Kategorier & budgetversioner (v1 = initial, v2 = reviderad från juli)
$pdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type, color_hex, sort_order) VALUES
    (1, 1, 'Inkomster', 'INCOME', '#059669', 1),
    (2, 1, 'Boende', 'EXPENSE', '#0F766E', 2),
    (3, 1, 'Sparande', 'SAVING', '#2563EB', 3)");
$pdo->exec("INSERT INTO categories (id, family_id, category_group_id, name) VALUES
    (1, 1, 1, 'Lön'),
    (2, 1, 2, 'Mat'),
    (3, 1, 3, 'Månadssparande')");
$pdo->exec("INSERT INTO budget_versions (id, family_id, budget_year, version_no, effective_from_month, label) VALUES
    (1, 1, 2026, 1, 1, 'Ursprungsbudget 2026'),
    (2, 1, 2026, 2, 7, 'Reviderad jul 2026')");

// Budget: Lön 50 000/mån, Mat 6 000/mån (v1) -> 7 000/mån (v2 från juli), Sparande 10 000/mån
for ($m = 1; $m <= 12; $m++) {
    $pdo->prepare("INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES (1, 1, 1, ?, '50000.00')")->execute([$m]);
    $pdo->prepare("INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES (1, 1, 2, ?, '6000.00')")->execute([$m]);
    $pdo->prepare("INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES (1, 1, 3, ?, '10000.00')")->execute([$m]);
    if ($m >= 7) {
        $pdo->prepare("INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES (1, 2, 2, ?, '7000.00')")->execute([$m]);
    }
}

// Konton (inkl. krypterat kontonummer för PII-läckagetest & INVESTMENT-konto med både gammalt snapshot + importerad portfölj)
$encAcct = $crypto->encryptAccountNumber(1, '9159-123.456-4');
$pdo->prepare("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_enc, account_number_masked, opening_balance_sek, include_in_net_worth, is_active) VALUES
    (1, 1, 'LIQUID_BANK', 'Skandiabanken', 'Allkonto', ?, '****-4', '0.00', 1, 1),
    (2, 1, 'CREDIT_CARD', 'Skandiabanken', 'Kreditkort', NULL, '****9912', '0.00', 1, 1),
    (3, 1, 'INVESTMENT', 'Avanza', 'Avanza ISK', NULL, '****8575', '0.00', 1, 1),
    (4, 1, 'LIABILITY', 'SBAB', 'Bolån Villa', NULL, '****1001', '0.00', 1, 1),
    (5, 1, 'MANUAL_ASSET', 'Privat', 'Villa Värde', NULL, NULL, '0.00', 1, 1)")->execute([$encAcct]);

$pdo->exec("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source) VALUES
    (1, 1, '2026-12-20', '100000.00', 'MANUAL'),
    (1, 2, '2026-12-20', '-15000.00', 'MANUAL'),
    (1, 3, '2026-01-15', '999999.00', 'MANUAL'),
    (1, 4, '2026-12-20', '-2000000.00', 'MANUAL'),
    (1, 5, '2026-12-20', '3500000.00', 'MANUAL')");

// Importerad Avanza-position + transaktion (ska överskugga manuellt snapshot 999 999 kr på konto 3!)
$pdo->exec("INSERT INTO family_assets (id, family_id, isin, ticker, name, asset_type, currency, is_active) VALUES
    (1, 1, 'SE0000108656', 'ERIC-B', 'Ericsson B', 'STOCK', 'SEK', 1)");
$pdo->exec("INSERT INTO position_snapshots (family_id, account_id, family_asset_id, snapshot_date, quantity, avg_cost_sek, market_price_native, market_value_sek) VALUES
    (1, 3, 1, '2026-12-20', '100.000000', '80.000000', '100.000000', '10000.00')");

// Banktransaktioner i mars 2026 (inkl. en extraordinär och en med känsligt personnummer i texten)
$pdo->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, category_id, is_extraordinary, is_internal_transfer, review_status, categorization_source, row_hash) VALUES
    (1, 1, 1, '2026-03-25', 'Lön mars', '52000.00', 1, 0, 0, 'APPROVED', 'MANUAL', 'h1'),
    (2, 1, 1, '2026-03-10', 'ICA Maxi 19850101-1234', '-5500.00', 2, 0, 0, 'APPROVED', 'AUTO_RULE', 'h2'),
    (3, 1, 1, '2026-03-15', 'Extraordinär fest', '-4000.00', 2, 1, 0, 'APPROVED', 'MANUAL', 'h3'),
    (4, 1, 1, '2026-03-26', 'Sparande Avanza', '-10000.00', 3, 0, 0, 'APPROVED', 'AUTO_RULE', 'h4')");

// -----------------------------------------------------------------------------
// 1. DashboardAnalyticsService (bcmath, toggles, drill-down, 0 dubbelräkning)
// -----------------------------------------------------------------------------
$dashSvc = new DashboardAnalyticsService($pdo);

$ovExcl = $dashSvc->getOverview(1, [
    'year'                  => 2026,
    'period_mode'           => 'MONTH',
    'month'                 => 3,
    'as_of_month'           => 3,
    'include_extraordinary' => 0,
    'include_real_estate'   => 1,
    'budget_version'        => 'current',
]);

$assert($ovExcl['kpis']['income']['actual_sek'] === '52000.00', 'Dashboard KPI Inkomster = 52 000,00 kr');
$assert($ovExcl['kpis']['expenses']['actual_sek'] === '5500.00', 'Dashboard KPI Utgifter exkl. extraordinära = 5 500,00 kr');
$assert($ovExcl['kpis']['net_worth']['available_liquidity_sek'] === '85000.00', 'Dashboard Disponibel likviditet = 100 000 - 15 000 = 85 000,00 kr');
$assert(
    $ovExcl['kpis']['net_worth']['investments_sek'] === '10000.00',
    'Ingen dubbelräkning på INVESTMENT-konto: importerad portfölj (10 000 kr) överskuggar manuellt snapshot (999 999 kr)'
);
$assert(
    $ovExcl['kpis']['net_worth']['net_worth_sek'] === '1595000.00',
    'Dashboard Nettoförmögenhet inkl. fastigheter/bolån = 85k + 10k + 3 500k - 2 000k = 1 595 000 kr'
);

$ovIncl = $dashSvc->getOverview(1, [
    'year'                  => 2026,
    'period_mode'           => 'MONTH',
    'month'                 => 3,
    'as_of_month'           => 3,
    'include_extraordinary' => 1,
    'include_real_estate'   => 0,
    'budget_version'        => 'initial',
]);
$assert($ovIncl['kpis']['expenses']['actual_sek'] === '9500.00', 'Dashboard KPI Utgifter inkl. extraordinära = 9 500,00 kr');
$assert($ovIncl['kpis']['net_worth']['net_worth_sek'] === '95000.00', 'Dashboard Nettoförmögenhet exkl. fastigheter/bolån = 95 000,00 kr');

// Kontrollera budget_version current vs initial (Mat juli-dec: v1=6000, v2=7000 -> diff 6000 kr)
$matGroupCur = array_values(array_filter($ovExcl['budget_groups'], static fn (array $g): bool => $g['group_id'] === 2))[0];
$matGroupIni = array_values(array_filter($ovIncl['budget_groups'], static fn (array $g): bool => $g['group_id'] === 2))[0];
$assert(
    $matGroupCur['budget_full_year'] === '78000.00' && $matGroupIni['budget_full_year'] === '72000.00',
    'Dashboard skiljer korrekt mellan aktuell budget (v2: 78 000 kr) och ursprunglig (v1: 72 000 kr)'
);

// Nivå 3 Drill-down via TransactionService
$txSvc = new TransactionService($pdo);
$drillRes = $txSvc->listTransactions(1, [
    'year'                  => '2026',
    'month'                 => '3',
    'category_id'           => '2',
    'include_extraordinary' => '0',
]);
$assert(
    count($drillRes['transactions']) === 1 && (int) $drillRes['transactions'][0]['id'] === 2,
    'Nivå 3 Drill-down filtrerade exakt på year=2026, month=3, category_id=2, include_extraordinary=0'
);

// -----------------------------------------------------------------------------
// 2. ChatContextBuilder (kompletta nyckeltal, 0 PII-läckage)
// -----------------------------------------------------------------------------
$ctxBuilder = new ChatContextBuilder($pdo);
$builtCtx = $ctxBuilder->build(1, ['year' => 2026, 'as_of_month' => 3]);
$builtJson = json_encode($builtCtx, JSON_UNESCAPED_UNICODE);

$assert(
    is_string($builtJson)
    && !str_contains($builtJson, '9159-123.456-4')
    && !str_contains($builtJson, '19850101-1234')
    && !str_contains($builtJson, 'ICA Maxi')
    && str_contains($builtJson, 'Ericsson B')
    && str_contains($builtJson, '****-4'),
    'ChatContextBuilder inkluderade aggregat + toppinnehav utan kontonummer, personnummer eller råa transaktionsrader'
);

// -----------------------------------------------------------------------------
// 3. ChatService + MindStudioClient::financeChat (historikfönster, kryptering,
//    diagramsanitisering, kostnadslogg & tenant-isolering)
// -----------------------------------------------------------------------------
$capturedHistoryLengths = [];
$mockChatClient = new MindStudioClient($pdo, static function (string $path, array $payload) use (&$capturedHistoryLengths): array {
    $hist = json_decode((string) ($payload['variables']['history_json'] ?? '[]'), true);
    $capturedHistoryLengths[] = is_array($hist) ? count($hist) : -1;
    return [
        'success'     => true,
        'model'       => 'claude-sonnet-4',
        'billingCost' => '$0.003200',
        'usage'       => ['tokensIn' => 950, 'tokensOut' => 260],
        'result'      => [
            'chat_result' => [
                'answer_markdown'       => 'Här är en **analys** av din budget.',
                'follow_up_suggestions' => ['Visa mer om Mat', 'Hur ser sparkvoten ut?'],
                'charts'                => [
                    [
                        'type'       => 'bar',
                        'title'      => 'Budget vs Utfall',
                        'unit'       => 'SEK',
                        'categories' => ['Lön', 'Mat'],
                        'series'     => [['name' => 'Utfall', 'data' => [52000, 5500]]],
                    ],
                    [
                        // Ogiltig: längd på data matchar ej categories
                        'type'       => 'line',
                        'title'      => 'Trasigt diagram',
                        'unit'       => 'SEK',
                        'categories' => ['Jan', 'Feb'],
                        'series'     => [['name' => 'Fel', 'data' => [100]]],
                    ],
                    [
                        // Ogiltig: donut med negativt värde
                        'type'       => 'donut',
                        'title'      => 'Negativ donut',
                        'unit'       => 'SEK',
                        'categories' => ['A', 'B'],
                        'series'     => [['name' => 'Fel', 'data' => [100, -5]]],
                    ],
                ],
            ],
        ],
    ];
});

$chatSvc = new ChatService($pdo, $crypto, $mockChatClient);

// Skicka 5 turer (= 10 meddelanden) för att verifiera att historikfönstret kapsas till max 8 meddelanden
$lastReply = null;
$sessionId = null;
for ($turn = 1; $turn <= 5; $turn++) {
    $lastReply = $chatSvc->sendMessage($adminCtx, [
        'session_id'   => $sessionId,
        'model_mode'   => 'deep',
        'user_message' => "Hemlig fråga nummer {$turn} om vår budget",
    ]);
    $sessionId = (int) $lastReply['session']['id'];
}

$assert(
    $capturedHistoryLengths === [0, 2, 4, 6, 8],
    'ChatService skickade exakt max 8 föregående meddelanden (fönster: 0, 2, 4, 6, 8)'
);
$assert(
    count($lastReply['assistant_message']['charts'] ?? []) === 1
    && ($lastReply['assistant_message']['charts'][0]['title'] ?? '') === 'Budget vs Utfall',
    'ChatService behöll giltigt diagram och filtrerade bort 2 ogiltiga diagram (längdfel & negativ donut)'
);

// Kontrollera att lagrat innehåll i chat_messages är krypterat (inte klartext)
$rawStored = $pdo->query("SELECT content FROM chat_messages WHERE role = 'USER' LIMIT 1")->fetchColumn();
$assert(
    is_string($rawStored)
    && str_starts_with($rawStored, 'v1:')
    && !str_contains($rawStored, 'Hemlig fråga'),
    'chat_messages.content är AES-256-GCM-krypterad i vila (klartext förekommer inte)'
);

$histAdmin = $chatSvc->listHistory($adminCtx, $sessionId);
$assert(
    count($histAdmin['messages']) === 10
    && str_contains($histAdmin['messages'][0]['content'], 'Hemlig fråga nummer 1'),
    'listHistory() dekrypterade samtliga 10 meddelanden korrekt för ägaren'
);

// Tenant-isolering: Familj 2 ska nekas åtkomst till Familj 1:s session
$blockedOtherTenant = false;
try {
    $chatSvc->listHistory($otherFamilyCtx, $sessionId);
} catch (RuntimeException) {
    $blockedOtherTenant = true;
}
$assert($blockedOtherTenant, 'Tenant-isolering blockerade Familj 2 från att läsa Familj 1:s chatt');

// Skicka även ett anrop från FAMILY_MEMBER (användare 2) för RBAC-kostnadstest
$chatSvc->sendMessage($memberCtx, [
    'model_mode'   => 'fast',
    'user_message' => 'Kort fråga från medlem',
]);

// Verifiera ai_usage_logs för FINANCE_CHAT
$fcUsageCount = (int) $pdo->query("SELECT COUNT(*) FROM ai_usage_logs WHERE workflow_type = 'FINANCE_CHAT' AND family_id = 1")->fetchColumn();
$assert($fcUsageCount === 6, 'ai_usage_logs registrerade samtliga 6 FINANCE_CHAT-anrop');

// -----------------------------------------------------------------------------
// 4. AiUsageService RBAC (FAMILY_ADMIN vs FAMILY_MEMBER)
// -----------------------------------------------------------------------------
$usageSvc = new AiUsageService($pdo);
$adminReport = $usageSvc->getUsageReport($adminCtx, ['months' => 6]);
$memberReport = $usageSvc->getUsageReport($memberCtx, ['months' => 6]);

$assert(
    $adminReport['scope'] === 'FAMILY'
    && (int) $adminReport['kpis']['period_calls'] === 6
    && count($adminReport['by_user']) === 2,
    'AiUsageService: FAMILY_ADMIN ser familjens total (6 anrop, 2 användare)'
);
$assert(
    $memberReport['scope'] === 'SELF'
    && (int) $memberReport['kpis']['period_calls'] === 1
    && count($memberReport['by_user']) === 1,
    'AiUsageService: FAMILY_MEMBER ser enbart sin egen AI-användning (1 anrop)'
);

// -----------------------------------------------------------------------------
// 5. Regressionskontroller v2.9.5: Likviditet & Nettoförmögenhet (Jan–Dec)
//    - Läser total_market_value_sek (ej obefintliga total_value_sek)
//    - Cross-year forward-fill för investment_performance_snapshots & account_balance_snapshots
//    - bank_transactions running_balance_sek + bakåtrekonstruktion från Dec-snapshot
//    - 0 dubbla :param i DashboardAnalyticsService
// -----------------------------------------------------------------------------
$nwPdo = createPhase15TestDb();
$nwPdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'Kurvfamiljen', 'kurva')");
$nwPdo->exec("INSERT INTO users (id, email, display_name) VALUES (1, 'admin@kurva.local', 'Admin')");
$nwPdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, opening_balance_sek, include_in_net_worth, is_active) VALUES
    (10, 1, 'LIQUID_BANK', 'Skandia', 'Allkonto', '0.00', 1, 1),
    (11, 1, 'LIQUID_BANK', 'Skandia', 'Sparkonto', '0.00', 1, 1),
    (12, 1, 'CREDIT_CARD', 'Skandia', 'Kreditkort', '0.00', 1, 1),
    (13, 1, 'INVESTMENT', 'Avanza', 'Avanza ISK', '0.00', 1, 1),
    (14, 1, 'LIABILITY', 'SBAB', 'Bolån', '0.00', 1, 1)");
// Konto 10: endast Dec-snapshot, men har bank_transactions med running_balance_sek i jan/jun
// Konto 11: snapshot jan (50 000) & jul (60 000) -> forward-fill feb-jun och aug-nov
// Konto 12: kreditkort, endast Dec-snapshot (-5 000), köp i apr (-2 000) -> bakåtrekonstruktion jan-mar = -3 000, apr-nov = -5 000
// Konto 14: bolån snapshot dec 2025 (-1 000 000) -> forward-fill hela 2026
$nwPdo->exec("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source) VALUES
    (1, 10, '2026-12-20', '40000.00', 'MANUAL'),
    (1, 11, '2026-01-31', '50000.00', 'MANUAL'),
    (1, 11, '2026-07-31', '60000.00', 'MANUAL'),
    (1, 12, '2026-12-20', '-5000.00', 'MANUAL'),
    (1, 14, '2025-12-30', '-1000000.00', 'MANUAL')");
$nwPdo->exec("INSERT INTO bank_transactions (family_id, account_id, booking_date, description_clean, amount_sek, running_balance_sek, intra_day_seq, row_hash, review_status) VALUES
    (1, 10, '2026-01-25', 'Lön jan', '25000.00', '25000.00', 1, 'nw1', 'APPROVED'),
    (1, 10, '2026-06-25', 'Lön jun', '5000.00', '30000.00', 1, 'nw2', 'APPROVED'),
    (1, 12, '2026-04-10', 'Kortköp', '-2000.00', NULL, 1, 'nw3', 'APPROVED')");
// Portfölj i produktionsschemat (total_market_value_sek) inkl. föregående år (2025-12-30) -> forward-fill i jan–maj & jul–nov
$nwPdo->exec("INSERT INTO investment_performance_snapshots (family_id, account_id, snapshot_date, total_market_value_sek, twr_index) VALUES
    (1, NULL, '2025-12-30', '200000.00', '100.000000'),
    (1, NULL, '2026-06-30', '250000.00', '125.000000'),
    (1, NULL, '2026-12-29', '300000.00', '150.000000')");
$nwPdo->exec("INSERT INTO family_assets (id, family_id, isin, ticker, name, asset_type, currency, is_active) VALUES
    (1, 1, 'SE0000108656', 'ERIC-B', 'Ericsson B', 'STOCK', 'SEK', 1)");
$nwPdo->exec("INSERT INTO position_snapshots (family_id, account_id, family_asset_id, snapshot_date, quantity, avg_cost_sek, market_price_native, market_value_sek) VALUES
    (1, 13, 1, '2026-12-29', '3000.000000', '80.000000', '100.000000', '300000.00')");

$nwDash = new DashboardAnalyticsService($nwPdo);
$nwOv = $nwDash->getOverview(1, ['year' => 2026, 'period_mode' => 'FULL_YEAR', 'as_of_month' => 12, 'end_month' => '2026-12', 'include_real_estate' => 1]);
$nwS = $nwOv['charts']['net_worth_series'];

$assert(
    count($nwS['labels']) === 12
    && $nwS['investments'][0] === 200000.0
    && $nwS['investments'][4] === 200000.0
    && $nwS['investments'][5] === 250000.0
    && $nwS['investments'][10] === 250000.0
    && $nwS['investments'][11] === 300000.0,
    'net_worth_series.investments läser total_market_value_sek med cross-year forward-fill Jan–Dec (aldrig 0 kr)'
);
$assert(
    $nwS['liquidity'][0] === 82000.0 // 35k (Konto 10 ankrad bakåt från Dec 40k - 5k jun) + 50k (snap) - 3k (bakåt från Dec)
    && $nwS['liquidity'][3] === 80000.0 // 35k + 50k - 5k
    && $nwS['liquidity'][5] === 85000.0 // 40k + 50k - 5k
    && $nwS['liquidity'][6] === 95000.0 // 40k + 60k (snap jul) - 5k
    && $nwS['liquidity'][11] === 95000.0, // 40k (snap dec) + 60k (snap jul) - 5k (kreditkort dec) = 95k
    'net_worth_series.liquidity ankrar bakåtrekonstruktion mot account_balance_snapshots (ignorerar inaktuell running_balance_sek)'
);
$allNwMatch = true;
for ($i = 0; $i < 12; $i++) {
    $expected = round($nwS['liquidity'][$i] + $nwS['investments'][$i] + $nwS['real_estate_debt'][$i], 2);
    if (abs($nwS['net_worth'][$i] - $expected) > 0.01) {
        $allNwMatch = false;
    }
}
$assert($allNwMatch, 'net_worth[m] === liquidity[m] + investments[m] + real_estate_debt[m] för alla 12 månader');

// Produktionsliknande scenario (v2.9.6):
// 1) Bank → Avanza överföring 200 000 kr den 2026-09-15; 100 000 kr investeras i sep, 100 000 kr ligger som oinvesterad kassa till 2026-12-22
// 2) Endast 2026-12-27 snapshots (summa 133 543 kr) inkl. sparkonto utan tx, missvisande running_balance_sek (650 000 kr),
//    intern överföring 2026-12-15 (netto 0), kortköp 2026-12-10 (-2 000 kr), tx EFTER snapshot 2026-12-28 (-50 000 kr) och QUARANTINE (-99 000 kr).
$nw2Pdo = createPhase15TestDb();
$nw2Pdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'ProdLik', 'prodlik')");
$nw2Pdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, opening_balance_sek, include_in_net_worth, is_active) VALUES
    (40, 1, 'LIQUID_BANK', 'Skandia', 'Allkonto', '0.00', 1, 1),
    (41, 1, 'LIQUID_BANK', 'Skandia', 'Sparkonto', '0.00', 1, 1),
    (42, 1, 'CREDIT_CARD', 'Skandia', 'Kreditkort', '0.00', 1, 1),
    (44, 1, 'INVESTMENT',  'Avanza',  'Avanza AF', '0.00', 1, 1)");
$nw2Pdo->exec("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source) VALUES
    (1, 40, '2026-12-27', '85543.00', 'MANUAL'),
    (1, 41, '2026-12-27', '50000.00', 'MANUAL'),
    (1, 42, '2026-12-27', '-2000.00', 'MANUAL')");
// Summa 2026-12-27 snapshots: 85 543 + 50 000 - 2 000 = 133 543 kr
$nw2Pdo->exec("INSERT INTO bank_transactions (family_id, account_id, booking_date, description_clean, amount_sek, running_balance_sek, intra_day_seq, row_hash, review_status) VALUES
    (1, 40, '2026-09-15', 'Överföring till Avanza', '-200000.00', '650000.00', 1, 'p2_1', 'APPROVED'),
    (1, 40, '2026-11-30', 'Lön nov', '30000.00', '650000.00', 1, 'p2_2', 'APPROVED'),
    (1, 40, '2026-12-15', 'Intern till Sparkonto', '-10000.00', '640000.00', 1, 'p2_3', 'APPROVED'),
    (1, 41, '2026-12-15', 'Intern från Allkonto', '10000.00', NULL, 1, 'p2_4', 'APPROVED'),
    (1, 42, '2026-12-10', 'Julhandel', '-2000.00', NULL, 1, 'p2_5', 'APPROVED'),
    (1, 40, '2026-12-28', 'Efter snapshot', '-50000.00', NULL, 1, 'p2_6', 'APPROVED'),
    (1, 40, '2026-12-20', 'Karantänrad', '-99000.00', NULL, 1, 'p2_7', 'QUARANTINE')");
$nw2Pdo->exec("INSERT INTO transaction_type_mappings (family_id, scope_key, institution, broker_type_raw, canonical_behavior_code, affects_quantity, affects_cost_basis, affects_cash, is_active) VALUES
    (NULL, 'GLOBAL', 'AVANZA', 'Insättning', 'CASH_DEPOSIT', 0, 0, 1, 1),
    (NULL, 'GLOBAL', 'AVANZA', 'Köp', 'BUY', 1, 1, 1, 1)");
$nw2Pdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, isin, ticker, name, asset_type, currency, is_active) VALUES
    (1, 1, 1, 'SE0000108656', 'ERIC-B', 'Ericsson B', 'STOCK', 'SEK', 1)");
$nw2Pdo->exec("INSERT INTO global_assets (id, isin, ticker, currency) VALUES (1, 'SE0000108656', 'ERIC-B', 'SEK')");
$nw2Pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES (1, '2026-12-27', '100.00', 'SEK', 'YAHOO')");
$nw2Pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, price_native, amount_sek, fx_rate, currency, intra_day_seq, is_quarantined) VALUES
    (1, 44, NULL, '2026-09-15', 'Insättning', 'CASH_DEPOSIT', '0', NULL, '200000.00', '1', 'SEK', 1, 0),
    (1, 44, 1,    '2026-09-20', 'Köp',        'BUY',          '1000', '100.00', '-100000.00', '1', 'SEK', 1, 0),
    (1, 44, 1,    '2026-12-22', 'Köp',        'BUY',          '1000', '100.00', '-100000.00', '1', 'SEK', 1, 0)");
$nw2Pdo->exec("INSERT INTO investment_performance_snapshots (family_id, account_id, snapshot_date, total_market_value_sek, twr_index) VALUES
    (1, NULL, '2026-09-30', '100000.00', '100.000000'),
    (1, NULL, '2026-10-31', '100000.00', '100.000000'),
    (1, NULL, '2026-11-30', '100000.00', '100.000000'),
    (1, NULL, '2026-12-27', '200000.00', '100.000000')");
$nw2Pdo->exec("INSERT INTO position_snapshots (family_id, account_id, family_asset_id, snapshot_date, quantity, avg_cost_sek, market_price_native, market_value_sek) VALUES
    (1, 44, 1, '2026-12-27', '2000.000000', '100.000000', '100.000000', '200000.00')");

$nw2Dash = new DashboardAnalyticsService($nw2Pdo);
$nw2Ov = $nw2Dash->getOverview(1, ['year' => 2026, 'period_mode' => 'FULL_YEAR', 'as_of_month' => 12, 'end_month' => '2026-12', 'include_real_estate' => 0]);
$nw2S = $nw2Ov['charts']['net_worth_series'];

$assert(
    $nw2S['investments'][7] === 0.0
    && $nw2S['investments'][8] === 200000.0
    && $nw2S['investments'][9] === 200000.0
    && $nw2S['investments'][10] === 200000.0
    && $nw2S['investments'][11] === 200000.0,
    'net_worth_series.investments inkluderar oinvesterad Avanza-kassa i Sep–Nov (100k värdepapper + 100k kassa = 200k)'
);
$assert(
    $nw2S['liquidity'][11] === 133543.0
    && $nw2S['liquidity'][10] === 135543.0 // Endast kortköp -2 000 i (2026-11-30, 2026-12-27]; intern=0, 28/12 & QUARANTINE ignoreras
    && $nw2S['liquidity'][8] === 105543.0  // Före Lön nov (+30k): 135 543 - 30 000
    && $nw2S['liquidity'][7] === 305543.0, // Före 2026-09-15 överföring (-200k): 105 543 + 200 000
    'net_worth_series.liquidity rekonstrueras sömlöst bakåt från 2026-12-27 utan running_balance-skarv, post-snapshot eller QUARANTINE'
);
$assert(
    $nw2S['net_worth'][7] === 305543.0
    && $nw2S['net_worth'][8] === 305543.0  // 0 kr diff trots 200k bank -> Avanza (100k värdepapper + 100k Avanza-kassa)
    && $nw2S['net_worth'][9] === 305543.0
    && $nw2S['net_worth'][10] === 335543.0 // +30k Lön nov
    && $nw2S['net_worth'][11] === 333543.0, // Endast verkliga kortköpet -2 000 kr i december
    'net_worth är helt immun mot 200k överföring bank -> Avanza (0 kr falskt ras mellan Aug, Sep, Okt, Nov och Dec)'
);

// Valbart 12-månadersfönster (end_month) & äkta 23-månaders R12-snitt (v2.10.0)
$r12Pdo = createPhase15TestDb();
$r12Pdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'R12Fam', 'r12fam')");
$r12Pdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type, color_hex) VALUES
    (1, 1, 'Inkomster', 'INCOME', '#059669'),
    (2, 1, 'Boende', 'EXPENSE', '#0F766E')");
$r12Pdo->exec("INSERT INTO categories (id, family_id, category_group_id, name) VALUES
    (1, 1, 1, 'Lön'),
    (2, 1, 2, 'Hyra')");
$r12Pdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, opening_balance_sek, opening_balance_date, include_in_net_worth, is_active) VALUES
    (1, 1, 'LIQUID_BANK', 'Skandia', 'Allkonto', '0.00', '2025-01-01', 1, 1)");
// 18 månader: 2025-01..2025-12 (lön 40 000, hyra 10 000) och 2026-01..2026-06 (lön 52 000, hyra 10 000)
$insR12Tx = $r12Pdo->prepare("INSERT INTO bank_transactions (family_id, account_id, booking_date, description_clean, amount_sek, intra_day_seq, row_hash, category_id, review_status) VALUES (1, 1, :dt, :dsc, :amt, 1, :rh, :cid, 'APPROVED')");
$insR12Snap = $r12Pdo->prepare("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source) VALUES (1, 1, :dt, :bal, 'MANUAL')");
for ($m = 1; $m <= 12; $m++) {
    $dt = sprintf('2025-%02d-25', $m);
    $snapDt = sprintf('2025-%02d-%02d', $m, (int) date('t', mktime(0, 0, 0, $m, 1, 2025)));
    $insR12Tx->execute([':dt' => $dt, ':dsc' => 'Lön', ':amt' => '40000.00', ':rh' => 'r12_i25_' . $m, ':cid' => 1]);
    $insR12Tx->execute([':dt' => $dt, ':dsc' => 'Hyra', ':amt' => '-10000.00', ':rh' => 'r12_e25_' . $m, ':cid' => 2]);
    $insR12Snap->execute([':dt' => $snapDt, ':bal' => '100000.00']);
}
for ($m = 1; $m <= 6; $m++) {
    $dt = sprintf('2026-%02d-25', $m);
    $snapDt = sprintf('2026-%02d-%02d', $m, (int) date('t', mktime(0, 0, 0, $m, 1, 2026)));
    $insR12Tx->execute([':dt' => $dt, ':dsc' => 'Lön', ':amt' => '52000.00', ':rh' => 'r12_i26_' . $m, ':cid' => 1]);
    $insR12Tx->execute([':dt' => $dt, ':dsc' => 'Hyra', ':amt' => '-10000.00', ':rh' => 'r12_e26_' . $m, ':cid' => 2]);
    $insR12Snap->execute([':dt' => $snapDt, ':bal' => '220000.00']);
}
$r12Dash = new DashboardAnalyticsService($r12Pdo);

// Default diagramspann ska vara innevarande månad −5 till innevarande månad +6 (v2.18.1)
$expectedDefStart = (new DateTimeImmutable('first day of this month'))->modify('-5 months')->format('Y-m');
$expectedDefEnd = (new DateTimeImmutable('first day of this month'))->modify('+6 months')->format('Y-m');
$r12Def = $r12Dash->getOverview(1, ['year' => 2026, 'period_mode' => 'YTD']);
$assert(
    $r12Def['charts']['window']['start_month'] === $expectedDefStart
    && $r12Def['charts']['window']['end_month'] === $expectedDefEnd
    && $r12Def['charts']['window']['default_end_month'] === $expectedDefEnd
    && count($r12Def['charts']['monthly_cashflow']) === 12
    && count($r12Def['charts']['cashflow_r12']) === 12
    && isset($r12Def['charts']['window']['available_months']['min'], $r12Def['charts']['window']['available_months']['max'])
    && $r12Def['charts']['window']['available_months']['min'] <= '2025-01'
    && $r12Def['charts']['window']['available_months']['max'] >= $expectedDefEnd,
    'Default diagramspann är innevarande månad −5 till +6 och available_months täcker både historik och +6 mån prognos'
);

// Explicit end_month=2026-06 (korsar årsskifte: Jul 25 .. Jun 26)
$r12Ov = $r12Dash->getOverview(1, ['year' => 2026, 'end_month' => '2026-06', 'include_real_estate' => 0]);
$r12Win = $r12Ov['charts']['window'];
$r12Cf = $r12Ov['charts']['cashflow_r12'];
$r12Nw = $r12Ov['charts']['net_worth_series']['rolling_12m_avg'];

$assert(
    $r12Win['start_month'] === '2025-07'
    && $r12Win['end_month'] === '2026-06'
    && $r12Win['crosses_year'] === true
    && $r12Win['range_label'] === 'Jul 2025 – Jun 2026'
    && $r12Ov['charts']['monthly_cashflow'][0]['label'] === 'Jul 25'
    && $r12Ov['charts']['monthly_cashflow'][11]['label'] === 'Jun 26'
    && $r12Ov['charts']['net_worth_series']['labels'][0] === 'Jul 25'
    && $r12Ov['charts']['net_worth_series']['labels'][11] === 'Jun 26',
    'end_month=2026-06 ger exakt 12 mån över årsskifte med korta årtal (Jul 25 – Jun 26)'
);
// Jul 2025 har bara 7 månaders historik (2025-01..2025-07) -> r12_months_count = 7, snittinkomst = 40 000, snittnetto = 30 000
// Jun 2026 har fulla 12 månaders historik (2025-07..2026-06: 6×40k + 6×52k)/12 = 46 000, snittnetto = 36 000
$assert(
    $r12Cf[0]['r12_months_count'] === 7
    && $r12Cf[0]['income'] === '40000.00'
    && $r12Cf[0]['net_result'] === '30000.00'
    && $r12Cf[11]['r12_months_count'] === 12
    && $r12Cf[11]['income'] === '46000.00'
    && $r12Cf[11]['expense'] === '10000.00'
    && $r12Cf[11]['net_result'] === '36000.00',
    'cashflow_r12 räknar exakt snitt för både <12 mån (7 mån) och fulla 12 mån (46 000 / 10 000 / 36 000 kr)'
);
// Nettoförmögenhet R12: Jul 2025 (7 mån × 100k)/7 = 100 000; Jun 2026 (6×100k + 6×220k)/12 = 160 000
$assert(
    $r12Nw['r12_months_count'][0] === 7
    && $r12Nw['net_worth'][0] === 100000.0
    && $r12Nw['r12_months_count'][11] === 12
    && $r12Nw['net_worth'][11] === 160000.0
    && $r12Nw['liquidity'][11] === 160000.0,
    'net_worth_series.rolling_12m_avg räknar exakt snitt för både 7 mån (100k) och 12 mån (160k)'
);

// Statisk kontroll: declare(strict_types=1) & 0 dubbla :param i DashboardAnalyticsService.php & overview.php
$dashSrc = (string) file_get_contents(dirname(__DIR__) . '/src/Services/Dashboard/DashboardAnalyticsService.php');
$ovApiSrc = (string) file_get_contents(dirname(__DIR__) . '/public/api/dashboard/overview.php');
$assert(
    str_contains($dashSrc, 'declare(strict_types=1);') && str_contains($ovApiSrc, 'declare(strict_types=1);'),
    'DashboardAnalyticsService.php och overview.php har declare(strict_types=1)'
);

// Paritetstest (v2.10.1): Okategoriserade transaktioner (Dashboard <-> TransactionService) & Avstämningsstatus (AccountService <-> Dashboard)
$parPdo = createPhase15TestDb();
$parPdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'ParFam', 'parfam')");
$parPdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type, color_hex) VALUES (1, 1, 'Övrigt', 'EXPENSE', '#0F766E')");
$parPdo->exec("INSERT INTO categories (id, family_id, category_group_id, name) VALUES (1, 1, 1, 'Mat'), (2, 1, 1, 'Hem')");
$todayStr = date('Y-m-d');
$oldSnapStr = date('Y-m-d', strtotime('-60 days'));
$freshSnapStr = date('Y-m-d', strtotime('-10 days'));
$parPdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, opening_balance_sek, include_in_net_worth, is_active) VALUES
    (1, 1, 'LIQUID_BANK', 'Skandia', 'Färskt konto', '1000.00', 1, 1),
    (2, 1, 'LIQUID_BANK', 'Skandia', 'Gammalt konto', '2000.00', 1, 1),
    (3, 1, 'LIQUID_BANK', 'Skandia', 'Avvikelsekonto', '3000.00', 1, 1),
    (4, 1, 'LIQUID_BANK', 'Skandia', 'Arkiverat konto', '0.00', 1, 0),
    (5, 1, 'LIQUID_BANK', 'Skandia', 'Matchat konto', '500.00', 1, 1),
    (6, 1, 'LIQUID_BANK', 'Skandia', 'Saknar snapshot', '0.00', 1, 1)");
$parPdo->exec("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source) VALUES
    (1, 1, '{$freshSnapStr}', '1000.00', 'MANUAL'),
    (1, 2, '{$oldSnapStr}', '2000.00', 'MANUAL'),
    (1, 3, '{$freshSnapStr}', '3000.00', 'MANUAL'),
    (1, 5, '{$oldSnapStr}', '500.00', 'MANUAL')");
$parPdo->exec("INSERT INTO reconciliation_checkpoints (family_id, account_id, checkpoint_date, expected_balance_sek, actual_balance_sek, difference_sek, status) VALUES
    (1, 3, '{$todayStr}', '3000.00', '2550.00', '-450.00', 'DISCREPANCY'),
    (1, 5, '{$oldSnapStr}', '500.00', '500.00', '0.00', 'MATCHED')");
// Transaktioner:
// - 2 splittade (category_id=NULL, is_split=1, MANUAL) -> SKA INTE räknas som okategoriserade
// - 1 intern överföring (category_id=NULL, is_internal_transfer=1) -> SKA INTE räknas
// - 1 karantän (category_id=NULL, QUARANTINE) -> SKA INTE räknas
// - 1 okategoriserad på arkiverat konto 4 -> SKA INTE räknas
// - 1 äkta okategoriserad på aktivt konto 1 (category_id=NULL, is_split=0, AI_PENDING) -> SKA räknas!
$parPdo->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, row_hash, category_id, categorization_source, review_status, is_internal_transfer, is_split) VALUES
    (101, 1, 1, '{$todayStr}', 'Splitt 1', '-200.00', 'par1', NULL, 'MANUAL', 'APPROVED', 0, 1),
    (102, 1, 1, '{$todayStr}', 'Splitt 2', '-300.00', 'par2', NULL, 'MANUAL', 'APPROVED', 0, 1),
    (103, 1, 1, '{$todayStr}', 'Intern överföring', '-500.00', 'par3', NULL, 'TRANSFER', 'APPROVED', 1, 0),
    (104, 1, 1, '{$todayStr}', 'Karantän', '-100.00', 'par4', NULL, 'UNASSIGNED', 'QUARANTINE', 0, 0),
    (105, 1, 4, '{$todayStr}', 'Arkiverat okat', '-50.00', 'par5', NULL, 'UNASSIGNED', 'NEEDS_REVIEW', 0, 0),
    (106, 1, 1, '{$todayStr}', 'Äkta okategoriserad', '-199.00', 'par6', NULL, 'AI_PENDING', 'NEEDS_REVIEW', 0, 0)");
$parPdo->exec("INSERT INTO transaction_splits (family_id, bank_transaction_id, category_id, amount_sek) VALUES
    (1, 101, 1, '-100.00'), (1, 101, 2, '-100.00'),
    (1, 102, 1, '-150.00'), (1, 102, 2, '-150.00')");

$parDash = (new DashboardAnalyticsService($parPdo))->getOverview(1, ['year' => (int) date('Y')]);
$parTxSvc = new \MinEkonomi\Services\Transactions\TransactionService($parPdo);
$parTxSource = $parTxSvc->listTransactions(1, ['tab' => 'all', 'source' => 'UNASSIGNED']);
$parTxAlias = $parTxSvc->listTransactions(1, ['uncategorized' => '1']);
$parAccSvc = new \MinEkonomi\Services\Accounts\AccountService($parPdo);
$parAccounts = $parAccSvc->listAccounts(1, true);
$parAccById = [];
foreach ($parAccounts as $pa) {
    $parAccById[(int) $pa['id']] = $pa;
}

$uncatItem = null;
$unrecItem = null;
foreach ($parDash['action_items'] as $ai) {
    if ($ai['key'] === 'uncategorized') {
        $uncatItem = $ai;
    }
    if ($ai['key'] === 'unreconciled_accounts') {
        $unrecItem = $ai;
    }
}
$assert(
    $uncatItem !== null
    && $uncatItem['count'] === 1
    && $uncatItem['href'] === '/transactions?tab=all&source=UNASSIGNED'
    && $parTxSource['pagination']['total'] === 1
    && (int) $parTxSource['transactions'][0]['id'] === 106
    && $parTxAlias['pagination']['total'] === 1
    && (int) $parTxAlias['transactions'][0]['id'] === 106,
    'Dashboard och TransactionService (source=UNASSIGNED & uncategorized=1) returnerar exakt samma 1 okategoriserade transaktion (0 splittade)'
);
$assert(
    $unrecItem !== null
    && $unrecItem['count'] === 3 // konto 2 (>45 dagar), konto 3 (DISCREPANCY), konto 6 (saknar snapshot)
    && $unrecItem['href'] === '/admin?tab=accounts&reconcile=1'
    && $parAccById[1]['needs_reconciliation'] === false
    && $parAccById[2]['needs_reconciliation'] === true && str_contains((string) $parAccById[2]['reconciliation_reason'], 'dagar')
    && $parAccById[3]['needs_reconciliation'] === true && str_contains((string) $parAccById[3]['reconciliation_reason'], 'Avvikelse')
    && $parAccById[4]['needs_reconciliation'] === false
    && $parAccById[5]['needs_reconciliation'] === false
    && $parAccById[6]['needs_reconciliation'] === true && str_contains((string) $parAccById[6]['reconciliation_reason'], 'Saknar'),
    'AccountService och Dashboard delar exakt samma avstämningsstatus och orsakstext för alla kontotyper'
);

// Statisk kontroll: 0 dubbla :param & declare(strict_types=1) i AccountService.php & TransactionService.php
$parityFiles = [
    dirname(__DIR__) . '/src/Services/Accounts/AccountService.php',
    dirname(__DIR__) . '/src/Services/Transactions/TransactionService.php',
    dirname(__DIR__) . '/src/Services/Dashboard/DashboardAnalyticsService.php',
];
$parityDups = [];
$parityStrict = true;
foreach ($parityFiles as $pf) {
    $ps = (string) file_get_contents($pf);
    if (!str_contains($ps, 'declare(strict_types=1);')) {
        $parityStrict = false;
    }
    if (preg_match_all("/->prepare\\s*\\(\\s*(['\"])((?:\\\\.|(?!\\1).)*)\\1/s", $ps, $pmAll, PREG_SET_ORDER)) {
        foreach ($pmAll as $m) {
            if (preg_match_all('/(?<!:):([a-zA-Z_][a-zA-Z0-9_]*)\b/', $m[2], $pm)) {
                foreach (array_count_values($pm[1]) as $pName => $cnt) {
                    if ($cnt > 1) {
                        $parityDups[] = basename($pf) . '::' . $pName;
                    }
                }
            }
        }
    }
}
$assert($parityStrict && $parityDups === [], 'AccountService, TransactionService och DashboardAnalyticsService har declare(strict_types=1) och 0 dubbla :param');

// Statisk kontroll: 0 dubbla :param i DashboardAnalyticsService.php
$dashSrc = (string) file_get_contents(dirname(__DIR__) . '/src/Services/Dashboard/DashboardAnalyticsService.php');
$dashDupParams = [];
if (preg_match_all("/->prepare\\s*\\(\\s*(['\"])((?:\\\\.|(?!\\1).)*)\\1/s", $dashSrc, $dm, PREG_SET_ORDER)) {
    foreach ($dm as $m) {
        if (preg_match_all('/(?<!:):([a-zA-Z_][a-zA-Z0-9_]*)\b/', $m[2], $pm)) {
            foreach (array_count_values($pm[1]) as $pName => $cnt) {
                if ($cnt > 1) {
                    $dashDupParams[] = ':' . $pName;
                }
            }
        }
    }
}
$assert($dashDupParams === [], 'DashboardAnalyticsService.php saknar dubbla :param-platshållare i PDO-frågor');

// -----------------------------------------------------------------------------
// v2.11.0: Radering av enskilda saldosnapshots & kontrollpunkter + dubblettskydd
// -----------------------------------------------------------------------------
$snapPdo = createPhase15TestDb();
Database::setConnection($snapPdo);
$snapPdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'SnapFam1', 'snapfam1'), (2, 'SnapFam2', 'snapfam2')");
$snapPdo->exec("INSERT INTO users (id, email, display_name) VALUES (1, 'admin1@test.se', 'Admin 1'), (2, 'member1@test.se', 'Member 1'), (3, 'admin2@test.se', 'Admin 2')");
$snapPdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, opening_balance_sek, include_in_net_worth, is_active, owner_user_id) VALUES
    (10, 1, 'LOAN', 'SBAB', 'Bolån', '0.00', 1, 1, NULL),
    (11, 1, 'PENSION', 'Avanza', 'Member Pensionskonto', '0.00', 1, 1, 2),
    (20, 2, 'LIQUID_BANK', 'Skandia', 'Annan familj', '0.00', 1, 1, NULL)");
$snapPdo->exec("INSERT INTO account_access_grants (family_id, account_id, granted_to_user_id, granted_by_user_id, access_level) VALUES (1, 11, 1, 2, 'READ_ONLY')");

$snapSvc = new \MinEkonomi\Services\Accounts\AccountService($snapPdo);
$ctxAdmin1 = new TenantContext(1, 'admin1@test.se', 'Admin 1', false, 1, 'SnapFam1', 'FAMILY_ADMIN', 120, 'csrf1');
$ctxMember1 = new TenantContext(2, 'member1@test.se', 'Member 1', false, 1, 'SnapFam1', 'FAMILY_MEMBER', 120, 'csrf2');
$ctxAdmin2 = new TenantContext(3, 'admin2@test.se', 'Admin 2', false, 2, 'SnapFam2', 'FAMILY_ADMIN', 120, 'csrf3');

// 1) Dubblettskydd på samma (family_id, account_id, snapshot_date)
$sOld = $snapSvc->recordBalanceSnapshot($ctxAdmin1, 10, '2025-12-01', '-1500000.00', 'Gammalt', 'MANUAL');
$sFirst = $snapSvc->recordBalanceSnapshot($ctxAdmin1, 10, '2026-01-01', '-1477130.00', 'Första', 'MANUAL');
$sSecond = $snapSvc->recordBalanceSnapshot($ctxAdmin1, 10, '2026-01-01', '-1475000.00', 'Rättad', 'MANUAL');
$cntJan1 = (int) $snapPdo->query("SELECT COUNT(*) FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 10 AND snapshot_date = '2026-01-01'")->fetchColumn();
$assert(
    $sFirst['updated_existing'] === false
    && $sSecond['updated_existing'] === true
    && $sSecond['id'] === $sFirst['id']
    && $cntJan1 === 1
    && $sSecond['balance_sek'] === '-1475000.00'
    && $sSecond['note'] === 'Rättad',
    'recordBalanceSnapshot() uppdaterar befintlig rad på samma datum utan att skapa dubblett'
);

// 2) Cross-tenant radering nekas (404) & posten ligger kvar
$crossStatus = 0;
try {
    $snapSvc->deleteSnapshotOrCheckpoint($ctxAdmin2, 10, 'snapshot', (int) $sSecond['id']);
} catch (RuntimeException $e) {
    $crossStatus = $e->getCode();
}
$assert(
    $crossStatus === 404
    && (int) $snapPdo->query("SELECT COUNT(*) FROM account_balance_snapshots WHERE id = " . (int) $sSecond['id'])->fetchColumn() === 1,
    'Cross-tenant radering av saldosnapshot blockeras med 404 och raden behålls'
);

// 3) Obehörig FAMILY_MEMBER nekas radering på familjekonto (403)
$memberStatus = 0;
try {
    $snapSvc->deleteSnapshotOrCheckpoint($ctxMember1, 10, 'snapshot', (int) $sSecond['id']);
} catch (RuntimeException $e) {
    $memberStatus = $e->getCode();
}
$assert(
    $memberStatus === 403
    && (int) $snapPdo->query("SELECT COUNT(*) FROM account_balance_snapshots WHERE id = " . (int) $sSecond['id'])->fetchColumn() === 1,
    'FAMILY_MEMBER nekas radering av snapshot på familjekonto (403)'
);

// 4) Radering av snapshot uppdaterar aktuellt saldo & loggar ACCOUNT_SNAPSHOT_DELETED
$delSnapRes = $snapSvc->deleteSnapshotOrCheckpoint($ctxAdmin1, 10, 'snapshot', (int) $sSecond['id']);
$auditSnapDel = (int) $snapPdo->query("SELECT COUNT(*) FROM audit_logs WHERE family_id = 1 AND action = 'ACCOUNT_SNAPSHOT_DELETED' AND entity_id = '10'")->fetchColumn();
$assert(
    $delSnapRes['deleted']['type'] === 'snapshot'
    && (int) $delSnapRes['deleted']['id'] === (int) $sSecond['id']
    && $delSnapRes['account']['current_balance_sek'] === '-1500000.00'
    && count($delSnapRes['snapshots']) === 1
    && (int) $delSnapRes['snapshots'][0]['id'] === (int) $sOld['id']
    && $auditSnapDel === 1,
    'Radering av saldosnapshot räknar om current_balance_sek, returnerar kvarvarande snapshots med id och loggar i audit_logs'
);

// 5) Radering av avstämningskontrollpunkt uppdaterar needs_reconciliation & loggar ACCOUNT_CHECKPOINT_DELETED
$cp = $snapSvc->recordReconciliationCheckpoint($ctxAdmin1, 10, date('Y-m-d'), '-1490000.00', '-1500000.00', 'Avvikelse', false);
$beforeCpDel = $snapSvc->getSnapshotsAndCheckpoints(1, 10, 1);
$delCpRes = $snapSvc->deleteSnapshotOrCheckpoint($ctxAdmin1, 10, 'checkpoint', (int) $cp['id']);
$auditCpDel = (int) $snapPdo->query("SELECT COUNT(*) FROM audit_logs WHERE family_id = 1 AND action = 'ACCOUNT_CHECKPOINT_DELETED' AND entity_id = '10'")->fetchColumn();
$assert(
    $beforeCpDel['account']['needs_reconciliation'] === true
    && $delCpRes['deleted']['type'] === 'checkpoint'
    && (int) $delCpRes['deleted']['id'] === (int) $cp['id']
    && count($delCpRes['checkpoints']) === 0
    && $auditCpDel === 1
    && str_contains((string) $delCpRes['account']['reconciliation_reason'], 'Avvikelse') === false,
    'Radering av avstämningspunkt tar bort raden, rensar avvikelseorsak och loggar i audit_logs'
);

// 6) Pensionskonto: READ_ONLY-fullmakt (FAMILY_ADMIN) nekas radering (403), men ägaren (FAMILY_MEMBER) får radera
$pSnap = $snapSvc->recordBalanceSnapshot($ctxMember1, 11, '2026-01-15', '250000.00', 'Pensionssaldo', 'MANUAL');
$granteeStatus = 0;
try {
    $snapSvc->deleteSnapshotOrCheckpoint($ctxAdmin1, 11, 'snapshot', (int) $pSnap['id']);
} catch (RuntimeException $e) {
    $granteeStatus = $e->getCode();
}
$ownerDelRes = $snapSvc->deleteSnapshotOrCheckpoint($ctxMember1, 11, 'snapshot', (int) $pSnap['id']);
$assert(
    $granteeStatus === 403
    && count($ownerDelRes['snapshots']) === 0
    && (int) $ownerDelRes['deleted']['id'] === (int) $pSnap['id'],
    'READ_ONLY-fullmakt nekas radering på annans PENSION-konto (403), men ägaren kan radera'
);

// 7) Statisk kontroll: snapshots.php och AccountService.php har declare(strict_types=1) & 0 dubbla :param
$snapCheckFiles = [
    dirname(__DIR__) . '/public/api/accounts/snapshots.php',
    dirname(__DIR__) . '/src/Services/Accounts/AccountService.php',
];
$snapDups = [];
$snapStrict = true;
foreach ($snapCheckFiles as $scf) {
    $scs = (string) file_get_contents($scf);
    if (!str_contains($scs, 'declare(strict_types=1);')) {
        $snapStrict = false;
    }
    if (preg_match_all("/->prepare\\s*\\(\\s*(['\"])((?:\\\\.|(?!\\1).)*)\\1/s", $scs, $scmAll, PREG_SET_ORDER)) {
        foreach ($scmAll as $m) {
            if (preg_match_all('/(?<!:):([a-zA-Z_][a-zA-Z0-9_]*)\b/', $m[2], $pm)) {
                foreach (array_count_values($pm[1]) as $pName => $cnt) {
                    if ($cnt > 1) {
                        $snapDups[] = basename($scf) . '::' . $pName;
                    }
                }
            }
        }
    }
}
$assert($snapStrict && $snapDups === [], 'snapshots.php och AccountService.php har declare(strict_types=1) och 0 dubbla :param');

// -----------------------------------------------------------------------------
// v2.18.0: Budgetbaserad månadsprognos i Likviditet & Nettoförmögenhet,
// datumspann (period_label) & is_forecast / forecast_count
// -----------------------------------------------------------------------------
$fcPdo = createPhase15TestDb();
Database::setConnection($fcPdo);
$fcPdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'ForecastFam', 'forecastfam')");
$fcPdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, opening_balance_sek, include_in_net_worth, is_active) VALUES
    (1, 1, 'LIQUID_BANK', 'SHB', 'Allkonto', '100000.00', 1, 1),
    (2, 1, 'INVESTMENT', 'Avanza', 'ISK', '200000.00', 1, 1),
    (3, 1, 'LIABILITY', 'SBAB', 'Bolån', '-500000.00', 1, 1)");
$fcPdo->exec("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source) VALUES
    (1, 1, '2026-06-30', '100000.00', 'MANUAL'),
    (1, 2, '2026-06-30', '200000.00', 'MANUAL'),
    (1, 3, '2026-06-30', '-500000.00', 'MANUAL')");

$fcPdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type, sort_order) VALUES
    (1, 1, 'Inkomster', 'INCOME', 1),
    (2, 1, 'Utgifter', 'EXPENSE', 2),
    (3, 1, 'Sparande', 'SAVING', 3),
    (4, 1, 'Amortering', 'DEBT_AMORTIZATION', 4)");
$fcPdo->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order) VALUES
    (1, 1, 1, 'Lön', 1),
    (2, 1, 2, 'Boende & Mat', 1),
    (3, 1, 3, 'Månadsspar', 1),
    (4, 1, 4, 'Bolåneamortering', 1)");
$fcPdo->exec("INSERT INTO budget_versions (id, family_id, budget_year, version_no, effective_from_month, label) VALUES
    (1, 1, 2026, 1, 1, 'Budget 2026 v1'),
    (2, 1, 2027, 1, 1, 'Budget 2027 v1')");

$insBudLine = $fcPdo->prepare('INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES (?, ?, ?, ?, ?)');
for ($m = 1; $m <= 12; $m++) {
    // 2026: +50k ink, -30k utg, -8k spar, -2k amort => +10k likvid, +8k inv, +20k NW / mån
    $insBudLine->execute([1, 1, 1, $m, '50000.00']);
    $insBudLine->execute([1, 1, 2, $m, '30000.00']);
    $insBudLine->execute([1, 1, 3, $m, '8000.00']);
    $insBudLine->execute([1, 1, 4, $m, '2000.00']);
    // 2027: +60k ink, -35k utg, -10k spar, -3k amort => +12k likvid, +10k inv, +25k NW / mån
    $insBudLine->execute([1, 2, 1, $m, '60000.00']);
    $insBudLine->execute([1, 2, 2, $m, '35000.00']);
    $insBudLine->execute([1, 2, 3, $m, '10000.00']);
    $insBudLine->execute([1, 2, 4, $m, '3000.00']);
}

$fcSvc = new DashboardAnalyticsService($fcPdo);

// Test 1: Blandat år (Jan 2026 – Dec 2026, liveYm = 2026-06 => 6 utfall + 6 prognos)
$fcMix = $fcSvc->getOverview(1, [
    'year'                => 2026,
    'end_month'           => '2026-12',
    'as_of_month'         => 6,
    'include_real_estate' => true,
]);
$mixWin = $fcMix['charts']['window'];
$mixCf = $fcMix['charts']['monthly_cashflow'];
$mixNw = $fcMix['charts']['net_worth_series'];
$assert(
    $mixWin['period_label'] === 'Jan 2026 – Dec 2026'
    && $mixWin['forecast_count'] === 6
    && $fcMix['charts']['cashflow_forecast_count'] === 6
    && $mixNw['period_label'] === 'Jan 2026 – Dec 2026'
    && $mixNw['forecast_count'] === 6
    && count($mixNw['is_forecast']) === 12
    && $mixNw['is_forecast'][5] === false
    && $mixNw['is_forecast'][6] === true
    && $mixNw['is_forecast'][11] === true
    && $mixCf[5]['is_forecast'] === false
    && $mixCf[6]['is_forecast'] === true,
    'Blandat år (2026, as_of=6): period_label, forecast_count=6 och is_forecast-flaggor stämmer för båda diagrammen'
);
$assert(
    abs($mixNw['liquidity'][5] - 100000.0) < 0.01
    && abs($mixNw['investments'][5] - 200000.0) < 0.01
    && abs($mixNw['net_worth'][5] - (-200000.0)) < 0.01
    && abs($mixNw['liquidity'][6] - 110000.0) < 0.01
    && abs($mixNw['investments'][6] - 208000.0) < 0.01
    && abs($mixNw['net_worth'][6] - (-180000.0)) < 0.01
    && abs($mixNw['liquidity'][11] - 160000.0) < 0.01
    && abs($mixNw['investments'][11] - 248000.0) < 0.01
    && abs($mixNw['net_worth'][11] - (-80000.0)) < 0.01
    && abs($mixNw['real_estate_debt'][11] - (-488000.0)) < 0.01,
    'Blandat år (2026): framtida månader (Jul–Dec) projiceras exakt enligt budgetformlerna (likvid +10k, inv +8k, NW +20k, skuld +2k/mån)'
);

// Test 2: Helt framtida år med mellanliggande månadsbrygga (2026-11, 2026-12) & include_real_estate = false
$fcFut = $fcSvc->getOverview(1, [
    'year'                => 2026,
    'end_month'           => '2027-12',
    'as_of_month'         => 10,
    'include_real_estate' => false,
]);
$futWin = $fcFut['charts']['window'];
$futNw = $fcFut['charts']['net_worth_series'];
$futAllTrue = count($futNw['is_forecast']) === 12 && !in_array(false, $futNw['is_forecast'], true);
// Utgångsvärde vid 2026-10 (exkl. fastighet/bolån): liq=100k, inv=200k, NW=300k
// Efter brygga 2026-11 & 2026-12 (2 mån * 2026-budget): liq=120k, inv=216k, NW=340k
// 2027-01 (+12k liq, +10k inv, +25k NW): liq=132k, inv=226k, NW=365k
// 2027-12 (+12*12k liq, +12*10k inv, +12*25k NW): liq=264k, inv=336k, NW=640k
$assert(
    $futWin['period_label'] === 'Jan 2027 – Dec 2027'
    && $futWin['forecast_count'] === 12
    && $futNw['period_label'] === 'Jan 2027 – Dec 2027'
    && $futNw['forecast_count'] === 12
    && $futAllTrue
    && abs($futNw['liquidity'][0] - 132000.0) < 0.01
    && abs($futNw['investments'][0] - 226000.0) < 0.01
    && abs($futNw['net_worth'][0] - 365000.0) < 0.01
    && abs($futNw['liquidity'][11] - 264000.0) < 0.01
    && abs($futNw['investments'][11] - 336000.0) < 0.01
    && abs($futNw['net_worth'][11] - 640000.0) < 0.01,
    'Framtida år (Jan 2027 – Dec 2027, as_of=2026-10, exkl. bolån): bryggar 2026-11/12 och projicerar alla 12 månader exakt'
);

// -----------------------------------------------------------------------------
// v2.18.1: Årsspecifika budgetversioner (available_budget_versions / has_revisions)
// -----------------------------------------------------------------------------
$bvPdo = createPhase15TestDb();
Database::setConnection($bvPdo);
$bvPdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'BvFam', 'bvfam')");
$bvPdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type, sort_order) VALUES (1, 1, 'Inkomster', 'INCOME', 1)");
$bvPdo->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order) VALUES (1, 1, 1, 'Lön', 1)");
$bvPdo->exec("INSERT INTO budget_versions (id, family_id, budget_year, version_no, effective_from_month, label) VALUES
    (1, 1, 2026, 1, 1, 'Budget 2026 v1'),
    (2, 1, 2026, 2, 4, 'Revidering apr'),
    (3, 1, 2026, 3, 7, 'Revidering jul'),
    (4, 1, 2027, 1, 1, 'Budget 2027 v1')");
$insBvLine = $bvPdo->prepare('INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES (1, ?, 1, ?, ?)');
for ($m = 1; $m <= 12; $m++) {
    $insBvLine->execute([1, $m, '10000.00']); // v1: 120 000/år
    if ($m >= 4) {
        $insBvLine->execute([2, $m, '11000.00']); // v2: 3×10k + 9×11k = 129 000/år
    }
    if ($m >= 7) {
        $insBvLine->execute([3, $m, '12000.00']); // v3: 3×10k + 3×11k + 6×12k = 135 000/år
    }
    $insBvLine->execute([4, $m, '15000.00']); // 2027 v1: 180 000/år
}

$bvSvc = new DashboardAnalyticsService($bvPdo);
$bv2027 = $bvSvc->getOverview(1, ['year' => 2027, 'period_mode' => 'FULL_YEAR', 'budget_version' => 'initial']);
$bv2026Init = $bvSvc->getOverview(1, ['year' => 2026, 'period_mode' => 'FULL_YEAR', 'budget_version' => 'initial']);
$bv2026Mid = $bvSvc->getOverview(1, ['year' => 2026, 'period_mode' => 'FULL_YEAR', 'budget_version' => 'v2']);
$bv2026Cur = $bvSvc->getOverview(1, ['year' => 2026, 'period_mode' => 'FULL_YEAR', 'budget_version' => 'current']);

$assert(
    count($bv2027['filters']['available_budget_versions']) === 1
    && (int) $bv2027['filters']['available_budget_versions'][0]['version_no'] === 1
    && $bv2027['filters']['has_revisions'] === false
    && $bv2027['filters']['budget_version'] === 'current'
    && $bv2027['kpis']['income']['budget_sek'] === '180000.00',
    'År utan revideringar (2027) returnerar endast v1, has_revisions=false och normaliserar budget_version till current'
);
$assert(
    count($bv2026Init['filters']['available_budget_versions']) === 3
    && $bv2026Init['filters']['has_revisions'] === true
    && $bv2026Init['filters']['budget_version'] === 'initial'
    && $bv2026Init['kpis']['income']['budget_sek'] === '120000.00'
    && $bv2026Mid['filters']['budget_version'] === 'v2'
    && count($bv2026Mid['filters']['available_budget_versions']) === 3
    && $bv2026Mid['kpis']['income']['budget_sek'] === '129000.00'
    && $bv2026Cur['filters']['budget_version'] === 'current'
    && $bv2026Cur['kpis']['income']['budget_sek'] === '135000.00',
    'År med revideringar (2026: v1/v2/v3) returnerar exakt årsspecifik versionslista och rätt belopp för initial, mellanversion v2 och current'
);

// -----------------------------------------------------------------------------
// v2.20.11: Stackade utfall/budget-staplar — budgetbelopp för historik, innevarande & framtid
// -----------------------------------------------------------------------------
$cfStackPdo = createPhase15TestDb();
Database::setConnection($cfStackPdo);
$cfStackPdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'StackFam', 'stackfam')");
$cfStackPdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, opening_balance_sek, include_in_net_worth, is_active) VALUES
    (1, 1, 'LIQUID_BANK', 'SHB', 'Allkonto', '50000.00', 1, 1)");
$cfStackPdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type, sort_order) VALUES
    (1, 1, 'Inkomster', 'INCOME', 1),
    (2, 1, 'Utgifter', 'EXPENSE', 2)");
$cfStackPdo->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order) VALUES
    (1, 1, 1, 'Lön', 1),
    (2, 1, 2, 'Boende & Mat', 1)");
$cfStackPdo->exec("INSERT INTO budget_versions (id, family_id, budget_year, version_no, effective_from_month, label) VALUES
    (1, 1, 2026, 1, 1, 'Budget 2026 v1'),
    (2, 1, 2026, 2, 7, 'Revidering 2026 jul'),
    (3, 1, 2027, 1, 1, 'Budget 2027 v1')");
$insStackBud = $cfStackPdo->prepare('INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES (1, ?, ?, ?, ?)');
for ($m = 1; $m <= 12; $m++) {
    // 2026 v1: Ink 80k, Utg 60k
    $insStackBud->execute([1, 1, $m, '80000.00']);
    $insStackBud->execute([1, 2, $m, '60000.00']);
    // 2026 v2 fr.o.m. juli: Ink 85.5k, Utg 65k
    if ($m >= 7) {
        $insStackBud->execute([2, 1, $m, '85500.00']);
        $insStackBud->execute([2, 2, $m, '65000.00']);
    }
    // 2027 v1: Ink 90k, Utg 70k
    $insStackBud->execute([3, 1, $m, '90000.00']);
    $insStackBud->execute([3, 2, $m, '70000.00']);
}
// Bokförda transaktioner i historiska månader (2026-11 och 2026-12), men 0 kr i innevarande 2027-01
$cfStackPdo->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, category_id, is_extraordinary, is_internal_transfer, review_status, categorization_source, row_hash) VALUES
    (1, 1, 1, '2026-11-25', 'Lön nov', '97200.00', 1, 0, 0, 'APPROVED', 'MANUAL', 'st1'),
    (2, 1, 1, '2026-11-12', 'Utgifter nov', '-58000.00', 2, 0, 0, 'APPROVED', 'MANUAL', 'st2'),
    (3, 1, 1, '2026-12-23', 'Lön dec', '75000.00', 1, 0, 0, 'APPROVED', 'MANUAL', 'st3'),
    (4, 1, 1, '2026-12-15', 'Utgifter dec', '-73400.00', 2, 0, 0, 'APPROVED', 'MANUAL', 'st4')");

$cfStackSvc = new DashboardAnalyticsService($cfStackPdo);
$cfStackRes = $cfStackSvc->getOverview(1, [
    'year'           => 2027,
    'end_month'      => '2027-07',
    'as_of_month'    => 1,
    'budget_version' => 'initial', // Ska endast gälla 2027; 2026 i fönstret ska använda sin effektiva v2!
]);
$cfStackMonthly = $cfStackRes['charts']['monthly_cashflow'];
$cfStackByYm = [];
foreach ($cfStackMonthly as $cmRow) {
    $cfStackByYm[$cmRow['ym']] = $cmRow;
}

$nov26 = $cfStackByYm['2026-11'] ?? null;
$dec26 = $cfStackByYm['2026-12'] ?? null;
$jan27 = $cfStackByYm['2027-01'] ?? null;
$feb27 = $cfStackByYm['2027-02'] ?? null;
$jul27 = $cfStackByYm['2027-07'] ?? null;

$assert(
    count($cfStackMonthly) === 12
    && $cfStackMonthly[0]['ym'] === '2026-08'
    && $cfStackMonthly[11]['ym'] === '2027-07'
    && ($cfStackByYm['2026-08']['income_budget'] ?? null) === '85500.00'
    && ($cfStackByYm['2026-08']['expense_budget'] ?? null) === '65000.00',
    'Kassaflödesfönster över årsskifte (2026-08 – 2027-07) använder 2026:s reviderade v2-budget även när year=2027 och budget_version=initial'
);
$assert(
    $nov26 !== null && $dec26 !== null
    && $nov26['is_actual'] === true && $nov26['is_forecast'] === false && $nov26['is_current_month'] === false
    && $nov26['income_actual'] === '97200.00' && $nov26['income_budget'] === '85500.00'
    && $nov26['expense_actual'] === '58000.00' && $nov26['expense_budget'] === '65000.00'
    && $dec26['is_actual'] === true && $dec26['is_forecast'] === false && $dec26['is_current_month'] === false
    && $dec26['income_actual'] === '75000.00' && $dec26['income_budget'] === '85500.00'
    && $dec26['expense_actual'] === '73400.00' && $dec26['expense_budget'] === '65000.00',
    'Historiska månader (2026-11 & 2026-12) returnerar både exakt utfall och budget för stackade jämförelsestaplar'
);
$assert(
    $jan27 !== null
    && $jan27['is_actual'] === true && $jan27['is_forecast'] === false && $jan27['is_current_month'] === true
    && $jan27['income_actual'] === '0.00' && $jan27['expense_actual'] === '0.00'
    && $jan27['income_budget'] === '90000.00' && $jan27['expense_budget'] === '70000.00',
    'Innevarande månad (2027-01 med 0 kr utfall) har fulla budgetbelopp (90 000 / 70 000 kr) och is_current_month=true'
);
$assert(
    $feb27 !== null && $jul27 !== null
    && $feb27['is_forecast'] === true && $feb27['is_actual'] === false
    && $feb27['income_budget'] === '90000.00' && $feb27['expense_budget'] === '70000.00'
    && $jul27['is_forecast'] === true && $jul27['is_actual'] === false
    && $jul27['income_budget'] === '90000.00' && $jul27['expense_budget'] === '70000.00'
    && count($cfStackRes['charts']['cashflow_r12']) === 12,
    'Framtida prognosmånader (2027-02 – 2027-07) har budgetbelopp + is_forecast=true och cashflow_r12 är intakt (12 poster)'
);

Database::setConnection(null);

echo "\nResultat Fas 1.5 (v1.0.0): {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);

// -----------------------------------------------------------------------------
// In-memory SQLite-schema för Fas 1.5
// -----------------------------------------------------------------------------
function createPhase15TestDb(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec("CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, display_name TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE fx_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, base_currency TEXT NOT NULL, quote_currency TEXT NOT NULL, rate_date TEXT NOT NULL, rate TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE category_groups (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, name TEXT NOT NULL, flow_type TEXT NOT NULL, color_hex TEXT NOT NULL DEFAULT '#0F766E', sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, category_group_id INTEGER NOT NULL, name TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE categorization_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, pattern TEXT NOT NULL DEFAULT '', match_type TEXT NOT NULL DEFAULT 'CONTAINS', target_category_id INTEGER NOT NULL, always_review INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE budget_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, budget_year INTEGER NOT NULL, version_no INTEGER NOT NULL, effective_from_month INTEGER NOT NULL, label TEXT NOT NULL, note TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE budget_lines (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, budget_version_id INTEGER NOT NULL, category_id INTEGER NOT NULL, month_no INTEGER NOT NULL, amount_sek TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_category TEXT NOT NULL,
        institution TEXT NOT NULL,
        display_name TEXT NOT NULL,
        account_number_enc TEXT NULL,
        account_number_bidx TEXT NULL,
        account_number_masked TEXT NULL,
        currency TEXT NOT NULL DEFAULT 'SEK',
        opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
        opening_balance_date TEXT NULL,
        credit_limit_sek TEXT NULL,
        interest_rate_pct TEXT NULL,
        include_in_net_worth INTEGER NOT NULL DEFAULT 1,
        is_active INTEGER NOT NULL DEFAULT 1,
        owner_user_id INTEGER NULL,
        archived_at TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE account_access_grants (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, granted_to_user_id INTEGER NOT NULL, granted_by_user_id INTEGER NOT NULL, access_level TEXT NOT NULL DEFAULT 'READ_ONLY', created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NOT NULL DEFAULT 'SYSTEM', action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE account_balance_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, balance_sek TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'MANUAL', import_batch_id INTEGER NULL, note TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE reconciliation_checkpoints (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, checkpoint_date TEXT NOT NULL, expected_balance_sek TEXT NOT NULL, actual_balance_sek TEXT NOT NULL, difference_sek TEXT NOT NULL DEFAULT '0.00', status TEXT NOT NULL DEFAULT 'MATCHED', note TEXT NULL, created_by_user_id INTEGER NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE bank_transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        import_batch_id INTEGER NULL,
        booking_date TEXT NOT NULL,
        value_date TEXT NULL,
        description_clean TEXT NOT NULL,
        amount_sek TEXT NOT NULL,
        running_balance_sek TEXT NULL,
        intra_day_seq INTEGER NOT NULL DEFAULT 1,
        row_hash TEXT NOT NULL,
        category_id INTEGER NULL,
        categorization_source TEXT NOT NULL DEFAULT 'UNASSIGNED',
        review_status TEXT NOT NULL DEFAULT 'NEEDS_REVIEW',
        is_extraordinary INTEGER NOT NULL DEFAULT 0,
        extraordinary_note TEXT NULL,
        is_internal_transfer INTEGER NOT NULL DEFAULT 0,
        is_split INTEGER NOT NULL DEFAULT 0,
        raw_row_json TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE transaction_splits (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, bank_transaction_id INTEGER NOT NULL, category_id INTEGER NOT NULL, amount_sek TEXT NOT NULL, is_extraordinary INTEGER NOT NULL DEFAULT 0, extraordinary_note TEXT NULL, note TEXT NULL)");
    $pdo->exec("CREATE TABLE ai_categorization_suggestions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, bank_transaction_id INTEGER NOT NULL, suggested_category_id INTEGER NOT NULL, confidence_pct INTEGER NOT NULL, reason TEXT NULL, model_name TEXT NULL, status TEXT NOT NULL DEFAULT 'PENDING')");
    $pdo->exec("CREATE TABLE import_staging_rows (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, import_batch_id INTEGER NOT NULL, status TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE import_staging_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, status TEXT NOT NULL, expires_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE family_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, global_asset_id INTEGER NULL, parent_asset_id INTEGER NULL, isin TEXT NULL, ticker TEXT NULL, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'STOCK', currency TEXT NOT NULL DEFAULT 'SEK', is_active INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE transaction_type_mappings (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, scope_key TEXT NOT NULL, institution TEXT NOT NULL DEFAULT 'AVANZA', broker_type_raw TEXT NOT NULL, canonical_behavior_code TEXT NOT NULL, affects_quantity INTEGER NOT NULL DEFAULT 0, affects_cost_basis INTEGER NOT NULL DEFAULT 0, affects_cash INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE investment_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, import_batch_id INTEGER NULL, family_asset_id INTEGER NULL, transaction_date TEXT NOT NULL, settlement_date TEXT NULL, broker_type_raw TEXT NOT NULL, canonical_behavior_code TEXT NOT NULL, quantity TEXT NOT NULL DEFAULT '0', price_native TEXT NULL, amount_native TEXT NULL, amount_sek TEXT NOT NULL DEFAULT '0', fee_sek TEXT NOT NULL DEFAULT '0', tax_sek TEXT NOT NULL DEFAULT '0', fx_rate TEXT NOT NULL DEFAULT '1', currency TEXT NOT NULL DEFAULT 'SEK', intra_day_seq INTEGER NOT NULL DEFAULT 1, is_quarantined INTEGER NOT NULL DEFAULT 0)");
    $pdo->exec("CREATE TABLE position_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, family_asset_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, quantity TEXT NOT NULL, avg_cost_sek TEXT NOT NULL, market_price_native TEXT NOT NULL DEFAULT '0', fx_rate TEXT NOT NULL DEFAULT '1.000000', market_value_sek TEXT NOT NULL, unrealized_pnl_sek TEXT NOT NULL DEFAULT '0')");
    $pdo->exec("CREATE TABLE investment_performance_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NULL, snapshot_date TEXT NOT NULL, total_market_value_sek TEXT NOT NULL DEFAULT '0.00', total_cost_basis_sek TEXT NOT NULL DEFAULT '0.00', net_deposits_sek TEXT NOT NULL DEFAULT '0.00', realized_pnl_sek TEXT NOT NULL DEFAULT '0.00', unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00', dividends_sek TEXT NOT NULL DEFAULT '0.00', fees_sek TEXT NOT NULL DEFAULT '0.00', taxes_sek TEXT NOT NULL DEFAULT '0.00', twr_index TEXT NOT NULL DEFAULT '100.000000')");
    $pdo->exec("CREATE TABLE global_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, isin TEXT NULL, ticker TEXT NULL, currency TEXT NOT NULL DEFAULT 'SEK')");
    $pdo->exec("CREATE TABLE daily_prices (id INTEGER PRIMARY KEY AUTOINCREMENT, global_asset_id INTEGER NOT NULL, price_date TEXT NOT NULL, close_price TEXT NOT NULL, currency TEXT NOT NULL DEFAULT 'SEK', source TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE ai_usage_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NULL, workflow_type TEXT NOT NULL, model_name TEXT NULL, model_mode TEXT NULL, tokens_in INTEGER NOT NULL DEFAULT 0, tokens_out INTEGER NOT NULL DEFAULT 0, cost_usd TEXT NOT NULL, cost_sek TEXT NOT NULL, fx_usd_sek TEXT NOT NULL, latency_ms INTEGER NULL, status TEXT NOT NULL DEFAULT 'SUCCESS', error_code TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE chat_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, title TEXT NOT NULL DEFAULT 'Ny chatt', model_mode TEXT NOT NULL DEFAULT 'standard', total_cost_usd TEXT NOT NULL DEFAULT '0.000000', total_cost_sek TEXT NOT NULL DEFAULT '0.00', last_message_at TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE chat_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, chat_session_id INTEGER NOT NULL, role TEXT NOT NULL, content TEXT NOT NULL, charts_json TEXT NULL, follow_up_json TEXT NULL, model_used TEXT NULL, model_mode TEXT NULL, tokens_in INTEGER NOT NULL DEFAULT 0, tokens_out INTEGER NOT NULL DEFAULT 0, cost_usd TEXT NOT NULL DEFAULT '0.000000', cost_sek TEXT NOT NULL DEFAULT '0.00', created_at TEXT DEFAULT CURRENT_TIMESTAMP)");

    return $pdo;
}
