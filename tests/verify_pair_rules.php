#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifieringstest för Parregler (PAIR_BY_AMOUNT) (v2.7.0).
 *
 * Täcker:
 *  1. RuleService validering (skapande, listning inkl. sekundär kategorijoin, cross-tenant,
 *     identiska kategorier, tidsfönster 0..14, återställning vid byte till SINGLE).
 *  2. Samma dag (pair_window_days = 0): Fortum Markets AB (-382.00 och -929.00).
 *  3. Tidsfönster (pair_window_days = 3): Ellevio 2 dagar isär.
 *  4. Säkerhetsspärrar: ensam rad (1), tre rader (3), lika absolutbelopp (-500 / -500)
 *     samt olika konton när account_id = NULL → faller vidare utan blind matchning.
 *  5. Ömsesidig fönsterkontroll: kedja av 3 rader (dag 1, dag 3, dag 5 med ±3 dagar) paras ej.
 *  6. always_review = 1 på parregel → rätt kategorier men AI_PENDING / NEEDS_REVIEW.
 *  7. reprocessTransactions(): dry_run = true, single-rule mode (rule_id), samt skydd för
 *     manuellt låsta, splittade rader och interna överföringar.
 *
 * Körs via CLI: php tests/verify_pair_rules.php
 */

if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST'])) {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

define('MIN_EKONOMI_SKIP_ENV_LOAD', true);
require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Transactions\CategorizationPipeline;
use MinEkonomi\Services\Transactions\RuleService;

$passed = 0;
$failed = 0;

$assert = static function (bool $condition, string $label, string $detail = '') use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        $line = "[FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
        if (defined('STDERR')) {
            fwrite(STDERR, $line);
        } else {
            echo $line;
        }
    }
};

$expectThrows = static function (callable $fn, string $label) use ($assert): void {
    $threw = false;
    try {
        $fn();
    } catch (InvalidArgumentException|RuntimeException $e) {
        $threw = true;
    }
    $assert($threw, $label);
};

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
Database::setConnection($pdo);

$pdo->exec("
CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE);
CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, display_name TEXT NOT NULL);
CREATE TABLE family_memberships (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    role TEXT NOT NULL DEFAULT 'FAMILY_ADMIN'
);
CREATE TABLE audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NULL,
    actor_user_id INTEGER NULL,
    actor_role TEXT NOT NULL,
    action TEXT NOT NULL,
    target_type TEXT NOT NULL,
    target_id TEXT NULL,
    metadata_json TEXT NULL,
    ip_address TEXT NULL,
    user_agent TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    display_name TEXT NOT NULL,
    account_number_masked TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE category_groups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    flow_type TEXT NOT NULL DEFAULT 'EXPENSE',
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    category_group_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE categorization_rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    priority INTEGER NOT NULL DEFAULT 100,
    match_type TEXT NOT NULL DEFAULT 'CONTAINS',
    pattern TEXT NOT NULL,
    rule_mode TEXT NOT NULL DEFAULT 'SINGLE',
    account_id INTEGER NULL,
    min_amount REAL NULL,
    max_amount REAL NULL,
    month_mask INTEGER NULL,
    target_category_id INTEGER NOT NULL,
    secondary_category_id INTEGER NULL,
    pair_window_days INTEGER NOT NULL DEFAULT 0,
    always_review INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    hit_count INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE bank_transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    booking_date TEXT NOT NULL,
    description_clean TEXT NOT NULL,
    amount_sek TEXT NOT NULL,
    category_id INTEGER NULL,
    categorization_source TEXT NOT NULL DEFAULT 'UNASSIGNED',
    review_status TEXT NOT NULL DEFAULT 'NEEDS_REVIEW',
    is_internal_transfer INTEGER NOT NULL DEFAULT 0,
    is_split INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE transaction_splits (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    bank_transaction_id INTEGER NOT NULL,
    category_id INTEGER NOT NULL,
    amount_sek TEXT NOT NULL
);
CREATE TABLE ai_categorization_suggestions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    bank_transaction_id INTEGER NOT NULL,
    suggested_category_id INTEGER NOT NULL,
    confidence_pct INTEGER NOT NULL DEFAULT 0,
    reason TEXT NULL,
    model_name TEXT NULL,
    status TEXT NOT NULL DEFAULT 'PENDING',
    decided_by_user_id INTEGER NULL,
    decided_at TEXT NULL
);
");

// Seed 2 familjer (tenant-isoleringstest)
$pdo->exec("
INSERT INTO families (id, name, slug) VALUES (1, 'Familj Ett', 'familj-ett'), (2, 'Familj Två', 'familj-tva');
INSERT INTO users (id, email, display_name) VALUES (1, 'admin@ett.se', 'Admin Ett'), (2, 'admin@tva.se', 'Admin Två');
INSERT INTO family_memberships (family_id, user_id, role) VALUES (1, 1, 'FAMILY_ADMIN'), (2, 2, 'FAMILY_ADMIN');
INSERT INTO accounts (id, family_id, display_name, account_number_masked) VALUES
    (10, 1, 'Allkonto', '****1234'),
    (11, 1, 'Sparkonto', '****5678'),
    (20, 2, 'Annan Familjs Konto', '****9999');
INSERT INTO category_groups (id, family_id, name, flow_type) VALUES
    (100, 1, 'Boende', 'EXPENSE'),
    (101, 1, 'Fritidshus', 'EXPENSE'),
    (102, 1, 'Övrigt', 'EXPENSE'),
    (200, 2, 'Annan Familj', 'EXPENSE');
INSERT INTO categories (id, family_id, category_group_id, name) VALUES
    (1001, 1, 100, 'Huset, drift'),
    (1002, 1, 101, 'Norrfjärd'),
    (1003, 1, 102, 'Oklassificerad el'),
    (2001, 2, 200, 'Utomstående kategori');
");

$ctx1 = new TenantContext(1, 'admin@ett.se', 'Admin Ett', false, 1, 'Familj Ett', TenantContext::ROLE_FAMILY_ADMIN, 120, 'csrf');
$ruleService = new RuleService($pdo);
$pipeline = new CategorizationPipeline($pdo);

// ---------------------------------------------------------------------------
// 1. RuleService validering & CRUD
// ---------------------------------------------------------------------------
$expectThrows(
    static fn () => $ruleService->createRule($ctx1, [
        'pattern'               => 'Fortum Markets AB',
        'rule_mode'             => 'PAIR_BY_AMOUNT',
        'target_category_id'    => 1001,
        'secondary_category_id' => 1001, // identisk
        'pair_window_days'      => 0,
    ]),
    'RuleService nekar identiska kategorier vid PAIR_BY_AMOUNT'
);

$expectThrows(
    static fn () => $ruleService->createRule($ctx1, [
        'pattern'               => 'Fortum Markets AB',
        'rule_mode'             => 'PAIR_BY_AMOUNT',
        'target_category_id'    => 1001,
        'secondary_category_id' => 0, // saknas
        'pair_window_days'      => 0,
    ]),
    'RuleService nekar saknad sekundär kategori vid PAIR_BY_AMOUNT'
);

$expectThrows(
    static fn () => $ruleService->createRule($ctx1, [
        'pattern'               => 'Fortum Markets AB',
        'rule_mode'             => 'PAIR_BY_AMOUNT',
        'target_category_id'    => 1001,
        'secondary_category_id' => 2001, // annan familj!
        'pair_window_days'      => 0,
    ]),
    'RuleService nekar cross-tenant sekundär kategori'
);

$expectThrows(
    static fn () => $ruleService->createRule($ctx1, [
        'pattern'               => 'Fortum Markets AB',
        'rule_mode'             => 'PAIR_BY_AMOUNT',
        'target_category_id'    => 1001,
        'secondary_category_id' => 1002,
        'pair_window_days'      => -1,
    ]),
    'RuleService nekar pair_window_days < 0'
);

$expectThrows(
    static fn () => $ruleService->createRule($ctx1, [
        'pattern'               => 'Fortum Markets AB',
        'rule_mode'             => 'PAIR_BY_AMOUNT',
        'target_category_id'    => 1001,
        'secondary_category_id' => 1002,
        'pair_window_days'      => 15,
    ]),
    'RuleService nekar pair_window_days > 14'
);

$fortumRule = $ruleService->createRule($ctx1, [
    'priority'              => 10,
    'match_type'            => 'CONTAINS',
    'pattern'               => 'Fortum Markets AB',
    'rule_mode'             => 'PAIR_BY_AMOUNT',
    'target_category_id'    => 1001,
    'secondary_category_id' => 1002,
    'pair_window_days'      => 0,
]);

$assert($fortumRule['rule_mode'] === 'PAIR_BY_AMOUNT', 'Skapad parregel har rule_mode = PAIR_BY_AMOUNT');
$assert($fortumRule['secondary_category_id'] === 1002, 'Skapad parregel har secondary_category_id = 1002');
$assert($fortumRule['secondary_category_name'] === 'Norrfjärd', 'listRules returnerar secondary_category_name');
$assert($fortumRule['secondary_group_name'] === 'Fritidshus', 'listRules returnerar secondary_group_name');
$assert($fortumRule['pair_window_days'] === 0, 'Skapad parregel har pair_window_days = 0');
$assert($fortumRule['is_contextual'] === true, 'Parregel markeras som is_contextual = true');

$ellevioRule = $ruleService->createRule($ctx1, [
    'priority'              => 20,
    'match_type'            => 'CONTAINS',
    'pattern'               => 'Ellevio',
    'rule_mode'             => 'PAIR_BY_AMOUNT',
    'target_category_id'    => 1001,
    'secondary_category_id' => 1002,
    'pair_window_days'      => 3,
]);

// Sökning på sekundär kategori
$searchSec = $ruleService->listRules(1, 'Norrfjärd');
$assert(count($searchSec) === 2, 'Sökning på sekundär kategori hittar parreglerna (got ' . count($searchSec) . ')');

// Byte tillbaka till SINGLE nollställer secondary_category_id & pair_window_days
$tempRule = $ruleService->createRule($ctx1, [
    'priority'              => 200,
    'pattern'               => 'TempPair',
    'rule_mode'             => 'PAIR_BY_AMOUNT',
    'target_category_id'    => 1001,
    'secondary_category_id' => 1002,
    'pair_window_days'      => 5,
]);
$downgraded = $ruleService->updateRule($ctx1, (int) $tempRule['id'], ['rule_mode' => 'SINGLE']);
$assert($downgraded['secondary_category_id'] === null && $downgraded['pair_window_days'] === 0, 'Byte från PAIR_BY_AMOUNT till SINGLE nollställer sekundär kategori och tidsfönster');
$ruleService->deleteRule($ctx1, (int) $tempRule['id']);

// ---------------------------------------------------------------------------
// 2. Samma dag, 3. Tidsfönster ±3 dagar, 4. Spärrar (1, 3, lika, olika konton)
// ---------------------------------------------------------------------------
$insertTx = $pdo->prepare(
    "INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, categorization_source, review_status)
     VALUES (?, ?, ?, ?, ?, ?, 'UNASSIGNED', 'NEEDS_REVIEW')"
);

// Scenario A: Fortum samma dag (-382.00 och -929.00)
$insertTx->execute([1, 1, 10, '2026-03-26', 'Fortum Markets AB', '-382.00']);
$insertTx->execute([2, 1, 10, '2026-03-26', 'Fortum Markets AB', '-929.00']);

// Scenario B: Ellevio 2 dagar isär inom ±3 dagar (-1250.00 och -410.00)
$insertTx->execute([3, 1, 10, '2026-03-25', 'Ellevio AB', '-1250.00']);
$insertTx->execute([4, 1, 10, '2026-03-27', 'Ellevio AB', '-410.00']);

// Scenario C: Ensam Fortum-rad på annan dag (ska INTE paras)
$insertTx->execute([5, 1, 10, '2026-04-26', 'Fortum Markets AB', '-800.00']);

// Scenario D: Tre Fortum-rader samma dag (ska INTE paras)
$insertTx->execute([6, 1, 10, '2026-05-26', 'Fortum Markets AB', '-900.00']);
$insertTx->execute([7, 1, 10, '2026-05-26', 'Fortum Markets AB', '-400.00']);
$insertTx->execute([8, 1, 10, '2026-05-26', 'Fortum Markets AB', '-100.00']);

// Scenario E: Två Fortum-rader samma dag med LIKA absolutbelopp (ska INTE paras)
$insertTx->execute([9, 1, 10, '2026-06-26', 'Fortum Markets AB', '-500.00']);
$insertTx->execute([10, 1, 10, '2026-06-26', 'Fortum Markets AB', '-500.00']);

// Scenario F: Två Fortum-rader samma dag på OLIKA konton (account_id = NULL i regeln → ska INTE paras)
$insertTx->execute([11, 1, 10, '2026-07-26', 'Fortum Markets AB', '-950.00']);
$insertTx->execute([12, 1, 11, '2026-07-26', 'Fortum Markets AB', '-350.00']);

// Scenario G: Ömsesidig kedja av 3 Ellevio-rader (dag 1, dag 3, dag 5 med ±3 dagar)
$insertTx->execute([13, 1, 10, '2026-08-01', 'Ellevio AB', '-1100.00']);
$insertTx->execute([14, 1, 10, '2026-08-03', 'Ellevio AB', '-500.00']);
$insertTx->execute([15, 1, 10, '2026-08-05', 'Ellevio AB', '-300.00']);

$res = $pipeline->runForTransactions($ctx1, null, false);
$fetchTx = static function (int $id) use ($pdo): array {
    $s = $pdo->prepare('SELECT * FROM bank_transactions WHERE id = ?');
    $s->execute([$id]);
    return (array) $s->fetch();
};

$tx1 = $fetchTx(1);
$tx2 = $fetchTx(2);
$assert((int) $tx2['category_id'] === 1001 && $tx2['categorization_source'] === 'AUTO_RULE' && $tx2['review_status'] === 'APPROVED', 'Fortum -929.00 får Huset, drift (AUTO_RULE / APPROVED)');
$assert((int) $tx1['category_id'] === 1002 && $tx1['categorization_source'] === 'AUTO_RULE' && $tx1['review_status'] === 'APPROVED', 'Fortum -382.00 får Norrfjärd (AUTO_RULE / APPROVED)');

$tx3 = $fetchTx(3);
$tx4 = $fetchTx(4);
$assert((int) $tx3['category_id'] === 1001, 'Ellevio -1250.00 (2 dagar isär, ±3d) får Huset, drift');
$assert((int) $tx4['category_id'] === 1002, 'Ellevio -410.00 (2 dagar isär, ±3d) får Norrfjärd');

$tx5 = $fetchTx(5);
$assert($tx5['category_id'] === null && $tx5['categorization_source'] === 'UNASSIGNED', 'Ensam Fortum-rad faller igenom (UNASSIGNED)');

foreach ([6, 7, 8] as $id) {
    $t = $fetchTx($id);
    $assert($t['category_id'] === null && $t['categorization_source'] === 'UNASSIGNED', "3 Fortum-rader samma dag (id={$id}) paras INTE");
}

foreach ([9, 10] as $id) {
    $t = $fetchTx($id);
    $assert($t['category_id'] === null && $t['categorization_source'] === 'UNASSIGNED', "Lika belopp -500/-500 (id={$id}) paras INTE");
}

foreach ([11, 12] as $id) {
    $t = $fetchTx($id);
    $assert($t['category_id'] === null && $t['categorization_source'] === 'UNASSIGNED', "Olika konton (id={$id}) paras INTE när account_id = NULL");
}

foreach ([13, 14, 15] as $id) {
    $t = $fetchTx($id);
    $assert($t['category_id'] === null && $t['categorization_source'] === 'UNASSIGNED', "Kedja av 3 Ellevio-rader inom ±3 dagar (id={$id}) paras INTE");
}

// ---------------------------------------------------------------------------
// 5. always_review = 1 på parregel + reprocessTransactions() (dry_run & rule_id)
// ---------------------------------------------------------------------------
$reviewPairRule = $ruleService->createRule($ctx1, [
    'priority'              => 30,
    'match_type'            => 'CONTAINS',
    'pattern'               => 'Vattenfall',
    'rule_mode'             => 'PAIR_BY_AMOUNT',
    'target_category_id'    => 1001,
    'secondary_category_id' => 1002,
    'pair_window_days'      => 2,
    'always_review'         => true,
]);

$insertTx->execute([16, 1, 10, '2026-09-10', 'Vattenfall AB', '-1400.00']);
$insertTx->execute([17, 1, 10, '2026-09-11', 'Vattenfall AB', '-620.00']);
// Manuellt låst + splittad + intern överföring som ska skyddas
$pdo->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, category_id, categorization_source, review_status)
            VALUES (18, 1, 10, '2026-09-10', 'Vattenfall AB', '-999.00', 1003, 'MANUAL', 'VERIFIED')");
$pdo->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, category_id, categorization_source, review_status, is_split)
            VALUES (19, 1, 10, '2026-09-10', 'Vattenfall AB', '-777.00', NULL, 'UNASSIGNED', 'NEEDS_REVIEW', 1)");
$pdo->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, category_id, categorization_source, review_status, is_internal_transfer)
            VALUES (20, 1, 10, '2026-09-10', 'Vattenfall AB', '-555.00', NULL, 'TRANSFER', 'APPROVED', 1)");

// Dry-run single-rule mode
$dry = $pipeline->reprocessTransactions(1, [
    'rule_id' => (int) $reviewPairRule['id'],
    'dry_run' => true,
    'ctx'     => $ctx1,
]);
$assert($dry['updated_by_rule_count'] === 2, 'Dry-run single-rule räknar exakt 2 uppdateringar (got ' . $dry['updated_by_rule_count'] . ')');
$assert($dry['flagged_always_review_count'] === 2, 'Dry-run single-rule räknar exakt 2 always_review-flaggade');
$assert($fetchTx(16)['category_id'] === null, 'Dry-run skrev ingenting till DB');

// Skarp single-rule apply (skyddar id 18 MANUAL/VERIFIED, id 19 split, id 20 transfer → så id 16 & 17 bildar exakt ett par!)
$apply = $pipeline->reprocessTransactions(1, [
    'rule_id' => (int) $reviewPairRule['id'],
    'dry_run' => false,
    'ctx'     => $ctx1,
]);
$assert($apply['updated_by_rule_count'] === 2, 'Single-rule apply uppdaterade exakt 2 transaktioner');
$tx16 = $fetchTx(16);
$tx17 = $fetchTx(17);
$assert((int) $tx16['category_id'] === 1001 && $tx16['categorization_source'] === 'AI_PENDING' && $tx16['review_status'] === 'NEEDS_REVIEW', 'always_review parregel: störst (-1400) får Huset, drift + AI_PENDING / NEEDS_REVIEW');
$assert((int) $tx17['category_id'] === 1002 && $tx17['categorization_source'] === 'AI_PENDING' && $tx17['review_status'] === 'NEEDS_REVIEW', 'always_review parregel: lägst (-620) får Norrfjärd + AI_PENDING / NEEDS_REVIEW');
$assert((int) $fetchTx(18)['category_id'] === 1003 && $fetchTx(18)['categorization_source'] === 'MANUAL', 'Manuellt låst rad (id=18) skyddades och räknades inte in i paret');

// ---------------------------------------------------------------------------
// 6. Datumfilter i reprocessTransactions() hittar partner över filtergränsen
// ---------------------------------------------------------------------------
$insertTx->execute([21, 1, 10, '2026-10-31', 'Ellevio AB', '-1300.00']);
$insertTx->execute([22, 1, 10, '2026-11-02', 'Ellevio AB', '-450.00']);
$crossRes = $pipeline->reprocessTransactions(1, [
    'rule_id'   => (int) $ellevioRule['id'],
    'date_from' => '2026-11-01',
    'date_to'   => '2026-11-30',
    'dry_run'   => false,
    'ctx'       => $ctx1,
]);
$assert((int) $fetchTx(22)['category_id'] === 1002, 'Datumfiltrerad omkörning hittar partner över månadsskifte (2026-11-02 får Norrfjärd)');

echo "\nSammanfattning verify_pair_rules: {$passed} PASS, {$failed} FAIL\n";
exit($failed === 0 ? 0 : 1);
