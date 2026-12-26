#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifiering av database/seed_demo_family.sql och database/cleanup_demo_family.sql.
 * Körs via CLI: php -d extension=pdo_sqlite tests/verify_demo_seed.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

define('MIN_EKONOMI_SKIP_ENV_LOAD', true);
require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Accounts\AccountService;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Pension\PensionOverviewService;
use MinEkonomi\Services\AI\AiUsageService;
use MinEkonomi\Services\Budget\BudgetAndForecastEngine;
use MinEkonomi\Services\Dashboard\DashboardAnalyticsService;
use MinEkonomi\Services\Investments\AssetDetailService;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
use MinEkonomi\Services\News\DailyNewsSweepService;
use MinEkonomi\Services\News\WeeklyNewsletterService;
use MinEkonomi\Services\Transactions\TransactionService;

$passed = 0;
$failed = 0;

$assert = static function (bool $cond, string $label) use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$label}\n");
    }
};

$root = dirname(__DIR__);
$schemaSql = (string) file_get_contents($root . '/database/schema.sql');
$seedSql = (string) file_get_contents($root . '/database/seed_demo_family.sql');
$cleanupSql = (string) file_get_contents($root . '/database/cleanup_demo_family.sql');

$assert($seedSql !== '' && $cleanupSql !== '', 'Båda SQL-filerna finns och är läsbara');

// -----------------------------------------------------------------------------
// 1. Statisk säkerhets- och schemavalidering mot database/schema.sql
// -----------------------------------------------------------------------------
foreach (['seed_demo_family.sql' => $seedSql, 'cleanup_demo_family.sql' => $cleanupSql] as $fname => $sql) {
    $noComments = (string) preg_replace('/^\s*--.*$/m', '', $sql);
    $assert(!preg_match('/\bTRUNCATE\b/i', $noComments), "{$fname} innehåller inget TRUNCATE");
    $assert(!preg_match('/\bDROP\s+TABLE\b/i', $noComments), "{$fname} innehåller inget DROP TABLE");
    $assert(!preg_match('/\bINSERT\s+(?:IGNORE\s+)?INTO\s+`?chat_(?:sessions|messages)`?/i', $noComments), "{$fname} sätter aldrig in okrypterade rader i chat_sessions/chat_messages");
}

// Parse CREATE TABLE definitions from schema.sql
$schemaTables = [];
if (preg_match_all('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`([a-z_]+)`\s*\((.*?)\)\s*ENGINE=/is', $schemaSql, $m, PREG_SET_ORDER)) {
    foreach ($m as $match) {
        $tName = $match[1];
        $body = $match[2];
        $cols = [];
        $required = [];
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            $t = trim($line);
            if ($t === '' || preg_match('/^(PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FULLTEXT)\b/i', $t)) {
                continue;
            }
            if (preg_match('/^`([a-z0-9_]+)`\s+(.*)$/i', $t, $cm)) {
                $colName = $cm[1];
                $colDef = $cm[2];
                $cols[$colName] = $colDef;
                $isNotNull = stripos($colDef, 'NOT NULL') !== false;
                $hasDefault = stripos($colDef, 'DEFAULT ') !== false;
                $isAuto = stripos($colDef, 'AUTO_INCREMENT') !== false;
                if ($isNotNull && !$hasDefault && !$isAuto) {
                    $required[] = $colName;
                }
            }
        }
        $schemaTables[$tName] = ['cols' => $cols, 'required' => $required];
    }
}
$assert(count($schemaTables) >= 48, 'schema.sql parsades (' . count($schemaTables) . ' tabeller)');

// Verify all INSERT INTO statements in seed_demo_family.sql
preg_match_all('/INSERT\s+(IGNORE\s+)?INTO\s+`([a-z_]+)`\s*\(([^)]+)\)/is', $seedSql, $insMatches, PREG_SET_ORDER);
$assert(count($insMatches) >= 40, 'seed_demo_family.sql innehåller minst 40 INSERT-satser (' . count($insMatches) . ')');

$globalTables = ['global_assets', 'daily_prices', 'fx_rates'];
$badCols = [];
$missingRequired = [];
$globalWithoutIgnore = [];

foreach ($insMatches as $im) {
    $isIgnore = trim($im[1]) !== '';
    $tbl = $im[2];
    $colList = array_map(static fn (string $c): string => trim($c, " \t\r\n`"), explode(',', $im[3]));

    if (!isset($schemaTables[$tbl])) {
        $badCols[] = "Okänd tabell: {$tbl}";
        continue;
    }
    if (in_array($tbl, $globalTables, true) && !$isIgnore) {
        $globalWithoutIgnore[] = $tbl;
    }
    foreach ($colList as $c) {
        if (!isset($schemaTables[$tbl]['cols'][$c])) {
            $badCols[] = "{$tbl}.{$c}";
        }
    }
    foreach ($schemaTables[$tbl]['required'] as $req) {
        if (!in_array($req, $colList, true)) {
            $missingRequired[] = "{$tbl}.{$req}";
        }
    }
}
$assert($badCols === [], 'Alla tabeller/kolumner i seed_demo_family.sql finns i schema.sql' . ($badCols ? ' (' . implode(', ', $badCols) . ')' : ''));
$assert($missingRequired === [], 'Alla NOT NULL-kolumner utan default fylls i seed_demo_family.sql' . ($missingRequired ? ' (' . implode(', ', $missingRequired) . ')' : ''));
$assert($globalWithoutIgnore === [], 'Globala tabeller använder strikt INSERT IGNORE');

// Verify all DELETE FROM tables in cleanup_demo_family.sql exist in schema.sql
preg_match_all('/DELETE\s+FROM\s+`([a-z_]+)`/i', $cleanupSql, $delMatches);
$badDel = [];
foreach ($delMatches[1] as $dt) {
    if (!isset($schemaTables[$dt])) {
        $badDel[] = $dt;
    }
}
$assert($badDel === [], 'Alla tabeller i cleanup_demo_family.sql finns i schema.sql');
$assert(str_contains($seedSql, 'VALUES (@demo_family_id,') && str_contains($seedSql, 'NULL, NULL,'), 'accounts sätter account_number_enc & account_number_bidx till NULL');

// Verify embedded JSON in reports is valid
preg_match_all("/\(@demo_family_id, @fa_(?:inve|atco), 2026, 'Q3', '(\{.*?\})', 'SEK'/s", $seedSql, $repMatches);
$assert(count($repMatches[1]) === 2, '2 kvartalsrapportanalyser hittades i seed_demo_family.sql');
foreach ($repMatches[1] as $idx => $rawJson) {
    $unescaped = str_replace(["''", '\\\\', '\\n', '\\r'], ["'", '\\', "\n", "\r"], $rawJson);
    $decoded = json_decode($unescaped, true);
    $ok = is_array($decoded)
        && isset($decoded['1_sektor_och_bolagstyp'], $decoded['2_radata_och_finansiella_nyckeltal'], $decoded['3_sekventiell_analys'], $decoded['4_risker_och_mojligheter'], $decoded['5_fundamentalt_varderingsresonemang'], $decoded['6_teoretiska_varderingsscenarier']);
    $assert($ok, 'Rapport #' . ($idx + 1) . ' har giltig 6-sektions JSON');
}

// -----------------------------------------------------------------------------
// 2. Exekvering mot in-memory SQLite (med parallell "produktionsfamilj")
// -----------------------------------------------------------------------------
function convertMysqlSchemaToSqlite(string $mysqlSql): string
{
    $out = [];
    if (!preg_match_all('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`([a-z_]+)`\s*\((.*?)\)\s*ENGINE=/is', $mysqlSql, $matches, PREG_SET_ORDER)) {
        throw new RuntimeException('Kunde inte parsa schema.sql');
    }
    foreach ($matches as $m) {
        $tbl = $m[1];
        $body = $m[2];
        $sqliteLines = [];
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            $t = trim(rtrim(trim($line), ','));
            if ($t === '') {
                continue;
            }
            if (preg_match('/^(UNIQUE\s+)?KEY\b/i', $t)) {
                continue;
            }
            if (preg_match('/^PRIMARY\s+KEY/i', $t) && str_contains($body, 'AUTO_INCREMENT')) {
                continue;
            }
            if (preg_match('/^CONSTRAINT\s+/i', $t)) {
                $sqliteLines[] = preg_replace('/^CONSTRAINT\s+`[^`]+`\s+/i', '', $t);
                continue;
            }
            if (preg_match('/^`([a-z0-9_]+)`\s+(.*)$/i', $t, $cm)) {
                $col = $cm[1];
                $def = $cm[2];
                $def = preg_replace("/\s+COMMENT\s+'[^']*'/i", '', $def) ?? $def;
                $def = preg_replace('/\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP/i', '', $def) ?? $def;
                if (stripos($def, 'AUTO_INCREMENT') !== false) {
                    $sqliteLines[] = "`{$col}` INTEGER PRIMARY KEY AUTOINCREMENT";
                    continue;
                }
                $def = preg_replace('/\b(?:BIG|MEDIUM|SMALL|TINY)?INT(?:\(\d+\))?\s+UNSIGNED\b/i', 'INTEGER', $def) ?? $def;
                $def = preg_replace('/\b(?:BIG|MEDIUM|SMALL|TINY)?INT(?:\(\d+\))?\b/i', 'INTEGER', $def) ?? $def;
                $def = preg_replace('/\bDECIMAL\([^)]+\)/i', 'REAL', $def) ?? $def;
                $def = preg_replace('/\bENUM\([^)]+\)/i', 'TEXT', $def) ?? $def;
                $def = preg_replace('/\b(?:VAR)?CHAR\(\d+\)/i', 'TEXT', $def) ?? $def;
                $def = preg_replace('/\b(?:LONG|MEDIUM)?TEXT\b/i', 'TEXT', $def) ?? $def;
                $def = preg_replace('/\bJSON\b/i', 'TEXT', $def) ?? $def;
                $def = preg_replace('/\bDATETIME\b|\bDATE\b/i', 'TEXT', $def) ?? $def;
                $sqliteLines[] = "`{$col}` {$def}";
            }
        }
        $out[] = "CREATE TABLE `{$tbl}` (\n  " . implode(",\n  ", $sqliteLines) . "\n);";
    }
    // Add minimal UNIQUE constraints needed for INSERT OR IGNORE / ON CONFLICT
    $out[] = 'CREATE UNIQUE INDEX uq_ga_isin ON global_assets (isin);';
    $out[] = 'CREATE UNIQUE INDEX uq_dp_ad ON daily_prices (global_asset_id, price_date);';
    $out[] = 'CREATE UNIQUE INDEX uq_fx_pd ON fx_rates (base_currency, quote_currency, rate_date);';
    $out[] = 'CREATE UNIQUE INDEX uq_users_email ON users (email);';
    $out[] = 'CREATE UNIQUE INDEX uq_fam_slug ON families (slug);';
    return implode("\n\n", $out);
}

/**
 * Kör MySQL-skript med @variabler, LAST_INSERT_ID(), CONCAT(), INSERT IGNORE & ON DUPLICATE KEY mot SQLite.
 */
function runMysqlScriptOnSqlite(PDO $pdo, string $sql): void
{
    $vars = [];
    // Strip -- comments (line-based)
    $cleanLines = [];
    foreach (preg_split('/\r?\n/', $sql) ?: [] as $line) {
        if (preg_match('/^\s*--/', $line)) {
            continue;
        }
        $line = preg_replace('/\s+--\s+.*$/', '', $line) ?? $line;
        $cleanLines[] = $line;
    }
    $clean = implode("\n", $cleanLines);

    // Split on semicolons outside single-quoted strings
    $stmts = [];
    $buf = '';
    $inStr = false;
    $len = strlen($clean);
    for ($i = 0; $i < $len; $i++) {
        $ch = $clean[$i];
        if ($inStr) {
            $buf .= $ch;
            if ($ch === '\\' && $i + 1 < $len) {
                $buf .= $clean[$i + 1];
                $i++;
            } elseif ($ch === "'") {
                if ($i + 1 < $len && $clean[$i + 1] === "'") {
                    $buf .= "'";
                    $i++;
                } else {
                    $inStr = false;
                }
            }
        } else {
            if ($ch === "'") {
                $inStr = true;
                $buf .= $ch;
            } elseif ($ch === ';') {
                $s = trim($buf);
                if ($s !== '') {
                    $stmts[] = $s;
                }
                $buf = '';
            } else {
                $buf .= $ch;
            }
        }
    }

    $substVars = static function (string $s) use (&$vars, $pdo): string {
        return preg_replace_callback(
            "/'(?:''|[^'])*'|@[a-z_][a-z0-9_]*/i",
            static function (array $m) use (&$vars, $pdo): string {
                $tok = $m[0];
                if ($tok[0] === "'") {
                    return $tok;
                }
                if (!array_key_exists($tok, $vars) || $vars[$tok] === null) {
                    return 'NULL';
                }
                $v = $vars[$tok];
                if (is_int($v) || is_float($v)) {
                    return (string) $v;
                }
                return $pdo->quote((string) $v);
            },
            $s
        ) ?? $s;
    };

    $lastInsertId = 0;

    foreach ($stmts as $stmt) {
        if (preg_match('/^SET\s+NAMES\b/i', $stmt) || preg_match('/^SELECT\s+(IF\(|@demo_family_id\s+AS)/is', $stmt)) {
            continue;
        }

        // Convert MySQL backslash escapes inside single-quoted string literals to SQLite '' escapes
        $stmt = preg_replace_callback("/'((?:\\\\.|''|[^'\\\\])*)'/s", static function (array $m): string {
            $inner = str_replace(["\\'", '\\\\', '\\n', '\\r', '\\"'], ["''", '\\', "\n", "\r", '"'], $m[1]);
            return "'{$inner}'";
        }, $stmt) ?? $stmt;

        if (preg_match('/^SET\s+(@[a-z_][a-z0-9_]*)\s*=\s*(.+)$/is', $stmt, $sm)) {
            $varName = $sm[1];
            $expr = trim($sm[2]);
            if (preg_match('/^LAST_INSERT_ID\(\)$/i', $expr)) {
                $vars[$varName] = $lastInsertId;
            } elseif (preg_match('/^\(\s*(SELECT\b.*)\s*\)$/is', $expr, $qMatch)) {
                $qSql = $substVars($qMatch[1]);
                $val = $pdo->query($qSql)->fetchColumn();
                $vars[$varName] = $val === false ? null : (is_numeric($val) ? (int) $val : (string) $val);
            } else {
                $exprSql = $substVars($expr);
                $val = $pdo->query("SELECT {$exprSql}")->fetchColumn();
                $vars[$varName] = $val === false ? null : $val;
            }
            continue;
        }

        $execSql = $substVars($stmt);
        $execSql = preg_replace('/\bINSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', $execSql) ?? $execSql;
        // Convert MySQL ON DUPLICATE KEY UPDATE on users -> INSERT OR IGNORE + UPDATE
        if (preg_match('/^INSERT\s+INTO\s+`users`.*ON\s+DUPLICATE\s+KEY\s+UPDATE/is', $execSql)) {
            $execSql = preg_replace('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE.*$/is', '', $execSql) ?? $execSql;
            $execSql = preg_replace('/^INSERT\s+INTO\b/i', 'INSERT OR IGNORE INTO', $execSql) ?? $execSql;
        }
        // Convert MySQL CONCAT(...) -> SQLite string concatenation
        while (preg_match('/CONCAT\(([^()]+)\)/i', $execSql, $cm)) {
            $parts = [];
            $pBuf = '';
            $pInStr = false;
            $pLen = strlen($cm[1]);
            for ($pi = 0; $pi < $pLen; $pi++) {
                $pch = $cm[1][$pi];
                if ($pInStr) {
                    $pBuf .= $pch;
                    if ($pch === "'") {
                        if ($pi + 1 < $pLen && $cm[1][$pi + 1] === "'") {
                            $pBuf .= "'";
                            $pi++;
                        } else {
                            $pInStr = false;
                        }
                    }
                } else {
                    if ($pch === "'") {
                        $pInStr = true;
                        $pBuf .= $pch;
                    } elseif ($pch === ',') {
                        $parts[] = trim($pBuf);
                        $pBuf = '';
                    } else {
                        $pBuf .= $pch;
                    }
                }
            }
            if (trim($pBuf) !== '') {
                $parts[] = trim($pBuf);
            }
            $execSql = str_replace($cm[0], '(' . implode(' || ', $parts) . ')', $execSql);
        }

        $pdo->exec($execSql);
        if (stripos($execSql, 'INSERT') === 0) {
            $lastInsertId = (int) $pdo->lastInsertId();
        }
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('PRAGMA foreign_keys = ON;');
$pdo->exec(convertMysqlSchemaToSqlite($schemaSql));

// Seed global sectors needed by seed_demo_family.sql
$globalSectors = [
    'Industri & Verkstad', 'Teknik & Mjukvara', 'Hälsovård & Läkemedel',
    'Finans & Investmentbolag', 'Fastighet', 'Energi & Råvaror',
    'Konsument & Handel', 'Telekom & Media', 'Försvar & Säkerhet', 'Övrigt',
];
$secIns = $pdo->prepare('INSERT INTO sectors (family_id, name, is_active, sort_order) VALUES (NULL, :n, 1, :s)');
foreach ($globalSectors as $i => $sn) {
    $secIns->execute([':n' => $sn, ':s' => ($i + 1) * 10]);
}

// Create a parallel "production" family to prove zero side effects
$pdo->exec("INSERT INTO families (name, slug, currency, is_active) VALUES ('Familjen Riktig', 'familjen-riktig', 'SEK', 1)");
$realFamId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO users (email, display_name, is_system_admin, is_active) VALUES ('riktig@example.se', 'Riktig Användare', 0, 1)");
$realUserId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES ({$realFamId}, {$realUserId}, 'FAMILY_ADMIN', 1)");
$pdo->exec("INSERT INTO accounts (family_id, account_category, institution, display_name, currency, opening_balance_sek, is_active) VALUES ({$realFamId}, 'LIQUID_BANK', 'Skandiabanken', 'Riktigt Konto', 'SEK', 99000.00, 1)");
$pdo->exec("INSERT INTO global_assets (isin, ticker, name, asset_type, currency, is_active) VALUES ('SE0015811963', 'INVE-B', 'BEVARAD_PRODUKTIONSPOST', 'STOCK', 'SEK', 1)");

// Run seed TWICE to verify 100% idempotency!
runMysqlScriptOnSqlite($pdo, $seedSql);
$countAfter1 = (int) $pdo->query("SELECT COUNT(*) FROM bank_transactions")->fetchColumn();
runMysqlScriptOnSqlite($pdo, $seedSql);
$countAfter2 = (int) $pdo->query("SELECT COUNT(*) FROM bank_transactions")->fetchColumn();

$assert($countAfter1 === $countAfter2 && $countAfter1 >= 100, "seed_demo_family.sql är 100 % idempotent ({$countAfter1} banktransaktioner efter dubbel körning)");
$preservedName = (string) $pdo->query("SELECT name FROM global_assets WHERE isin = 'SE0015811963'")->fetchColumn();
$assert($preservedName === 'BEVARAD_PRODUKTIONSPOST', 'INSERT IGNORE skrev aldrig över befintlig global_assets-rad');
$assert((int) $pdo->query("SELECT COUNT(*) FROM families WHERE name = 'Familjen Demo'")->fetchColumn() === 1, 'Exakt 1 Familjen Demo existerar');
$assert((int) $pdo->query("SELECT COUNT(*) FROM chat_sessions")->fetchColumn() === 0 && (int) $pdo->query("SELECT COUNT(*) FROM chat_messages")->fetchColumn() === 0, 'chat_sessions & chat_messages är tomma');

// Lookup IDs for service verification
$demoFamId = (int) $pdo->query("SELECT id FROM families WHERE slug = 'familjen-demo'")->fetchColumn();
$annaId = (int) $pdo->query("SELECT id FROM users WHERE email = 'demo.admin@example.com'")->fetchColumn();
$erikId = (int) $pdo->query("SELECT id FROM users WHERE email = 'demo.member@example.com'")->fetchColumn();
$investorId = (int) $pdo->query("SELECT id FROM family_assets WHERE family_id = {$demoFamId} AND ticker = 'INVE-B'")->fetchColumn();

Database::setConnection($pdo);

// -----------------------------------------------------------------------------
// 3. Verifiera riktiga PHP-tjänster mot seedad Familjen Demo
// -----------------------------------------------------------------------------
$accService = new AccountService($pdo);
$annaAccounts = $accService->listAccounts($demoFamId, true, $annaId, 'include');
$erikAccounts = $accService->listAccounts($demoFamId, true, $erikId, 'include');
$annaNames = array_column($annaAccounts, 'display_name');
$erikNames = array_column($erikAccounts, 'display_name');

$assert(in_array('Tjänstepension Avanza', $annaNames, true) && in_array('ITP1 Traditionell', $annaNames, true), 'Anna ser sina egna 2 pensionskonton');
$assert(in_array('Eriks Tjänstepension', $annaNames, true), 'Anna ser Eriks Tjänstepension (AMF) via READ_ONLY-fullmakt');
$assert(!in_array('Eriks Privata IPS', $annaNames, true), 'Anna ser INTE Eriks Privata IPS trots FAMILY_ADMIN');
$assert(in_array('Eriks Privata IPS', $erikNames, true), 'Erik ser sitt eget privata IPS-konto');

$dash = (new DashboardAnalyticsService($pdo))->getOverview($demoFamId, ['year' => 2026, 'period_mode' => 'FULL_YEAR', 'include_pension' => 1, 'include_real_estate' => 1], $annaId);
$assert(is_array($dash['kpis'] ?? null) && count($dash['accounts_by_class'] ?? []) === 7, 'DashboardAnalyticsService returnerar samtliga 7 kontoklasser utan fel');

$budget = (new BudgetAndForecastEngine($pdo))->getBudgetOverview($demoFamId, 2026, BudgetAndForecastEngine::EXTRAORDINARY_EXCLUDE, 12);
$assert(!empty($budget['has_budget']) && (int) ($budget['latest_version']['version_no'] ?? 0) === 2, 'BudgetAndForecastEngine hittar budget v1 & revidering v2');

$txSvc = new TransactionService($pdo);
$txRev = $txSvc->listTransactions($demoFamId, ['tab' => 'review', 'per_page' => 50], $annaId);
$txExt = $txSvc->listTransactions($demoFamId, ['tab' => 'extraordinary', 'per_page' => 50], $annaId);
$txTrn = $txSvc->listTransactions($demoFamId, ['tab' => 'transfers', 'per_page' => 50], $annaId);
$assert((int) ($txRev['counts']['review'] ?? 0) === 8, 'Granskningskön har exakt 8 AI_PENDING-transaktioner');
$assert((int) ($txExt['counts']['extraordinary'] ?? 0) === 3, 'Extraordinära fliken har exakt 3 poster');
$assert((int) ($txTrn['counts']['transfers'] ?? 0) === 8, 'Interna överföringar har 4 parade par (8 rader)');

// Split sum check
$splitCheck = $pdo->query("SELECT bt.id, bt.amount_sek, ROUND(SUM(ts.amount_sek), 2) AS sum_s FROM bank_transactions bt INNER JOIN transaction_splits ts ON ts.bank_transaction_id = bt.id GROUP BY bt.id, bt.amount_sek")->fetchAll();
$assert(count($splitCheck) === 2, 'Exakt 2 splittade transaktioner existerar');
foreach ($splitCheck as $sc) {
    $assert(abs((float) $sc['amount_sek'] - (float) $sc['sum_s']) < 0.001, "Split för tx #{$sc['id']} summerar exakt till originalbelopp");
}

$portfolio = (new PortfolioOverviewService($pdo))->getOverview($demoFamId, null, true, null, $annaId, 'include');
$assert(count($portfolio['holdings'] ?? []) >= 5, 'PortfolioOverviewService laddar portföljinnehav utan fel');

$assetDetail = (new AssetDetailService($pdo))->getAssetDetail($demoFamId, $investorId, $annaId, 'include');
$assert(count($assetDetail['reports'] ?? []) === 1 && ($assetDetail['latest_valuation']['neutral_min'] ?? null) !== null, 'AssetDetailService visar Investor B Q3 2026-rapport & värderingsband');

$pensionAnna = (new PensionOverviewService($pdo))->getOverview($demoFamId, $annaId);
$pensionNames = array_column($pensionAnna['accounts'] ?? [], 'display_name');
$assert(count($pensionNames) === 3 && !in_array('Eriks Privata IPS', $pensionNames, true), 'PensionOverviewService (Anna) visar exakt 3 konton (2 egna + 1 fullmakt)');

$newsFeed = (new DailyNewsSweepService($pdo))->getFeed($demoFamId, ['days' => 30]);
$assert(count($newsFeed['items'] ?? []) === 8, 'DailyNewsSweepService returnerar samtliga 8 demonyheter');

$nlSvc = new WeeklyNewsletterService($pdo);
$nlRes = $nlSvc->listNewsletters($demoFamId);
$nlItems = $nlRes['items'] ?? [];
$assert(count($nlItems) === 2, 'WeeklyNewsletterService returnerar 2 veckobrev (2026-W51, 2026-W52)');
foreach ($nlItems as $nl) {
    $yw = (string) ($nl['year_week'] ?? '');
    $nlDetail = $nlSvc->listNewsletters($demoFamId, $yw);
    $cards = $nlDetail['selected']['cards'] ?? [];
    $assert(is_array($cards) && count($cards) >= 2, "Veckobrev {$yw} har giltig asset_cards_json (" . count($cards) . ' kort)');
}

$annaCtx = new TenantContext(
    $annaId,
    'demo.admin@example.com',
    'Anna Demo',
    false,
    $demoFamId,
    'Familjen Demo',
    TenantContext::ROLE_FAMILY_ADMIN,
    120,
    'test-csrf'
);
$usage = (new AiUsageService($pdo))->getUsageReport($annaCtx, ['months' => 12]);
$assert((int) ($usage['kpis']['period_calls'] ?? 0) === 15, 'AiUsageService summerar samtliga 15 syntetiska AI-kostnadsloggar');

// -----------------------------------------------------------------------------
// 4. Rensningstest (cleanup_demo_family.sql) — produktionsfamiljen 100 % intakt
// -----------------------------------------------------------------------------
runMysqlScriptOnSqlite($pdo, $cleanupSql);
$assert((int) $pdo->query("SELECT COUNT(*) FROM families WHERE slug = 'familjen-demo'")->fetchColumn() === 0, 'cleanup_demo_family.sql tog bort Familjen Demo');
$assert((int) $pdo->query("SELECT COUNT(*) FROM users WHERE email IN ('demo.admin@example.com','demo.member@example.com')")->fetchColumn() === 0, 'cleanup_demo_family.sql tog bort demo-användarna');
$assert((int) $pdo->query("SELECT COUNT(*) FROM accounts WHERE family_id = {$demoFamId}")->fetchColumn() === 0, '0 konton kvar för Familjen Demo');
$assert((int) $pdo->query("SELECT COUNT(*) FROM families WHERE id = {$realFamId}")->fetchColumn() === 1, 'Familjen Riktig är 100 % orörd');
$assert((int) $pdo->query("SELECT COUNT(*) FROM accounts WHERE family_id = {$realFamId}")->fetchColumn() === 1, 'Familjen Riktigs konto är 100 % orört');
$assert((int) $pdo->query("SELECT COUNT(*) FROM global_assets WHERE isin = 'SE0015811963'")->fetchColumn() === 1, 'Globala tabeller är 100 % orörda');

echo "\nResultat: {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);
