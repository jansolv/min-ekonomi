<?php

declare(strict_types=1);

/**
 * Verifieringstest för /transactions: Min/Max beloppsfilter (±), Nollställ-knapp,
 * serverside kolumnsortering med strikt vitlista, paginering och tenant-/pensionsisolering.
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Services\Transactions\TransactionService;

$pass = 0;
$fail = 0;
$assert = static function (bool $cond, string $label, string $detail = '') use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');

$pdo->exec("
CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE);
CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, display_name TEXT NOT NULL);
CREATE TABLE accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    owner_user_id INTEGER NULL,
    account_category TEXT NOT NULL,
    institution TEXT NOT NULL,
    display_name TEXT NOT NULL,
    account_number_masked TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE account_access_grants (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    granted_to_user_id INTEGER NOT NULL,
    granted_by_user_id INTEGER NOT NULL,
    access_level TEXT NOT NULL DEFAULT 'READ_ONLY'
);
CREATE TABLE category_groups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    flow_type TEXT NOT NULL,
    color_hex TEXT NULL
);
CREATE TABLE categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    category_group_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE bank_transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    import_batch_id INTEGER NULL,
    booking_date TEXT NOT NULL,
    value_date TEXT NULL,
    description_clean TEXT NOT NULL,
    amount_sek REAL NOT NULL,
    running_balance_sek REAL NULL,
    category_id INTEGER NULL,
    categorization_source TEXT NOT NULL DEFAULT 'MANUAL',
    is_extraordinary INTEGER NOT NULL DEFAULT 0,
    extraordinary_note TEXT NULL,
    is_internal_transfer INTEGER NOT NULL DEFAULT 0,
    is_split INTEGER NOT NULL DEFAULT 0,
    review_status TEXT NOT NULL DEFAULT 'VERIFIED'
);
CREATE TABLE transaction_splits (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    bank_transaction_id INTEGER NOT NULL,
    category_id INTEGER NOT NULL,
    amount_sek REAL NOT NULL,
    note TEXT NULL,
    is_extraordinary INTEGER NOT NULL DEFAULT 0,
    extraordinary_note TEXT NULL
);
CREATE TABLE ai_categorization_suggestions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    bank_transaction_id INTEGER NOT NULL,
    suggested_category_id INTEGER NOT NULL,
    confidence_pct INTEGER NOT NULL DEFAULT 0,
    reason TEXT NULL,
    model_name TEXT NULL,
    status TEXT NOT NULL DEFAULT 'PENDING'
);
CREATE TABLE categorization_rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    pattern TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    always_review INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE family_assets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    isin TEXT NULL
);
CREATE TABLE investment_transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    import_batch_id INTEGER NULL,
    family_asset_id INTEGER NULL,
    transaction_date TEXT NOT NULL,
    settlement_date TEXT NULL,
    broker_type_raw TEXT NOT NULL,
    canonical_behavior_code TEXT NOT NULL,
    quantity REAL NOT NULL DEFAULT 0,
    price_native REAL NULL,
    amount_native REAL NULL,
    amount_sek REAL NOT NULL DEFAULT 0,
    fee_sek REAL NOT NULL DEFAULT 0,
    tax_sek REAL NOT NULL DEFAULT 0,
    fx_rate REAL NOT NULL DEFAULT 1,
    currency TEXT NOT NULL DEFAULT 'SEK',
    is_quarantined INTEGER NOT NULL DEFAULT 0
);
");

$pdo->exec("
INSERT INTO families (id, name, slug) VALUES (1, 'Familj 1', 'f1'), (2, 'Familj 2', 'f2');
INSERT INTO users (id, email, display_name) VALUES (1, 'u1@example.com', 'User 1'), (2, 'u2@example.com', 'User 2');
INSERT INTO accounts (id, family_id, owner_user_id, account_category, institution, display_name, account_number_masked) VALUES
    (1, 1, NULL, 'LIQUID_BANK', 'Skandia', 'Allkonto', '****1234'),
    (2, 1, NULL, 'CREDIT_CARD', 'Amex', 'SAS EuroBonus', '****5678'),
    (3, 1, 2,    'PENSION',     'Avanza', 'Privat Pension U2', '****9999'),
    (4, 2, NULL, 'LIQUID_BANK', 'SEB', 'Familj 2 Konto', '****2222');
INSERT INTO category_groups (id, family_id, name, flow_type, color_hex) VALUES
    (1, 1, 'Boende', 'EXPENSE', '#0F766E'),
    (2, 1, 'Inkomster', 'INCOME', '#059669'),
    (3, 1, 'Mat', 'EXPENSE', '#D97706');
INSERT INTO categories (id, family_id, category_group_id, name) VALUES
    (1, 1, 1, 'El'),
    (2, 1, 2, 'Lön'),
    (3, 1, 3, 'Dagligvaror'),
    (4, 1, 1, 'Bolån');

INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, category_id, categorization_source, is_extraordinary, is_internal_transfer, is_split, review_status) VALUES
    (1, 1, 1, '2026-10-01', 'Zeta Lön',            20000.00, 2,    'MANUAL',     0, 0, 0, 'VERIFIED'),
    (2, 1, 1, '2026-10-05', 'Alfa Bolån',          -5000.00, 4,    'AUTO_RULE',  0, 0, 0, 'VERIFIED'),
    (3, 1, 2, '2026-10-08', 'Ellevio El',          -1000.50, 1,    'AI_PENDING', 0, 0, 0, 'NEEDS_REVIEW'),
    (4, 1, 2, '2026-10-10', 'ICA Kvantum',          -850.00, 3,    'AUTO_RULE',  0, 0, 0, 'VERIFIED'),
    (5, 1, 1, '2026-10-12', 'Swish Återbäring',     1200.00, NULL, 'UNASSIGNED', 1, 0, 0, 'NEEDS_REVIEW'),
    (6, 1, 2, '2026-10-14', 'Coop Konsum',          -250.00, 3,    'MANUAL',     0, 0, 0, 'VERIFIED'),
    (7, 1, 1, '2026-10-16', 'Kaffe Espresso',        -50.00, NULL, 'UNASSIGNED', 0, 0, 0, 'NEEDS_REVIEW'),
    (8, 1, 1, '2026-10-18', 'Ränta Sparkonto',       100.00, 2,    'MANUAL',     0, 1, 0, 'VERIFIED'),
    (9, 2, 4, '2026-10-20', 'Familj 2 Hemlig',      -900.00, NULL, 'UNASSIGNED', 0, 0, 0, 'NEEDS_REVIEW');
");

$svc = new TransactionService($pdo);

// 1. Tecknat beloppsfilter [-1000, -200] & svenskt decimalkomma
$signed = $svc->listTransactions(1, ['min_amount' => '-1000', 'max_amount' => '-200', 'abs_amount' => '0'], 1);
$signedAmts = array_column($signed['transactions'], 'amount_sek');
sort($signedAmts);
$assert(
    count($signed['transactions']) === 2 && in_array('-850.00', $signedAmts, true) && in_array('-250.00', $signedAmts, true),
    'Signed min=-1000 max=-200 matches exactly -850 and -250',
    json_encode($signedAmts)
);

// Svenskt decimalkomma & mellanslag + omvänd min/max
$svDec = $svc->listTransactions(1, ['min_amount' => '-850,00', 'max_amount' => '-1 000,50', 'abs_amount' => '0'], 1);
$svAmts = array_column($svDec['transactions'], 'amount_sek');
$assert(
    count($svDec['transactions']) === 2 && in_array('-1000.50', $svAmts, true) && in_array('-850.00', $svAmts, true),
    'Swedish decimal comma & space (-1 000,50) and auto-swap min>max work',
    json_encode($svAmts)
);

// 2. Absolutbelopp (±): 500–1500
$abs = $svc->listTransactions(1, ['min_amount' => '500', 'max_amount' => '1500', 'abs_amount' => '1'], 1);
$absAmts = array_column($abs['transactions'], 'amount_sek');
$assert(
    count($abs['transactions']) === 3
    && in_array('-850.00', $absAmts, true)
    && in_array('-1000.50', $absAmts, true)
    && in_array('1200.00', $absAmts, true)
    && !in_array('-250.00', $absAmts, true)
    && !in_array('-5000.00', $absAmts, true),
    'abs_amount=1 min=500 max=1500 matches -1000.50, -850.00, +1200.00 only',
    json_encode($absAmts)
);

// 3. Serverside sortering på samtliga 6 kolumner + paginering
$amtAscP1 = $svc->listTransactions(1, ['sort_by' => 'amount', 'sort_dir' => 'asc', 'limit' => '2', 'page' => '1'], 1);
$amtAscP2 = $svc->listTransactions(1, ['sort_by' => 'amount', 'sort_dir' => 'asc', 'limit' => '2', 'page' => '2'], 1);
$assert(
    array_column($amtAscP1['transactions'], 'amount_sek') === ['-5000.00', '-1000.50']
    && array_column($amtAscP2['transactions'], 'amount_sek') === ['-850.00', '-250.00'],
    'Amount ASC sorts numerically across pagination (page 1 & 2)',
    json_encode([array_column($amtAscP1['transactions'], 'amount_sek'), array_column($amtAscP2['transactions'], 'amount_sek')])
);

$amtDesc = $svc->listTransactions(1, ['sort_by' => 'amount', 'sort_dir' => 'desc', 'limit' => '3', 'page' => '1'], 1);
$assert(
    array_column($amtDesc['transactions'], 'amount_sek') === ['20000.00', '1200.00', '100.00'],
    'Amount DESC returns largest signed values first',
    json_encode(array_column($amtDesc['transactions'], 'amount_sek'))
);

$descAsc = $svc->listTransactions(1, ['sort_by' => 'description', 'sort_dir' => 'asc', 'limit' => '2'], 1);
$assert(
    array_column($descAsc['transactions'], 'description_clean') === ['Alfa Bolån', 'Coop Konsum'],
    'Description ASC sorts alphabetically',
    json_encode(array_column($descAsc['transactions'], 'description_clean'))
);

$acctDesc = $svc->listTransactions(1, ['sort_by' => 'account', 'sort_dir' => 'desc', 'limit' => '2'], 1);
$assert(
    $acctDesc['transactions'][0]['account_display_name'] === 'SAS EuroBonus',
    'Account DESC puts SAS EuroBonus first',
    json_encode(array_column($acctDesc['transactions'], 'account_display_name'))
);

$catDesc = $svc->listTransactions(1, ['sort_by' => 'category', 'sort_dir' => 'desc', 'limit' => '2'], 1);
$assert(
    $catDesc['transactions'][0]['category_name'] === 'Lön',
    'Category DESC puts Lön first',
    json_encode(array_column($catDesc['transactions'], 'category_name'))
);

$statusAsc = $svc->listTransactions(1, ['sort_by' => 'status', 'sort_dir' => 'asc', 'limit' => '3'], 1);
$assert(
    $statusAsc['transactions'][0]['review_status'] === 'NEEDS_REVIEW',
    'Status ASC puts NEEDS_REVIEW first',
    json_encode(array_column($statusAsc['transactions'], 'review_status'))
);

// Tab-kompatibilitet
$reviewFiltered = $svc->listTransactions(1, ['tab' => 'review', 'min_amount' => '1000', 'abs_amount' => '1', 'sort_by' => 'amount', 'sort_dir' => 'desc'], 1);
$assert(
    array_column($reviewFiltered['transactions'], 'amount_sek') === ['1200.00', '-1000.50'],
    'Review tab combines abs amount filter and amount DESC sort',
    json_encode(array_column($reviewFiltered['transactions'], 'amount_sek'))
);

// 4. Säkerhet: SQL-injektionsförsök + multi-tenant + privat pension
$sqli = $svc->listTransactions(1, ['sort_by' => '1;DROP TABLE users', 'sort_dir' => 'INVALID'], 1);
$assert(
    $sqli['sort_by'] === 'date' && $sqli['sort_dir'] === 'desc' && count($sqli['transactions']) === 8,
    'Invalid sort_by/sort_dir safely fall back to date/desc without SQL error'
);

$usersAlive = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$assert($usersAlive === 2, 'users table is untouched after SQLi sort_by probe');

$fam2 = $svc->listTransactions(2, [], 2);
$assert(
    count($fam2['transactions']) === 1 && $fam2['transactions'][0]['description_clean'] === 'Familj 2 Hemlig',
    'TenantGuard isolation: family 2 sees only its own row'
);

$blockedPension = false;
try {
    $svc->listTransactions(1, ['account_id' => '3'], 1);
} catch (RuntimeException $e) {
    $blockedPension = ($e->getCode() === 403);
}
$assert($blockedPension, 'Private PENSION account of another user is blocked with 403');

// 5. Frontend & cache-busting statiska kontroller
$root = dirname(__DIR__);
$txJs = (string) @file_get_contents($root . '/public/assets/transactions.js');
$indexHtml = (string) @file_get_contents($root . '/public/index.html');
$swJs = (string) @file_get_contents($root . '/public/sw.js');
$assert(
    str_contains($txJs, 'id="filter-reset-btn"')
    && str_contains($txJs, 'id="filter-min-amount"')
    && str_contains($txJs, 'id="filter-max-amount"')
    && str_contains($txJs, 'id="filter-abs-amount"')
    && str_contains($txJs, 'th-sort-btn')
    && str_contains($txJs, 'aria-sort='),
    'transactions.js contains Nollställ, min/max amount, abs checkbox and accessible sortable headers'
);
$versionTxt = trim((string) @file_get_contents($root . '/VERSION'));
$assert(
    str_contains($txJs, 'id="cat-picker-backdrop"')
    && str_contains($txJs, 'id="cat-picker-popover"')
    && str_contains($txJs, 'fixed z-50 w-72'),
    'transactions.js renders category picker as fixed overlay outside overflow-hidden table'
);
$assert(
    str_contains($indexHtml, '/assets/transactions.js?v=' . $versionTxt) && str_contains($swJs, 'min-ekonomi-static-v' . $versionTxt),
    'index.html and sw.js match current VERSION (' . $versionTxt . ')'
);

echo "\nTotalt: {$pass} PASS, {$fail} FAIL\n";
exit($fail > 0 ? 1 : 0);
