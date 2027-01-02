<?php

declare(strict_types=1);

/**
 * Verifieringstest för svensk pensionskalkylator (v2.23.0):
 *   1. Avkastningsskatt (SLR = 2,5 % & golv 0,5 %, PUBLIC = 0, ISK fribelopp 300 000 kr)
 *   2. Förhöjt grundavdrag vid riktålder & +20 % statlig skatt över skiktgräns
 *   3. Realt vs. Nominellt exakt enligt (1,02)^t
 *   4. Kapitalavgift, fast årsavgift & åldersbaserad arvsvinst (avbockat återbetalningsskydd)
 *   5. 2025 års regler: PAUSE (0 kr, kapitalet växer, slutmånad flyttas) & EXTEND (422 vid förkortning)
 *   6. Traditionell prognosränta & garantigolv + importskydd vid ny PENSION_SNAPSHOT-import
 *
 * Körs med: php -d extension=pdo_sqlite tests/verify_pension_tax_and_rules.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Endast CLI.\n");
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Import\CanonicalImportDispatcher;
use MinEkonomi\Services\Pension\PensionPayoutProjectionService;
use MinEkonomi\Services\Pension\SwedishPensionTaxService;

Config::loadArray([
    'app' => ['name' => 'Min Ekonomi', 'timezone' => 'Europe/Stockholm'],
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS'          => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY'          => 'base64:' . base64_encode(random_bytes(32)),
    ],
]);

$passed = 0;
$failed = 0;

function check(bool $cond, string $label, string $detail = ''): void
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

function makeFullTestDb(): PDO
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
        CREATE TABLE import_batches (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NOT NULL,
            account_id INTEGER NULL,
            import_profile_id INTEGER NULL,
            source_type TEXT NOT NULL,
            original_filename TEXT NOT NULL,
            file_hash_sha256 TEXT NULL,
            status TEXT NOT NULL DEFAULT 'COMMITTED',
            total_rows INTEGER NOT NULL DEFAULT 0,
            inserted_new INTEGER NOT NULL DEFAULT 0,
            skipped_duplicates INTEGER NOT NULL DEFAULT 0,
            skipped_ignored_accounts INTEGER NOT NULL DEFAULT 0,
            quarantined_rows INTEGER NOT NULL DEFAULT 0,
            summary_json TEXT NULL,
            uploaded_by_user_id INTEGER NOT NULL,
            committed_at TEXT NULL,
            rolled_back_at TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE global_assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_type TEXT NOT NULL,
            name TEXT NOT NULL,
            isin TEXT NULL,
            ticker TEXT NULL,
            currency TEXT NOT NULL DEFAULT 'SEK'
        );
        CREATE TABLE family_assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NOT NULL,
            global_asset_id INTEGER NULL,
            name TEXT NOT NULL,
            isin TEXT NULL,
            currency TEXT NOT NULL DEFAULT 'SEK',
            status TEXT NOT NULL DEFAULT 'ACTIVE'
        );
        CREATE TABLE position_snapshots (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            family_id INTEGER NOT NULL,
            account_id INTEGER NOT NULL,
            family_asset_id INTEGER NOT NULL,
            snapshot_date TEXT NOT NULL,
            quantity TEXT NOT NULL,
            avg_cost_sek TEXT NOT NULL DEFAULT '0.000000',
            market_price_native TEXT NULL,
            fx_rate TEXT NOT NULL DEFAULT '1.000000',
            market_value_sek TEXT NOT NULL,
            unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00',
            import_batch_id INTEGER NULL
        );
        CREATE TABLE daily_prices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            global_asset_id INTEGER NOT NULL,
            price_date TEXT NOT NULL,
            close_price TEXT NOT NULL,
            currency TEXT NOT NULL DEFAULT 'SEK',
            source TEXT NOT NULL
        );
    ");

    $pdo->exec("INSERT INTO families (id, name) VALUES (1, 'Testfamilj');");
    $pdo->exec("INSERT INTO users (id, email, display_name) VALUES (1, 'test@example.com', 'Test Användare');");
    $pdo->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1);");

    return $pdo;
}

function makeCtx(int $familyId = 1, int $userId = 1, string $familyRole = 'FAMILY_ADMIN'): TenantContext
{
    return new TenantContext(
        userId: $userId,
        email: 'test@example.com',
        displayName: 'Test Användare',
        isSystemAdmin: false,
        activeFamilyId: $familyId,
        activeFamilyName: 'Testfamilj',
        familyRole: $familyRole,
        idleTimeoutMinutes: 120,
        csrfToken: 'test-csrf'
    );
}

$taxSvc = new SwedishPensionTaxService();

// -----------------------------------------------------------------------------
// 1. Avkastningsskatt
// -----------------------------------------------------------------------------
echo "1. Avkastningsskatt (SLR = 2,5 %, golv 0,5 %, PUBLIC = 0, ISK fribelopp)\n";
$yTaxNormal = $taxSvc->calculateAnnualYieldTax('1000000.00', '2.50', 'OCCUPATIONAL', false, 'FUND');
check($yTaxNormal === '3750.00', '1 000 000 kr @ SLR 2,5 % ger exakt 3 750,00 kr/år', "fick {$yTaxNormal}");

$yTaxFloor = $taxSvc->calculateAnnualYieldTax('1000000.00', '0.20', 'OCCUPATIONAL', false, 'FUND');
check($yTaxFloor === '750.00', '1 000 000 kr @ SLR 0,2 % använder golvet 0,5 % → 750,00 kr/år', "fick {$yTaxFloor}");

$yTaxPublic = $taxSvc->calculateAnnualYieldTax('1000000.00', '2.50', 'PUBLIC', false, 'INCOME_PENSION');
check($yTaxPublic === '0.00', 'Allmän pension (PUBLIC) har 0,00 kr avkastningsskatt', "fick {$yTaxPublic}");

$yTaxDb = $taxSvc->calculateAnnualYieldTax('1000000.00', '2.50', 'OCCUPATIONAL', false, 'DEFINED_BENEFIT');
check($yTaxDb === '0.00', 'Förmånsbestämd pension har 0,00 kr avkastningsskatt', "fick {$yTaxDb}");

$yTaxIskUnder = $taxSvc->calculateAnnualYieldTax('250000.00', '2.50', 'PRIVATE', true, 'FUND');
check($yTaxIskUnder === '0.00', 'ISK/KF under 300 000 kr fribelopp ger 0,00 kr', "fick {$yTaxIskUnder}");

$yTaxIskOver = $taxSvc->calculateAnnualYieldTax('1000000.00', '2.50', 'PRIVATE', true, 'FUND');
// (1 000 000 - 300 000) * (2,5 + 1,0)/100 * 0,30 = 700 000 * 0,035 * 0,30 = 7 350,00
check($yTaxIskOver === '7350.00', 'ISK/KF 1 000 000 kr @ SLR 2,5 % ger 7 350,00 kr/år', "fick {$yTaxIskOver}");

// -----------------------------------------------------------------------------
// 2. Riktålder, förhöjt grundavdrag & +20 % statlig skatt
// -----------------------------------------------------------------------------
echo "2. Riktålder, förhöjt grundavdrag & +20 % statlig skatt\n";
check($taxSvc->resolveTargetAge('1958-04', null) === 66, 'Född 1958 → riktålder 66');
check($taxSvc->resolveTargetAge('1963-06', null) === 67, 'Född 1963 → riktålder 67');
check($taxSvc->resolveTargetAge('1975-01', null) === 68, 'Född 1975 → riktålder 68');
check($taxSvc->resolveTargetAge('1985-11', null) === 69, 'Född 1985 → riktålder 69');
check($taxSvc->resolveTargetAge('1963-06', 70) === 70, 'Manuellt override 70 respekteras');

$tax66 = $taxSvc->calculateAnnualIncomeTax('450000.00', '0.00', 66, 67, '32.40', '643100.00', '59600.00');
$tax67 = $taxSvc->calculateAnnualIncomeTax('450000.00', '0.00', 67, 67, '32.40', '643100.00', '59600.00');
check(!$tax66['has_enhanced_basic_deduction'] && $tax67['has_enhanced_basic_deduction'], 'Förhöjt grundavdrag aktiveras först vid riktålder 67');
check(bccomp($tax67['total_tax_sek'], $tax66['total_tax_sek'], 2) < 0, 'Samma årsinkomst (450 tkr) ger lägre skatt vid 67 än vid 66 år', "66={$tax66['total_tax_sek']}, 67={$tax67['total_tax_sek']}");

$taxHigh = $taxSvc->calculateAnnualIncomeTax('900000.00', '0.00', 67, 67, '32.40', '643100.00', '59600.00');
check($taxHigh['is_above_state_tax_threshold'] === true, '900 tkr/år flaggar statlig inkomstskatt');
$expectedState = bcmul($taxHigh['state_tax_excess_sek'], '0.20', 2);
check($taxHigh['state_tax_sek'] === $expectedState, 'Statlig skatt är exakt +20 % på överskjutande beskattningsbar inkomst', "fick {$taxHigh['state_tax_sek']}, förväntade {$expectedState}");

// -----------------------------------------------------------------------------
// 3. Realt vs. Nominellt exakt enligt (1,02)^t
// -----------------------------------------------------------------------------
echo "3. Realt vs. Nominellt (inflation = 2,0 %)\n";
$pdo = makeFullTestDb();
$ctx = makeCtx();
$projSvc = new PensionPayoutProjectionService($pdo);

$projSvc->saveUserProfile($ctx, [
    'birth_month'              => '1963-06',
    'display_mode'             => 'REAL',
    'inflation_rate_pct'       => '2.00',
    'slr_rate_pct'             => '0.00',
    'municipal_tax_rate_pct'   => '32.40',
    'state_tax_threshold_sek'  => '643100.00',
    'pbb_sek'                  => '59600.00',
]);
$pdo->exec("INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date, is_active) VALUES (1, 1, 'PENSION', 1, 'Alecta', 'ITP2 Ålderspension', '0.00', '2027-01-01', 1);");
$projSvc->saveAccountPlan($ctx, 1, [
    'pension_category'           => 'OCCUPATIONAL',
    'pension_subtype'            => 'DEFINED_BENEFIT',
    'expected_annual_return_pct' => '0.00',
    'payout_start_month'         => '2027-01',
    'payout_duration_type'       => 'LIFETIME',
    'fixed_monthly_payout_sek'   => '10000.00',
]);

$resReal = $projSvc->getProjection(1, 1, 2027, 2037, null, '2027-01', 'REAL');
$resNom = $projSvc->getProjection(1, 1, 2027, 2037, null, '2027-01', 'NOMINAL');

$r2032 = null;
$n2032 = null;
foreach ($resReal['monthly_series'] as $row) {
    if ($row['ym'] === '2032-01') {
        $r2032 = (float) $row['total_sek'];
    }
}
foreach ($resNom['monthly_series'] as $row) {
    if ($row['ym'] === '2032-01') {
        $n2032 = (float) $row['total_sek'];
    }
}
$expectedRatio5y = pow(1.02, 5);
$actualRatio5y = ($r2032 !== null && $r2032 > 0) ? ($n2032 / $r2032) : 0.0;
check(abs($r2032 - 10000.0) < 0.05, 'REAL-läge håller förmånsbestämd pension konstant på 10 000 kr/mån', "fick {$r2032}");
check(abs($actualRatio5y - $expectedRatio5y) < 0.001, 'NOMINAL / REAL efter 5 år matchar (1,02)^5', "ratio={$actualRatio5y}, exp={$expectedRatio5y}");

// -----------------------------------------------------------------------------
// 4. Avgifter & Arvsvinst
// -----------------------------------------------------------------------------
echo "4. Avgifter (kapital + fast) & Arvsvinst (avbockat återbetalningsskydd)\n";
$pdoFee = makeFullTestDb();
$projFee = new PensionPayoutProjectionService($pdoFee);
$projFee->saveUserProfile($ctx, [
    'birth_month'        => '1957-01', // 70 år i jan 2027
    'display_mode'       => 'NOMINAL',
    'inflation_rate_pct' => '0.00',
    'slr_rate_pct'       => '0.00',
]);
$pdoFee->exec("INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date, is_active) VALUES (1, 1, 'PENSION', 1, 'SEB', 'Base', '1000000.00', '2027-01-01', 1);");
$pdoFee->exec("INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date, is_active) VALUES (2, 1, 'PENSION', 1, 'SEB', 'Med avgifter', '1000000.00', '2027-01-01', 1);");
$pdoFee->exec("INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date, is_active) VALUES (3, 1, 'PENSION', 1, 'SEB', 'Utan återbet.skydd', '1000000.00', '2027-01-01', 1);");

$projFee->saveAccountPlan($ctx, 1, [
    'pension_category'           => 'OCCUPATIONAL',
    'pension_subtype'            => 'FUND',
    'expected_annual_return_pct' => '5.00',
    'payout_start_month'         => '2032-01',
    'payout_duration_type'       => 'FIXED_YEARS',
    'payout_duration_years'      => 10,
    'capital_fee_pct'            => '0.000',
    'fixed_annual_fee_sek'       => '0.00',
    'has_repayment_protection'   => 1,
]);
$projFee->saveAccountPlan($ctx, 2, [
    'pension_category'           => 'OCCUPATIONAL',
    'pension_subtype'            => 'FUND',
    'expected_annual_return_pct' => '5.00',
    'payout_start_month'         => '2032-01',
    'payout_duration_type'       => 'FIXED_YEARS',
    'payout_duration_years'      => 10,
    'capital_fee_pct'            => '0.500',
    'fixed_annual_fee_sek'       => '300.00',
    'has_repayment_protection'   => 1,
]);
$projFee->saveAccountPlan($ctx, 3, [
    'pension_category'           => 'OCCUPATIONAL',
    'pension_subtype'            => 'FUND',
    'expected_annual_return_pct' => '5.00',
    'payout_start_month'         => '2032-01',
    'payout_duration_type'       => 'FIXED_YEARS',
    'payout_duration_years'      => 10,
    'capital_fee_pct'            => '0.000',
    'fixed_annual_fee_sek'       => '0.00',
    'has_repayment_protection'   => 0,
]);

$resFee = $projFee->getProjection(1, 1, 2027, 2033, null, '2027-01', 'NOMINAL');
$byId = [];
foreach ($resFee['accounts_plan'] as $pl) {
    $byId[(int) $pl['account_id']] = $pl;
}
$capBase = (float) $byId[1]['projected_start_capital_sek'];
$capWithFee = (float) $byId[2]['projected_start_capital_sek'];
$capWithInh = (float) $byId[3]['projected_start_capital_sek'];
check($capWithFee < $capBase, 'Kapitalavgift (0,5 %) + fast avgift (300 kr/år) minskar kapitalet vid start', "base={$capBase}, fee={$capWithFee}");
check($capWithInh > $capBase, 'Avbockat återbetalningsskydd ökar kapitalet via åldersbaserad arvsvinst', "base={$capBase}, inh={$capWithInh}");

// -----------------------------------------------------------------------------
// 5. 2025 års regler: PAUSE & EXTEND (+ blockering av förkortning)
// -----------------------------------------------------------------------------
echo "5. 2025 års flexibla uttagsregler (PAUSE & EXTEND)\n";
$pdoFlex = makeFullTestDb();
$projFlex = new PensionPayoutProjectionService($pdoFlex);
$projFlex->saveUserProfile($ctx, [
    'birth_month'        => '1963-01',
    'display_mode'       => 'NOMINAL',
    'inflation_rate_pct' => '0.00',
    'slr_rate_pct'       => '0.00',
]);
$pdoFlex->exec("INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date, is_active) VALUES (1, 1, 'PENSION', 1, 'Avanza', 'TjP Paus', '600000.00', '2027-01-01', 1);");
$projFlex->saveAccountPlan($ctx, 1, [
    'pension_category'           => 'OCCUPATIONAL',
    'pension_subtype'            => 'FUND',
    'expected_annual_return_pct' => '4.00',
    'payout_start_month'         => '2027-01',
    'payout_duration_type'       => 'FIXED_YEARS',
    'payout_duration_years'      => 5,
    'payout_events'              => [
        ['type' => 'PAUSE', 'start_month' => '2028-01', 'duration_months' => 12],
    ],
]);
$resPause = $projFlex->getProjection(1, 1, 2027, 2033, null, '2027-01', 'NOMINAL');
$pauseYearRow = null;
$afterEndRow = null;
foreach ($resPause['yearly_summary'] as $yrRow) {
    if ($yrRow['year'] === 2028) {
        $pauseYearRow = $yrRow;
    }
    if ($yrRow['year'] === 2032) {
        $afterEndRow = $yrRow;
    }
}
check($pauseYearRow !== null && $pauseYearRow['avg_monthly_total_sek'] === '0.00', '12-månaders paus ger 0,00 kr under pausåret 2028');
check($afterEndRow !== null && (float) $afterEndRow['avg_monthly_total_sek'] > 0, 'Paus förlänger utbetalningsslutet med 12 månader (uttag fortsätter 2032)');
check($resPause['accounts_plan'][0]['payout_end_month'] === '2032-12', 'payout_end_month flyttas till 2032-12', "fick {$resPause['accounts_plan'][0]['payout_end_month']}");

// Testa EXTEND (förlängning från ~3 år kvar vid 2029-01 till 8 år kvar)
$pdoFlex->exec("INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date, is_active) VALUES (2, 1, 'PENSION', 1, 'Avanza', 'TjP Extend', '600000.00', '2027-01-01', 1);");
$projFlex->saveAccountPlan($ctx, 2, [
    'pension_category'           => 'OCCUPATIONAL',
    'pension_subtype'            => 'FUND',
    'expected_annual_return_pct' => '0.00',
    'payout_start_month'         => '2027-01',
    'payout_duration_type'       => 'FIXED_YEARS',
    'payout_duration_years'      => 5,
    'payout_events'              => [
        ['type' => 'EXTEND', 'effective_month' => '2029-01', 'new_remaining_years' => 8],
    ],
]);
$resExt = $projFlex->getProjection(1, 1, 2027, 2037, null, '2027-01', 'NOMINAL');
$extPlan = null;
foreach ($resExt['accounts_plan'] as $pl) {
    if ((int) $pl['account_id'] === 2) {
        $extPlan = $pl;
    }
}
check($extPlan !== null && $extPlan['payout_end_month'] === '2036-12', 'EXTEND till 8 år vid 2029-01 sätter slutmånad till 2036-12', "fick " . ($extPlan['payout_end_month'] ?? 'null'));
check($extPlan !== null && $extPlan['projected_end_capital_sek'] === '0.00', 'EXTEND tömmer kapitalet till exakt 0,00 kr vid slutet', "fick " . ($extPlan['projected_end_capital_sek'] ?? 'null'));

// Försök förkorta uttagstiden (vid 2029-01 återstår 3 år / 36 mån; 2 år måste nekas!)
$blockedShorten = false;
try {
    $projFlex->saveAccountPlan($ctx, 2, [
        'pension_category'           => 'OCCUPATIONAL',
        'pension_subtype'            => 'FUND',
        'expected_annual_return_pct' => '0.00',
        'payout_start_month'         => '2027-01',
        'payout_duration_type'       => 'FIXED_YEARS',
        'payout_duration_years'      => 5,
        'payout_events'              => [
            ['type' => 'EXTEND', 'effective_month' => '2029-01', 'new_remaining_years' => 2],
        ],
    ]);
} catch (\InvalidArgumentException $e) {
    $blockedShorten = str_contains($e->getMessage(), 'förkortas');
}
check($blockedShorten, 'Försök att förkorta uttagstiden under återstående år blockeras med InvalidArgumentException (HTTP 422)');

// -----------------------------------------------------------------------------
// 6. Traditionell prognosränta, garantigolv & importskydd
// -----------------------------------------------------------------------------
echo "6. Traditionell prognosränta, garantigolv & importskydd\n";
$pdoTrad = makeFullTestDb();
$projTrad = new PensionPayoutProjectionService($pdoTrad);
$projTrad->saveUserProfile($ctx, [
    'birth_month'        => '1963-01',
    'display_mode'       => 'NOMINAL',
    'inflation_rate_pct' => '0.00',
    'slr_rate_pct'       => '0.00',
]);
$pdoTrad->exec("INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date, is_active) VALUES (1, 1, 'PENSION', 1, 'Skandia', 'Trad Garanti', '500000.00', '2027-01-01', 1);");
$projTrad->saveAccountPlan($ctx, 1, [
    'pension_category'           => 'OCCUPATIONAL',
    'pension_subtype'            => 'TRADITIONAL',
    'expected_annual_return_pct' => '-5.00',
    'payout_start_month'         => '2027-01',
    'payout_duration_type'       => 'FIXED_YEARS',
    'payout_duration_years'      => 10,
    'capital_fee_pct'            => '0.600',
    'fixed_annual_fee_sek'       => '240.00',
    'has_repayment_protection'   => 0,
    'forecast_rate_pct'          => '2.00',
    'guaranteed_monthly_sek'     => '4200.00',
    'payout_events'              => [
        ['type' => 'PAUSE', 'start_month' => '2028-01', 'duration_months' => 6],
    ],
]);
$resTrad = $projTrad->getProjection(1, 1, 2027, 2030, null, '2027-01', 'NOMINAL');
$minActiveTradPmt = null;
foreach ($resTrad['monthly_series'] as $ms) {
    if ((float) $ms['total_sek'] > 0) {
        $v = (float) $ms['total_sek'];
        if ($minActiveTradPmt === null || $v < $minActiveTradPmt) {
            $minActiveTradPmt = $v;
        }
    }
}
check($minActiveTradPmt !== null && $minActiveTradPmt >= 4200.0, 'Traditionell utbetalning sjunker aldrig under guaranteed_monthly_sek (4 200 kr)', "lägsta={$minActiveTradPmt}");

// Kör ny PENSION_SNAPSHOT-import mot samma konto och verifiera att manuella inställningar bevaras
Database::setConnection($pdoTrad);
$dispatcher = new CanonicalImportDispatcher($pdoTrad);
$dispatcher->dispatchMinPensionSnapshot($ctx, [
    [
        'target_account_id'         => 1,
        'institution'               => 'Skandia',
        'pension_category'          => 'OCCUPATIONAL',
        'pension_subtype'           => 'FUND',
        'capital_sek'               => '550000.00',
        'value_date'                => '2027-02-01',
        'agreed_payout_start_month' => '2030-01',
        'funds'                     => [],
    ],
], [
    'filename'    => 'synthetic_minpension_reimport.pdf',
    'source_name' => 'minPension',
]);
$planAfter = $pdoTrad->query('SELECT * FROM pension_account_plans WHERE account_id = 1')->fetch();
check($planAfter['capital_fee_pct'] === '0.600', 'Importskydd: capital_fee_pct (0,600 %) bevaras');
check($planAfter['fixed_annual_fee_sek'] === '240.00', 'Importskydd: fixed_annual_fee_sek (240,00 kr) bevaras');
check((int) $planAfter['has_repayment_protection'] === 0, 'Importskydd: has_repayment_protection (0) bevaras');
check($planAfter['forecast_rate_pct'] === '2.00', 'Importskydd: forecast_rate_pct (2,00 %) bevaras');
check($planAfter['guaranteed_monthly_sek'] === '4200.00', 'Importskydd: guaranteed_monthly_sek (4 200,00 kr) bevaras');
check(str_contains((string) $planAfter['payout_events_json'], 'PAUSE'), 'Importskydd: payout_events_json (PAUSE) bevaras');

echo "\n====================================\n";
echo "Resultat: {$passed} OK, {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
