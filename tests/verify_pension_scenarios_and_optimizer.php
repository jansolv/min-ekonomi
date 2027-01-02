<?php

declare(strict_types=1);

/**
 * Verifieringstest för v2.24.0:
 *   1. Strikt egen-användar-isolering i Uttagsprognos (delade READ_ONLY-konton exkluderas alltid)
 *   2. Alternativa uttagsplaner (Scenarier): create/clone, override utan att röra Basplan,
 *      jämförelse mot Basplan (summary_kpis & diffs), rename, promote_to_base & delete
 *   3. AI-pensionsoptimerare (mockat MindStudio-svar): PiiScrubber, sanitering av ogiltiga
 *      AI-förslag, deterministisk bcmath-verifiering, loggning i ai_usage_logs & saveProposal()
 *
 * Körs med: php -d extension=pdo_sqlite tests/verify_pension_scenarios_and_optimizer.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Endast CLI.\n");
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Pension\PensionOptimizerService;
use MinEkonomi\Services\Pension\PensionPayoutProjectionService;
use MinEkonomi\Services\Pension\PensionScenarioService;

Config::loadArray([
    'app' => ['name' => 'Min Ekonomi', 'timezone' => 'Europe/Stockholm'],
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS'          => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY'          => 'base64:' . base64_encode(random_bytes(32)),
    ],
    'mindstudio' => [
        'api_key'         => 'test-key-not-real',
        'app_id'          => 'test-app-id',
        'api_base_url'    => 'https://api.mindstudio.ai/developer/v2',
        'usd_to_sek_rate' => 10.50,
        'workflows'       => [
            'optimize_pension_plan' => 'optimize_pension_plan',
        ],
    ],
]);

$passed = 0;
$failed = 0;

function ok(bool $cond, string $label, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [OK]   {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function okThrowsCode(callable $fn, int $expectedCode, string $label): void
{
    try {
        $fn();
        ok(false, $label, "Förväntade exception med kod {$expectedCode}, men inget kastades.");
    } catch (\Throwable $e) {
        $got = (int) $e->getCode();
        ok($got === $expectedCode, $label, "Fick kod {$got}: {$e->getMessage()}");
    }
}

function buildScenarioTestDb(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $pdo->exec("
        CREATE TABLE families (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL
        );
        CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT NOT NULL,
            display_name TEXT NOT NULL
        );
        CREATE TABLE family_memberships (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            role TEXT NOT NULL DEFAULT 'FAMILY_ADMIN',
            is_active INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE accounts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NOT NULL,
            account_category TEXT NOT NULL,
            owner_user_id INTEGER NULL,
            institution TEXT NOT NULL,
            display_name TEXT NOT NULL,
            account_number_masked TEXT NULL,
            opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
            opening_balance_date TEXT NULL,
            include_in_net_worth INTEGER NOT NULL DEFAULT 1,
            is_active INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE account_access_grants (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NOT NULL,
            account_id INTEGER NOT NULL,
            owner_user_id INTEGER NOT NULL,
            granted_to_user_id INTEGER NOT NULL,
            permission TEXT NOT NULL DEFAULT 'READ_ONLY',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE account_balance_snapshots (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NOT NULL,
            account_id INTEGER NOT NULL,
            snapshot_date TEXT NOT NULL,
            balance_sek TEXT NOT NULL,
            source TEXT NOT NULL DEFAULT 'MANUAL',
            import_batch_id INTEGER NULL,
            note TEXT NULL
        );
        CREATE TABLE pension_account_plans (
            account_id INTEGER PRIMARY KEY,
            family_id INTEGER NOT NULL,
            pension_category TEXT NOT NULL DEFAULT 'OCCUPATIONAL',
            pension_subtype TEXT NOT NULL DEFAULT 'FUND',
            expected_annual_return_pct TEXT NOT NULL DEFAULT '2.10',
            payout_start_month TEXT NULL,
            payout_duration_type TEXT NOT NULL DEFAULT 'LIFETIME',
            payout_duration_years INTEGER NULL,
            divisor_override TEXT NULL,
            fixed_monthly_payout_sek TEXT NULL,
            is_tax_free_payout INTEGER NOT NULL DEFAULT 0,
            contribution_mode TEXT NOT NULL DEFAULT 'NONE',
            contribution_monthly_sek TEXT NULL,
            contribution_salary_pct TEXT NULL,
            contribution_end_month TEXT NULL,
            target_monthly_pension_sek TEXT NULL,
            payout_schedule_json TEXT NULL,
            capital_fee_pct TEXT NOT NULL DEFAULT '0.000',
            fixed_annual_fee_sek TEXT NOT NULL DEFAULT '0.00',
            has_repayment_protection INTEGER NOT NULL DEFAULT 1,
            forecast_rate_pct TEXT NULL,
            guaranteed_monthly_sek TEXT NULL,
            payout_events_json TEXT NULL,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE pension_user_profiles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            birth_month TEXT NULL,
            monthly_gross_salary_sek TEXT NULL,
            work_end_month TEXT NULL,
            ibb_sek TEXT NOT NULL DEFAULT '86600.00',
            estimated_tax_rate_pct TEXT NULL,
            display_mode TEXT NOT NULL DEFAULT 'REAL',
            inflation_rate_pct TEXT NOT NULL DEFAULT '2.00',
            slr_rate_pct TEXT NOT NULL DEFAULT '2.50',
            target_retirement_age INTEGER NULL,
            municipal_tax_rate_pct TEXT NOT NULL DEFAULT '32.40',
            state_tax_threshold_sek TEXT NOT NULL DEFAULT '643100.00',
            pbb_sek TEXT NOT NULL DEFAULT '59600.00',
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (family_id, user_id)
        );
        CREATE TABLE pension_scenarios (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            description TEXT NULL,
            source_type TEXT NOT NULL DEFAULT 'MANUAL',
            work_end_month_override TEXT NULL,
            ai_rationale_json TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE pension_scenario_account_overrides (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            scenario_id INTEGER NOT NULL,
            account_id INTEGER NOT NULL,
            payout_start_month TEXT NULL,
            payout_duration_type TEXT NULL,
            payout_duration_years INTEGER NULL,
            custom_divisor TEXT NULL,
            payout_events_json TEXT NULL,
            payout_schedule_json TEXT NULL,
            rationale TEXT NULL,
            UNIQUE (scenario_id, account_id)
        );
        CREATE TABLE ai_usage_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NULL,
            user_id INTEGER NULL,
            workflow_type TEXT NOT NULL,
            model_name TEXT NULL,
            model_mode TEXT NULL,
            tokens_in INTEGER NOT NULL DEFAULT 0,
            tokens_out INTEGER NOT NULL DEFAULT 0,
            cost_usd TEXT NOT NULL DEFAULT '0.000000',
            cost_sek TEXT NOT NULL DEFAULT '0.00',
            fx_usd_sek TEXT NOT NULL DEFAULT '10.5000',
            latency_ms INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'SUCCESS',
            error_code TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE position_snapshots (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NOT NULL,
            account_id INTEGER NOT NULL,
            asset_id INTEGER NOT NULL,
            snapshot_date TEXT NOT NULL,
            quantity TEXT NOT NULL DEFAULT '0',
            market_value_sek TEXT NOT NULL DEFAULT '0.00'
        );
        CREATE TABLE family_assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NOT NULL,
            global_asset_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'ACTIVE'
        );
        CREATE TABLE global_assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            asset_type TEXT NOT NULL DEFAULT 'FUND',
            currency TEXT NOT NULL DEFAULT 'SEK',
            isin TEXT NULL
        );
        CREATE TABLE transactions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NOT NULL,
            account_id INTEGER NOT NULL,
            type TEXT NOT NULL,
            amount_sek TEXT NOT NULL DEFAULT '0.00'
        );
    ");

    $pdo->exec("
        INSERT INTO families (id, name) VALUES (1, 'Testfamiljen');
        INSERT INTO users (id, email, display_name) VALUES (1, 'anna@example.test', 'Anna'), (2, 'bjorn@example.test', 'Björn');
        INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1), (1, 2, 'FAMILY_MEMBER', 1);

        -- Björn äger ett stort pensionskonto och ger Anna READ_ONLY-fullmakt
        INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, account_number_masked, opening_balance_sek, opening_balance_date, include_in_net_worth, is_active)
        VALUES
          (10, 1, 'PENSION', 2, 'Alecta', 'Björns ITP2 19800101-1234', '****-9', '2000000.00', '2026-12-01', 1, 1),
          (20, 1, 'PENSION', 1, 'Pensionsmyndigheten', 'Inkomstpension 19650315-9876', '****-1', '1500000.00', '2026-12-01', 1, 1),
          (21, 1, 'PENSION', 1, 'SEB', 'Tjänstepension Fond SEB 5555-1234567', '****-2', '1200000.00', '2026-12-01', 1, 1),
          (22, 1, 'PENSION', 1, 'Avanza', 'Mitt ISK-spar anna@example.test', '****-3', '400000.00', '2026-12-01', 1, 1);

        INSERT INTO account_access_grants (family_id, account_id, owner_user_id, granted_to_user_id, permission)
        VALUES (1, 10, 2, 1, 'READ_ONLY');

        INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source)
        VALUES
          (1, 10, '2026-12-01', '2000000.00', 'MANUAL'),
          (1, 20, '2026-12-01', '1500000.00', 'MANUAL'),
          (1, 21, '2026-12-01', '1200000.00', 'MANUAL'),
          (1, 22, '2026-12-01', '400000.00', 'MANUAL');

        INSERT INTO pension_user_profiles (family_id, user_id, birth_month, monthly_gross_salary_sek, work_end_month, ibb_sek, display_mode, inflation_rate_pct, slr_rate_pct, target_retirement_age, municipal_tax_rate_pct, state_tax_threshold_sek, pbb_sek)
        VALUES (1, 1, '1965-03', '50000.00', '2030-03', '86600.00', 'REAL', '2.00', '2.50', 67, '32.40', '643100.00', '59600.00');

        INSERT INTO pension_account_plans (account_id, family_id, pension_category, pension_subtype, expected_annual_return_pct, payout_start_month, payout_duration_type, payout_duration_years, has_repayment_protection, is_tax_free_payout, capital_fee_pct)
        VALUES
          (10, 1, 'OCCUPATIONAL', 'FUND', '3.00', '2028-01', 'FIXED_YEARS', 5, 1, 0, '0.200'),
          (20, 1, 'PUBLIC', 'INCOME_PENSION', '1.60', '2030-04', 'LIFETIME', NULL, 1, 0, '0.000'),
          (21, 1, 'OCCUPATIONAL', 'FUND', '4.50', '2030-04', 'FIXED_YEARS', 5, 0, 0, '0.400'),
          (22, 1, 'PRIVATE', 'DEPOT', '5.00', '2030-04', 'FIXED_YEARS', 10, 1, 1, '0.000');
    ");

    return $pdo;
}

$pdo = buildScenarioTestDb();
Database::setConnection($pdo);

$ctxAnna = new TenantContext(
    userId: 1,
    email: 'anna@example.test',
    displayName: 'Anna',
    isSystemAdmin: false,
    activeFamilyId: 1,
    activeFamilyName: 'Testfamiljen',
    familyRole: 'FAMILY_ADMIN',
    idleTimeoutMinutes: 30,
    csrfToken: 'test-csrf-anna'
);
$ctxBjorn = new TenantContext(
    userId: 2,
    email: 'bjorn@example.test',
    displayName: 'Björn',
    isSystemAdmin: false,
    activeFamilyId: 1,
    activeFamilyName: 'Testfamiljen',
    familyRole: 'FAMILY_MEMBER',
    idleTimeoutMinutes: 30,
    csrfToken: 'test-csrf-bjorn'
);

$projSvc = new PensionPayoutProjectionService($pdo);
$scenSvc = new PensionScenarioService($pdo);

echo "=== 1. Strikt egen-användar-isolering i Uttagsprognos ===\n";
$annaProj = $projSvc->getProjection(1, 1, 2028, 2040, 2, '2026-12', 'REAL');
$annaAccIds = array_map(static fn (array $a): int => (int) $a['account_id'], $annaProj['accounts_plan']);
sort($annaAccIds);
ok($annaProj['strict_own_accounts_only'] === true, 'Prognos flaggar strict_own_accounts_only = true');
ok($annaAccIds === [20, 21, 22], 'Anna ser enbart sina egna konton [20,21,22] — Björns READ_ONLY-konto #10 exkluderas');

$bjornProj = $projSvc->getProjection(1, 2, 2028, 2040, 1, '2026-12', 'REAL');
$bjornAccIds = array_map(static fn (array $a): int => (int) $a['account_id'], $bjornProj['accounts_plan']);
ok($bjornAccIds === [10], 'Björn ser enbart sitt eget konto [10] trots owner_user_id=1');

echo "\n=== 2. Alternativa uttagsplaner (Scenarier) CRUD, jämförelse & promote ===\n";
$scen = $scenSvc->createOrCloneScenario($ctxAnna, [
    'name'                    => 'Långsammare uttag utan statlig skatt',
    'description'             => 'Testar 10 år på SEB och 25 % → 100 % på inkomstpension',
    'work_end_month_override' => '2030-06',
]);
$scenId = (int) $scen['id'];
ok($scenId > 0, 'Skapade nytt scenario med giltigt ID');

// Säkerställ att Björn inte kan läsa, ändra eller radera Annas scenario
okThrowsCode(static fn () => $scenSvc->getScenarioForUser(1, 2, $scenId), 403, 'Björn får 403 vid läsning av Annas scenario');
okThrowsCode(static fn () => $scenSvc->deleteScenario($ctxBjorn, $scenId), 403, 'Björn får 403 vid radering av Annas scenario');

// Uppdatera SEB (#21) i scenariot till 10 år + 12 månaders paus + ändrad avkastning (avkastning ska bara gå till basplan, uttag bara till scenario)
$projSvc->saveAccountPlan($ctxAnna, 21, [
    'scenario_id'                => $scenId,
    'pension_category'           => 'OCCUPATIONAL',
    'pension_subtype'            => 'FUND',
    'expected_annual_return_pct' => '4.50',
    'payout_start_month'         => '2030-04',
    'payout_duration_type'       => 'FIXED_YEARS',
    'payout_duration_years'      => 10,
    'payout_events'              => [['type' => 'PAUSE', 'start_month' => '2032-01', 'duration_months' => 12]],
]);

// Uppdatera Inkomstpension (#20) i scenariot med flerstegsschema 25 % -> 100 %
$projSvc->saveAccountPlan($ctxAnna, 20, [
    'scenario_id'                => $scenId,
    'pension_category'           => 'PUBLIC',
    'pension_subtype'            => 'INCOME_PENSION',
    'expected_annual_return_pct' => '1.60',
    'payout_start_month'         => '2030-04',
    'payout_duration_type'       => 'LIFETIME',
    'payout_schedule'            => [
        ['start_month' => '2030-04', 'payout_pct' => 25],
        ['start_month' => '2032-04', 'payout_pct' => 100],
    ],
]);

// Verifiera att Basplanen är HELT ORÖRD
$baseSebRow = $pdo->query('SELECT payout_duration_years, payout_events_json FROM pension_account_plans WHERE account_id = 21')->fetch();
ok((int) $baseSebRow['payout_duration_years'] === 5 && empty($baseSebRow['payout_events_json']), 'Basplanens SEB-konto (#21) är helt orört (fortfarande 5 år, inga pauser)');
$baseInkRow = $pdo->query('SELECT payout_schedule_json FROM pension_account_plans WHERE account_id = 20')->fetch();
ok(empty($baseInkRow['payout_schedule_json']), 'Basplanens Inkomstpension (#20) är helt orörd (inget flerstegsschema)');

// Jämför scenario mot Basplan
$cmpProj = $projSvc->getProjection(1, 1, 2030, 2042, null, '2026-12', 'REAL', $scenId, 'BASE');
ok($cmpProj['active_scenario'] !== null && (int) $cmpProj['active_scenario']['id'] === $scenId, 'Aktivt scenario returneras korrekt');
ok($cmpProj['comparison'] !== null && $cmpProj['comparison']['label'] === 'Basplan', 'comparison mot BASE returneras');
ok(
    DecimalMath::compare($cmpProj['summary_kpis']['total_net_payout_sek'], $cmpProj['comparison']['summary_kpis']['total_net_payout_sek'], 2) !== 0,
    'Scenario och Basplan ger skilda deterministiska totalsummor'
);
ok(count($cmpProj['comparison']['monthly_net_series']) === count($cmpProj['monthly_series']), 'Jämförelseserien matchar exakt samma antal månader');

// Rename scenario
$renamed = $scenSvc->renameScenario($ctxAnna, $scenId, ['name' => 'Optimerat namn']);
ok($renamed['name'] === 'Optimerat namn', 'renameScenario uppdaterade namnet korrekt');

echo "\n=== 3. AI-pensionsoptimerare (mockat MindStudio-svar, PII-tvätt & sanitering) ===\n";
$capturedPayload = null;
$mockTransport = static function (string $path, array $payload) use (&$capturedPayload): array {
    $capturedPayload = $payload;
    return [
        'success' => true,
        'result' => [
            'name'             => 'AI-förslag: Jämnare uttag',
            'strategy_summary' => 'Förlänger SEB till 12 år utan återbetalningsskydd och stegvis allmän pension.',
            'applied_rules'    => ['Utan återbetalningsskydd först', 'Undvik statlig skatt'],
            'work_end_month_override' => '2030-06',
            'account_overrides' => [
                // 1) Okänt account_id (ska ignoreras + varning)
                [
                    'account_id'            => 9999,
                    'payout_start_month'    => '2030-01',
                    'payout_duration_type'  => 'FIXED_YEARS',
                    'payout_duration_years' => 10,
                ],
                // 2) Ogiltig payout_pct=33 på PUBLIC + giltigt steg 50 % & 100 %
                [
                    'account_id'           => 20,
                    'payout_start_month'   => '2030-04',
                    'payout_duration_type' => 'LIFETIME',
                    'payout_schedule'      => [
                        ['start_month' => '2030-04', 'payout_pct' => 50],
                        ['start_month' => '2031-04', 'payout_pct' => 33],
                        ['start_month' => '2032-04', 'payout_pct' => 100],
                    ],
                    'rationale' => 'Deluttag 50 % i två år för lägre skatt.',
                ],
                // 3) För kort FIXED_YEARS=2 på tjänstepensionsförsäkring (ska klämmas till 5 år) + ogiltig förkortande EXTEND (ska avvisas)
                [
                    'account_id'            => 21,
                    'payout_start_month'    => '2030-04',
                    'payout_duration_type'  => 'FIXED_YEARS',
                    'payout_duration_years' => 2,
                    'payout_events'         => [
                        ['type' => 'PAUSE', 'start_month' => '2032-01', 'duration_months' => 6],
                        ['type' => 'EXTEND', 'effective_month' => '2031-01', 'new_remaining_years' => 1],
                    ],
                    'rationale' => 'Starta tidigt pga saknat återbetalningsskydd.',
                ],
            ],
        ],
        'billingCost' => 0.0025,
    ];
};

$mockClient = new MindStudioClient($pdo, $mockTransport);
$optSvc = new PensionOptimizerService($pdo, $mockClient);

$gen = $optSvc->generateProposal($ctxAnna, [
    'goal_description'   => 'Jämn nettoinkomst för anna@example.test 19650315-9876',
    'optimization_rules' => [
        'withdraw_no_repayment_protection_first' => true,
        'avoid_state_tax'                        => true,
        'preserve_tax_free_as_buffer'            => true,
        'defer_high_return_funds'                => false,
        'smooth_net_income'                      => true,
    ],
    'from_year' => 2030,
    'to_year'   => 2042,
    'as_of_ym'  => '2026-12',
]);

// Verifiera PII-tvätt i skickad kontext
$sentCtx = (string) ($capturedPayload['variables']['pension_context_json'] ?? '');
$sentGoal = (string) ($capturedPayload['variables']['user_goal'] ?? '');
ok($sentCtx !== '', 'MindStudio fick pension_context_json');
ok(!str_contains($sentCtx, '19650315-9876') && !str_contains($sentCtx, '19800101-1234'), 'Inga personnummer läckte i pension_context_json');
ok(!str_contains($sentCtx, '5555-1234567'), 'Inget kontonummer läckte i pension_context_json');
ok(!str_contains($sentCtx, 'anna@example.test') && !str_contains($sentGoal, 'anna@example.test'), 'Ingen e-post läckte i context eller user_goal');
ok(!str_contains($sentCtx, '"account_id":10'), 'Björns delade konto #10 skickades inte till AI-optimeraren');

// Verifiera sanitering av ogiltiga AI-förslag
$ovrByAcc = [];
foreach ($gen['proposal']['overrides'] as $ovr) {
    $ovrByAcc[(int) $ovr['account_id']] = $ovr;
}
ok(!isset($ovrByAcc[9999]), 'Okänt account_id=9999 filtrerades bort');
ok(count($ovrByAcc[20]['payout_schedule']) === 2, 'Ogiltig payout_pct=33 på PUBLIC filtrerades bort (2 giltiga steg kvar)');
ok((int) $ovrByAcc[21]['payout_duration_years'] === 5, 'För kort FIXED_YEARS=2 på tjänstepension klämdes till minst 5 år');
$hasExtendLeft = false;
foreach ($ovrByAcc[21]['payout_events'] as $ev) {
    if (($ev['type'] ?? '') === 'EXTEND') {
        $hasExtendLeft = true;
    }
}
ok(!$hasExtendLeft, 'Förkortande EXTEND-händelse (1 år) avvisades av saniteringen');
ok(count($gen['proposal']['warnings']) >= 3, 'Saniteringen loggade tydliga varningar', 'warnings=' . count($gen['proposal']['warnings']));

// Verifiera deterministisk PHP-simulering & ai_usage_logs
ok(isset($gen['comparison']['baseline_kpis']['avg_monthly_net_sek']) && isset($gen['comparison']['proposed_kpis']['avg_monthly_net_sek']), 'Deterministiska jämförelse-KPI:er beräknades i PHP');
$logCnt = (int) $pdo->query("SELECT COUNT(*) FROM ai_usage_logs WHERE workflow_type = 'PENSION_OPTIMIZE'")->fetchColumn();
ok($logCnt === 1, 'MindStudio-anropet loggades i ai_usage_logs som PENSION_OPTIMIZE');

// Verifiera saveProposal() -> skapar AI_OPTIMIZER-scenario + overrides
$savedAi = $optSvc->saveProposal($ctxAnna, [
    'name'                    => 'Sparat AI-förslag',
    'description'             => $gen['proposal']['description'],
    'work_end_month_override' => $gen['proposal']['work_end_month_override'],
    'overrides'               => $gen['proposal']['overrides'],
    'ai_rationale'            => [
        'strategy_summary' => $gen['proposal']['strategy_summary'],
        'applied_rules'    => $gen['proposal']['applied_rules'],
        'warnings'         => $gen['proposal']['warnings'],
    ],
]);
$savedAiId = (int) $savedAi['id'];
ok($savedAiId > 0 && $savedAi['source_type'] === 'AI_OPTIMIZER', 'saveProposal() sparade scenario med source_type=AI_OPTIMIZER');
$savedOvrCnt = (int) $pdo->query("SELECT COUNT(*) FROM pension_scenario_account_overrides WHERE scenario_id = {$savedAiId}")->fetchColumn();
ok($savedOvrCnt === 2, 'Två kontospecifika AI-overrides sparades i pension_scenario_account_overrides');

// promote_to_base kopierar uttag men bevarar grunddata (t.ex. has_repayment_protection=0, capital_fee_pct=0.400)
$scenSvc->promoteToBase($ctxAnna, $scenId);
$afterPromote = $pdo->query('SELECT payout_duration_years, expected_annual_return_pct, has_repayment_protection, capital_fee_pct FROM pension_account_plans WHERE account_id = 21')->fetch();
ok((int) $afterPromote['payout_duration_years'] === 10, 'promoteToBase kopierade payout_duration_years=10 till Basplanen');
ok(DecimalMath::compare((string) $afterPromote['expected_annual_return_pct'], '4.50', 2) === 0, 'promoteToBase bevarade expected_annual_return_pct=4.50');
ok((int) $afterPromote['has_repayment_protection'] === 0 && DecimalMath::compare((string) $afterPromote['capital_fee_pct'], '0.400', 3) === 0, 'promoteToBase bevarade återbetalningsskydd och kapitalavgift');

// deleteScenario
$scenSvc->deleteScenario($ctxAnna, $scenId);
$leftCnt = (int) $pdo->query("SELECT COUNT(*) FROM pension_scenarios WHERE id = {$scenId}")->fetchColumn();
ok($leftCnt === 0, 'deleteScenario raderade scenariot korrekt');

echo "\n=== 4. Regressionstest: MySQL 2006 / Database::reset() under MindStudio-anrop (v2.24.1) ===\n";

final class GoneAwaySimulatingPdo extends PDO
{
    public bool $goneAway = false;
    public int $queriesAfterReset = 0;
    public int $totalQueries = 0;

    public function markGoneAway(): void
    {
        $this->goneAway = true;
    }

    private function guardOrCount(): void
    {
        $this->totalQueries++;
        if ($this->goneAway) {
            $this->queriesAfterReset++;
            $ex = new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', 2006);
            $ex->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
            throw $ex;
        }
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->guardOrCount();
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        $this->guardOrCount();
        if ($fetchMode === null) {
            return parent::query($query);
        }
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->guardOrCount();
        return parent::exec($statement);
    }
}

$tmpSqliteFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'min_ekonomi_opt_reconnect_' . uniqid('', true) . '.sqlite';
try {
    $pdo1 = new GoneAwaySimulatingPdo('sqlite:' . $tmpSqliteFile, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    // Kopiera schema och syntetiska testrader till filbaserad SQLite
    $pdo1->exec("
        CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL);
        CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, display_name TEXT NOT NULL);
        CREATE TABLE family_memberships (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'FAMILY_ADMIN', is_active INTEGER NOT NULL DEFAULT 1);
        CREATE TABLE accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_category TEXT NOT NULL, owner_user_id INTEGER NULL, institution TEXT NOT NULL, display_name TEXT NOT NULL, account_number_masked TEXT NULL, opening_balance_sek TEXT NOT NULL DEFAULT '0.00', opening_balance_date TEXT NULL, include_in_net_worth INTEGER NOT NULL DEFAULT 1, is_active INTEGER NOT NULL DEFAULT 1);
        CREATE TABLE account_access_grants (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, owner_user_id INTEGER NOT NULL, granted_to_user_id INTEGER NOT NULL, permission TEXT NOT NULL DEFAULT 'READ_ONLY', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
        CREATE TABLE account_balance_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, balance_sek TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'MANUAL', import_batch_id INTEGER NULL, note TEXT NULL);
        CREATE TABLE pension_account_plans (account_id INTEGER PRIMARY KEY, family_id INTEGER NOT NULL, pension_category TEXT NOT NULL DEFAULT 'OCCUPATIONAL', pension_subtype TEXT NOT NULL DEFAULT 'FUND', expected_annual_return_pct TEXT NOT NULL DEFAULT '2.10', payout_start_month TEXT NULL, payout_duration_type TEXT NOT NULL DEFAULT 'LIFETIME', payout_duration_years INTEGER NULL, divisor_override TEXT NULL, fixed_monthly_payout_sek TEXT NULL, is_tax_free_payout INTEGER NOT NULL DEFAULT 0, contribution_mode TEXT NOT NULL DEFAULT 'NONE', contribution_monthly_sek TEXT NULL, contribution_salary_pct TEXT NULL, contribution_end_month TEXT NULL, target_monthly_pension_sek TEXT NULL, payout_schedule_json TEXT NULL, capital_fee_pct TEXT NOT NULL DEFAULT '0.000', fixed_annual_fee_sek TEXT NOT NULL DEFAULT '0.00', has_repayment_protection INTEGER NOT NULL DEFAULT 1, forecast_rate_pct TEXT NULL, guaranteed_monthly_sek TEXT NULL, payout_events_json TEXT NULL, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
        CREATE TABLE pension_user_profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, birth_month TEXT NULL, monthly_gross_salary_sek TEXT NULL, work_end_month TEXT NULL, ibb_sek TEXT NOT NULL DEFAULT '86600.00', estimated_tax_rate_pct TEXT NULL, display_mode TEXT NOT NULL DEFAULT 'REAL', inflation_rate_pct TEXT NOT NULL DEFAULT '2.00', slr_rate_pct TEXT NOT NULL DEFAULT '2.50', target_retirement_age INTEGER NULL, municipal_tax_rate_pct TEXT NOT NULL DEFAULT '32.40', state_tax_threshold_sek TEXT NOT NULL DEFAULT '643100.00', pbb_sek TEXT NOT NULL DEFAULT '59600.00', updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE (family_id, user_id));
        CREATE TABLE pension_scenarios (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, name TEXT NOT NULL, description TEXT NULL, source_type TEXT NOT NULL DEFAULT 'MANUAL', work_end_month_override TEXT NULL, ai_rationale_json TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
        CREATE TABLE pension_scenario_account_overrides (id INTEGER PRIMARY KEY AUTOINCREMENT, scenario_id INTEGER NOT NULL, account_id INTEGER NOT NULL, payout_start_month TEXT NULL, payout_duration_type TEXT NULL, payout_duration_years INTEGER NULL, custom_divisor TEXT NULL, payout_events_json TEXT NULL, payout_schedule_json TEXT NULL, rationale TEXT NULL, UNIQUE (scenario_id, account_id));
        CREATE TABLE ai_usage_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, workflow_type TEXT NOT NULL, model_name TEXT NULL, model_mode TEXT NULL, tokens_in INTEGER NOT NULL DEFAULT 0, tokens_out INTEGER NOT NULL DEFAULT 0, cost_usd TEXT NOT NULL DEFAULT '0.000000', cost_sek TEXT NOT NULL DEFAULT '0.00', fx_usd_sek TEXT NOT NULL DEFAULT '10.5000', latency_ms INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'SUCCESS', error_code TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
        CREATE TABLE position_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, asset_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, quantity TEXT NOT NULL DEFAULT '0', market_value_sek TEXT NOT NULL DEFAULT '0.00');
        CREATE TABLE family_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, global_asset_id INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'ACTIVE');
        CREATE TABLE global_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'FUND', currency TEXT NOT NULL DEFAULT 'SEK', isin TEXT NULL);
        CREATE TABLE transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, type TEXT NOT NULL, amount_sek TEXT NOT NULL DEFAULT '0.00');

        INSERT INTO families (id, name) VALUES (1, 'Testfamiljen');
        INSERT INTO users (id, email, display_name) VALUES (1, 'anna@example.test', 'Anna');
        INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1);
        INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date, include_in_net_worth, is_active)
        VALUES (21, 1, 'PENSION', 1, 'SEB', 'Tjänstepension Fond', '1200000.00', '2026-12-01', 1, 1);
        INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source)
        VALUES (1, 21, '2026-12-01', '1200000.00', 'MANUAL');
        INSERT INTO pension_user_profiles (family_id, user_id, birth_month, monthly_gross_salary_sek, work_end_month, ibb_sek, display_mode)
        VALUES (1, 1, '1965-03', '50000.00', '2030-03', '86600.00', 'REAL');
        INSERT INTO pension_account_plans (account_id, family_id, pension_category, pension_subtype, expected_annual_return_pct, payout_start_month, payout_duration_type, payout_duration_years)
        VALUES (21, 1, 'OCCUPATIONAL', 'FUND', '4.50', '2030-04', 'FIXED_YEARS', 5);
    ");

    Database::setConnection($pdo1);
    $pdo2 = null;

    // Produktionsliknande koppling med $pdo = null i samtliga tjänster
    $reconnectTransport = static function (string $path, array $payload) use ($pdo1, &$pdo2, $tmpSqliteFile): array {
        // Simulera att gamla PDO-anslutningen dog under ett 66,6 s MindStudio-anrop
        $pdo1->markGoneAway();
        Database::reset();
        $pdo2 = new GoneAwaySimulatingPdo('sqlite:' . $tmpSqliteFile, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        Database::setConnection($pdo2);

        return [
            'success' => true,
            'result'  => [
                'name'              => 'Återansluten AI-plan',
                'strategy_summary'  => 'Verifierar att både AI-logg och PHP-simulering använder ny PDO.',
                'account_overrides' => [
                    [
                        'account_id'            => 21,
                        'payout_start_month'    => '2030-04',
                        'payout_duration_type'  => 'FIXED_YEARS',
                        'payout_duration_years' => 10,
                        'rationale'             => 'Förlängt uttag efter reconnect.',
                    ],
                ],
            ],
            'billingCost' => 0.0015,
        ];
    };

    $liveOptSvc = new PensionOptimizerService(null, new MindStudioClient(null, $reconnectTransport));
    $genLive = $liveOptSvc->generateProposal($ctxAnna, [
        'goal_description' => 'Undvik statlig skatt efter långt AI-anrop',
        'from_year'        => 2030,
        'to_year'          => 2042,
        'as_of_ym'         => '2026-12',
    ]);

    ok($pdo1->queriesAfterReset === 0, 'Gamla PDO-instansen ($pdo1) fick 0 anrop efter Database::reset()');
    ok($pdo2 instanceof GoneAwaySimulatingPdo && $pdo2->totalQueries > 0, 'Nya PDO-instansen ($pdo2) användes efter Database::reset()');
    $logCnt2 = (int) $pdo2->query("SELECT COUNT(*) FROM ai_usage_logs WHERE workflow_type = 'PENSION_OPTIMIZE'")->fetchColumn();
    ok($logCnt2 === 1, 'AiUsageLogger::log() skrev PENSION_OPTIMIZE via ny PDO ($pdo2) utan felkod 2006');
    ok(isset($genLive['comparison']['proposed_kpis']['avg_monthly_net_sek']), 'PensionPayoutProjectionService simulerade klart via ny PDO ($pdo2)');

    // Även efterföljande saveProposal() på samma tjänstinstans ska använda $pdo2
    $savedLive = $liveOptSvc->saveProposal($ctxAnna, [
        'name'      => 'Sparad efter reconnect',
        'overrides' => $genLive['proposal']['overrides'],
    ]);
    ok((int) ($savedLive['id'] ?? 0) > 0 && $pdo1->queriesAfterReset === 0, 'saveProposal() på samma PensionOptimizerService-instans använde ny PDO ($pdo2)');
} finally {
    Database::setConnection($pdo);
    if (is_file($tmpSqliteFile)) {
        @unlink($tmpSqliteFile);
    }
}

echo "\n=== 5. Regressionstest: MindStudio optimizer_result, fenced JSON, save_proposal & tomhets-spärr (v2.24.2) ===\n";
$pdo->exec("
    INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date, include_in_net_worth, is_active)
    VALUES
      (30, 1, 'PENSION', 1, 'Pensionsmyndigheten', 'Inkomstpension v2242', '1000000.00', '2026-12-01', 1, 1),
      (31, 1, 'PENSION', 1, 'Alecta', 'Tjänstepension v2242', '1500000.00', '2026-12-01', 1, 1);
    INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source)
    VALUES
      (1, 30, '2026-12-01', '1000000.00', 'MANUAL'),
      (1, 31, '2026-12-01', '1500000.00', 'MANUAL');
    INSERT INTO pension_account_plans (account_id, family_id, pension_category, pension_subtype, expected_annual_return_pct, payout_start_month, payout_duration_type, payout_duration_years)
    VALUES
      (30, 1, 'PUBLIC', 'INCOME_PENSION', '0.00', '2027-06', 'LIFETIME', NULL),
      (31, 1, 'OCCUPATIONAL', 'FUND', '3.00', '2028-06', 'FIXED_YEARS', 5);
    -- Stäng av övriga testkonton i #20-#22 tillfälligt så vi kan isolera första uttagsår 2027 -> 2028
    UPDATE accounts SET is_active = 0 WHERE id IN (20, 21, 22);
");

$baseCheck = $projSvc->getProjection(1, 1, 2027, 2040, null, '2026-12', 'REAL');
ok((int) ($baseCheck['summary_kpis']['first_payout_year'] ?? 0) === 2027, 'Basplanens första uttagsår är 2027');

$payloadObj = [
    'name'             => 'Test 1',
    'strategy_summary' => 'Flyttar allmän pension från 2027-06 till 2028-06 och tjänstepension till 2033-06 på 20 år.',
    'applied_rules'    => ['Undvik statlig skatt'],
    'account_overrides' => [
        [
            'account_id'            => 30,
            'payout_start_month'    => '2028-06',
            'payout_duration_type'  => 'LIFETIME',
            'payout_duration_years' => null,
            'payout_schedule'       => [['start_month' => '2028-06', 'payout_pct' => 100]],
            'payout_events'         => [],
            'rationale'             => 'Flytta allmän pension ett år framåt.',
        ],
        [
            'account_id'            => 31,
            'payout_start_month'    => '2033-06',
            'payout_duration_type'  => 'FIXED_YEARS',
            'payout_duration_years' => 20,
            'payout_events'         => [],
            'payout_schedule'       => [],
            'rationale'             => 'Flytta tjänstepension till 2033-06 över 20 år.',
        ],
    ],
];

// 5a. MindStudio returnerar result.optimizer_result som objekt/array
$optObj = new PensionOptimizerService($pdo, new MindStudioClient($pdo, static fn (): array => [
    'success'     => true,
    'result'      => ['optimizer_result' => $payloadObj],
    'billingCost' => 0.0020,
]));
$resObj = $optObj->generateProposal($ctxAnna, [
    'goal_description' => 'Flytta uttag framåt',
    'from_year'        => 2027,
    'to_year'          => 2040,
    'as_of_ym'         => '2026-12',
]);
ok(count($resObj['proposal']['account_overrides'] ?? []) === 2, '5a: optimizer_result (objekt) gav exakt 2 account_overrides');
ok((int) ($resObj['comparison']['baseline_kpis']['first_payout_year'] ?? 0) === 2027, '5a: förhandsvisningens Basplan startar 2027');
ok((int) ($resObj['comparison']['proposed_kpis']['first_payout_year'] ?? 0) === 2028, '5a: förhandsvisningens AI-förslag startar 2028');
ok(DecimalMath::compare($resObj['comparison']['diffs']['total_net_payout_diff_sek'], '0.00', 2) !== 0, '5a: KPI-diff mot Basplan är ej 0,00 kr');

// 5b. MindStudio returnerar result.optimizer_result som ```json```-kodblocksträng
$fencedJson = "Här är förslaget:\n```json\n" . json_encode($payloadObj, JSON_UNESCAPED_UNICODE) . "\n```";
$optStr = new PensionOptimizerService($pdo, new MindStudioClient($pdo, static fn (): array => [
    'success'     => true,
    'result'      => ['optimizer_result' => $fencedJson],
    'billingCost' => 0.0020,
]));
$resStr = $optStr->generateProposal($ctxAnna, [
    'goal_description' => 'Flytta uttag framåt (sträng)',
    'from_year'        => 2027,
    'to_year'          => 2040,
    'as_of_ym'         => '2026-12',
]);
ok(count($resStr['proposal']['account_overrides'] ?? []) === 2, '5b: optimizer_result (fenced JSON-sträng) gav exakt 2 account_overrides');
ok((int) ($resStr['comparison']['proposed_kpis']['first_payout_year'] ?? 0) === 2028, '5b: fenced JSON-förslag startar 2028');

// 5c. save_proposal -> pension_scenario_account_overrides -> getProjection(scenario_id, 'BASE')
$savedTest1 = $optObj->saveProposal($ctxAnna, [
    'name'              => 'Test 1',
    'description'       => $resObj['proposal']['description'],
    'account_overrides' => $resObj['proposal']['account_overrides'],
]);
$test1Id = (int) ($savedTest1['id'] ?? 0);
ok((int) ($savedTest1['saved_overrides_count'] ?? 0) === 2, '5c: saveProposal returnerade saved_overrides_count === 2');
$test1DbCnt = (int) $pdo->query("SELECT COUNT(*) FROM pension_scenario_account_overrides WHERE scenario_id = {$test1Id}")->fetchColumn();
ok($test1DbCnt === 2, '5c: 2 rader sparades i pension_scenario_account_overrides');

$test1Proj = $projSvc->getProjection(1, 1, 2027, 2040, null, '2026-12', 'REAL', $test1Id, 'BASE');
$test1ByYr = [];
foreach ($test1Proj['yearly_summary'] as $ys) {
    $test1ByYr[(int) $ys['year']] = $ys;
}
ok((int) ($test1Proj['summary_kpis']['first_payout_year'] ?? 0) === 2028, '5c: sparat scenario Test 1 har first_payout_year === 2028');
ok(DecimalMath::compare((string) ($test1ByYr[2027]['annual_total_sek'] ?? '0.00'), '0.00', 2) === 0, '5c: Test 1 betalar ut 0,00 kr under 2027');
ok((int) ($test1Proj['comparison']['summary_kpis']['first_payout_year'] ?? 0) === 2027, '5c: jämförelse-Basplan har fortfarande first_payout_year === 2027');
ok(DecimalMath::compare($test1Proj['comparison']['diffs']['total_net_payout_diff_sek'], '0.00', 2) !== 0, '5c: Test 1 skiljer sig tydligt från Basplan i KPI-diff');

// 5d. Säkerhetsspärr mot tyst tomhet (422)
$optEmpty = new PensionOptimizerService($pdo, new MindStudioClient($pdo, static fn (): array => [
    'success'     => true,
    'result'      => ['unknown_key' => ['foo' => 'bar']],
    'billingCost' => 0.0010,
]));
okThrowsCode(static function () use ($optEmpty, $ctxAnna): void {
    $optEmpty->generateProposal($ctxAnna, [
        'goal_description' => 'Tomt svar ska stoppas',
        'from_year'        => 2027,
        'to_year'          => 2040,
        'as_of_ym'         => '2026-12',
    ]);
}, 422, '5d: 0 giltiga account_overrides kastar RuntimeException med kod 422 (aldrig tyst Basplan)');

// Återställ testkonton
$pdo->exec('UPDATE accounts SET is_active = 1 WHERE id IN (20, 21, 22)');

echo "\n=== 6. Rekursiv uppackning unwrapOptimizerPayload() (v2.24.3) ===\n";
$sampleOverrides = [
    [
        'account_id'            => 20,
        'payout_start_month'    => '2030-06',
        'payout_duration_type'  => 'LIFETIME',
        'payout_duration_years' => null,
        'payout_schedule'       => [['start_month' => '2030-06', 'payout_pct' => 100]],
    ],
];
$baseInner = ['suggested_plan_name' => 'Smart Plan 2030', 'account_overrides' => $sampleOverrides];
$baseInnerJson = json_encode($baseInner, JSON_UNESCAPED_UNICODE);

// 6a. JSON-sträng under optimizer_result + suggested_plan_name
$u1 = $optObj->unwrapOptimizerPayload(['optimizer_result' => $baseInnerJson]);
ok(
    isset($u1['account_overrides']) && count($u1['account_overrides']) === 1 && ($u1['suggested_plan_name'] ?? '') === 'Smart Plan 2030',
    '6a: JSON-sträng under optimizer_result packas upp korrekt'
);

// 6b. Dubbelt inlindad array
$u2 = $optObj->unwrapOptimizerPayload(['optimizer_result' => ['optimizer_result' => ['account_overrides' => $sampleOverrides]]]);
ok(isset($u2['account_overrides']) && count($u2['account_overrides']) === 1, '6b: dubbelt inlindad optimizer_result-array packas upp korrekt');

// 6c. Strängifierad dubbelinlindning
$u3 = $optObj->unwrapOptimizerPayload(['optimizer_result' => json_encode(['optimizer_result' => ['account_overrides' => $sampleOverrides]])]);
ok(isset($u3['account_overrides']) && count($u3['account_overrides']) === 1, '6c: strängifierad dubbelinlindning packas upp korrekt');

// 6d. Markdown-kodblock
$u4 = $optObj->unwrapOptimizerPayload(['optimizer_result' => "```json\n" . json_encode(['account_overrides' => $sampleOverrides]) . "\n```"]);
ok(isset($u4['account_overrides']) && count($u4['account_overrides']) === 1, '6d: markdown-kodblock (```json```) packas upp korrekt');

// 6e. Dubbelkodad JSON-sträng (json_encode av JSON-sträng)
$doubleEncoded = json_encode($baseInnerJson, JSON_UNESCAPED_UNICODE);
$optDouble = new PensionOptimizerService($pdo, new MindStudioClient($pdo, static fn (): array => [
    'success'     => true,
    'result'      => ['optimizer_result' => $doubleEncoded],
    'billingCost' => 0.0010,
]));
$resDouble = $optDouble->generateProposal($ctxAnna, [
    'goal_description' => 'Testa dubbelkodad JSON-sträng',
    'from_year'        => 2028,
    'to_year'          => 2040,
    'as_of_ym'         => '2026-12',
]);
ok(
    count($resDouble['proposal']['account_overrides'] ?? []) === 1
        && ($resDouble['proposal']['name'] ?? '') === 'Smart Plan 2030',
    '6e: dubbelkodad JSON-sträng via generateProposal() ger 1 override & suggested_plan_name'
);

echo "\n=== 7. Valfritt work_end_month, user_goal_prompt & approx_monthly_gross_sek (v2.24.5) ===\n";
$pdo->exec("
    INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date, include_in_net_worth, is_active)
    VALUES (32, 1, 'PENSION', 1, 'Alecta', 'ITP2 Förmånsbestämd v2245', '0.00', '2026-12-01', 1, 1);
    INSERT INTO pension_account_plans (account_id, family_id, pension_category, pension_subtype, expected_annual_return_pct, payout_start_month, payout_duration_type, fixed_monthly_payout_sek)
    VALUES (32, 1, 'OCCUPATIONAL', 'DEFINED_BENEFIT', '0.00', '2030-04', 'LIFETIME', '5500.00');
");
$capturedVars7 = null;
$opt7 = new PensionOptimizerService($pdo, new MindStudioClient($pdo, static function (string $path, array $payload) use (&$capturedVars7): array {
    $capturedVars7 = is_array($payload['variables'] ?? null) ? $payload['variables'] : [];
    return [
        'success'     => true,
        'result'      => [
            'optimizer_result' => [
                'name'              => 'Riktvärdesplan',
                'account_overrides' => [
                    [
                        'account_id'            => 20,
                        'payout_start_month'    => '2030-04',
                        'payout_duration_type'  => 'LIFETIME',
                        'payout_schedule'       => [['start_month' => '2030-04', 'payout_pct' => 50]],
                    ],
                ],
            ],
        ],
        'billingCost' => 0.0010,
    ];
}));
$res7 = $opt7->generateProposal($ctxAnna, [
    'goal_description'   => 'Testa tom sista arbetsmånad',
    'optimization_rules' => ['work_end_month' => null],
    'from_year'          => 2028,
    'to_year'            => 2040,
    'as_of_ym'           => '2026-12',
]);
$ctx7 = json_decode((string) ($capturedVars7['pension_context_json'] ?? '{}'), true);
$accs7 = [];
foreach ($ctx7['accounts'] ?? [] as $a7) {
    $accs7[(int) $a7['account_id']] = $a7;
}
ok(
    ($capturedVars7['user_goal'] ?? '') === 'Testa tom sista arbetsmånad'
        && ($capturedVars7['user_goal_prompt'] ?? '') === 'Testa tom sista arbetsmånad',
    '7a: både user_goal och user_goal_prompt skickades till MindStudio'
);
$expectedProfWorkEnd = (string) $pdo->query('SELECT work_end_month FROM pension_user_profiles WHERE family_id = 1 AND user_id = 1')->fetchColumn();
ok(
    $res7['proposal']['work_end_month_override'] === null
        && ($ctx7['profile']['work_end_month'] ?? null) === $expectedProfWorkEnd
        && $expectedProfWorkEnd !== '',
    "7b: work_end_month = null faller tillbaka på profilens sparade work_end_month ({$expectedProfWorkEnd})"
);
ok(
    ($accs7[20]['repayment_protection_applicable'] ?? true) === false
        && isset($accs7[20]['approx_monthly_gross_sek']['at_25pct'], $accs7[20]['approx_monthly_gross_sek']['at_50pct'], $accs7[20]['approx_monthly_gross_sek']['at_75pct'], $accs7[20]['approx_monthly_gross_sek']['at_100pct'])
        && DecimalMath::compare((string) $accs7[20]['approx_monthly_gross_sek']['at_100pct'], '0.00', 2) > 0,
    '7c: PUBLIC-konto har repayment_protection_applicable=false och approx_monthly_gross_sek (25/50/75/100 %)'
);
ok(
    ($accs7[21]['repayment_protection_applicable'] ?? false) === true
        && isset($accs7[21]['approx_monthly_gross_sek']['if_5_years'], $accs7[21]['approx_monthly_gross_sek']['if_10_years'], $accs7[21]['approx_monthly_gross_sek']['if_15_years'], $accs7[21]['approx_monthly_gross_sek']['if_20_years'], $accs7[21]['approx_monthly_gross_sek']['if_lifetime']),
    '7d: kapitalbaserat OCCUPATIONAL-konto har repayment_protection_applicable=true och 5/10/15/20/lifetime-riktvärden'
);
ok(
    ($accs7[32]['repayment_protection_applicable'] ?? true) === false
        && ($accs7[32]['approx_monthly_gross_sek']['monthly_sek'] ?? null) === '5500.00',
    '7e: DEFINED_BENEFIT-konto har monthly_sek=5500.00 och repayment_protection_applicable=false'
);

echo "\n========================================\n";
echo "RESULTAT: {$passed} OK, {$failed} FAIL\n";
echo "========================================\n";
exit($failed > 0 ? 1 : 0);
