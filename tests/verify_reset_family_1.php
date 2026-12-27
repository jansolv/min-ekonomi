#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifiering av database/reset_family_1_data.sql
 * Körs via CLI: php -d extension=pdo_sqlite tests/verify_reset_family_1.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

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
$resetSql = (string) file_get_contents($root . '/database/reset_family_1_data.sql');

$assert($schemaSql !== '' && $resetSql !== '', 'schema.sql och reset_family_1_data.sql finns och är läsbara');

// -----------------------------------------------------------------------------
// 1. Statisk säkerhets- och schemavalidering
// -----------------------------------------------------------------------------
$noComments = (string) preg_replace('/^\s*--.*$/m', '', $resetSql);
$assert(!preg_match('/\bTRUNCATE\b/i', $noComments), 'reset_family_1_data.sql innehåller inget aktivt TRUNCATE');
$assert(!preg_match('/\bDROP\s+TABLE\b/i', $noComments), 'reset_family_1_data.sql innehåller inget aktivt DROP TABLE');
$assert(str_contains($noComments, "WHERE `id` = 1 AND `slug` = 'solvhammar-i-karsta'"), 'Dubbel familjekontroll (id = 1 AND slug = solvhammar-i-karsta) finns');
$assert(preg_match('/\bSTART\s+TRANSACTION\s*;/i', $noComments) === 1, 'START TRANSACTION finns');
$assert(preg_match('/\bCOMMIT\s*;/i', $noComments) === 1, 'COMMIT finns');

// Parse CREATE TABLE definitions from schema.sql
$schemaTables = [];
if (preg_match_all('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`([a-z_]+)`\s*\((.*?)\)\s*ENGINE=/is', $schemaSql, $m, PREG_SET_ORDER)) {
    foreach ($m as $match) {
        $tName = $match[1];
        $body = $match[2];
        $cols = [];
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            $t = trim($line);
            if ($t === '' || preg_match('/^(PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FULLTEXT)\b/i', $t)) {
                continue;
            }
            if (preg_match('/^`([a-z0-9_]+)`\s+/i', $t, $cm)) {
                $cols[$cm[1]] = true;
            }
        }
        $schemaTables[$tName] = $cols;
    }
}
$assert(count($schemaTables) === 48, 'schema.sql parsades (' . count($schemaTables) . ' tabeller)');

$protectedTables = [
    'families', 'users', 'family_memberships', 'invitations', 'login_tokens', 'user_sessions', 'audit_logs',
    'category_groups', 'categories', 'categorization_rules', 'budget_versions', 'budget_lines',
    'family_newsletter_settings', 'ai_usage_logs',
    'global_assets', 'daily_prices', 'fx_rates', 'sectors', 'kpi_definitions',
];

// Check every active DELETE FROM statement
preg_match_all('/DELETE\s+FROM\s+`([a-z_]+)`\s+WHERE\s+([^;]+);/is', $noComments, $delMatches, PREG_SET_ORDER);
$assert(count($delMatches) >= 25, 'reset_family_1_data.sql innehåller förväntat antal DELETE-satser (' . count($delMatches) . ')');

$badDelTables = [];
$missingFamilyFilter = [];
$deletedProtected = [];
foreach ($delMatches as $dm) {
    $tbl = $dm[1];
    $where = $dm[2];
    if (!isset($schemaTables[$tbl])) {
        $badDelTables[] = $tbl;
    }
    if (in_array($tbl, $protectedTables, true)) {
        $deletedProtected[] = $tbl;
    }
    if (!preg_match('/`family_id`\s*=\s*@target_family_id\b/', $where)) {
        $missingFamilyFilter[] = $tbl;
    }
}
$assert($badDelTables === [], 'Alla DELETE-tabeller finns i schema.sql' . ($badDelTables ? ' (' . implode(', ', $badDelTables) . ')' : ''));
$assert($deletedProtected === [], 'Ingen aktiv DELETE berör skyddade tabeller' . ($deletedProtected ? ' (' . implode(', ', $deletedProtected) . ')' : ''));
$assert($missingFamilyFilter === [], 'Alla DELETE-satser har WHERE `family_id` = @target_family_id' . ($missingFamilyFilter ? ' (' . implode(', ', $missingFamilyFilter) . ')' : ''));

// Check every active UPDATE statement
preg_match_all('/UPDATE\s+`([a-z_]+)`\s+SET\s+(.*?)\s+WHERE\s+([^;]+);/is', $noComments, $updMatches, PREG_SET_ORDER);
$assert(count($updMatches) === 2, 'reset_family_1_data.sql innehåller 2 UPDATE-satser (family_assets & categorization_rules)');
$badUpd = [];
foreach ($updMatches as $um) {
    $tbl = $um[1];
    $where = $um[3];
    if (!isset($schemaTables[$tbl]) || !preg_match('/`family_id`\s*=\s*@target_family_id\b/', $where)) {
        $badUpd[] = $tbl;
    }
}
$assert($badUpd === [], 'Alla UPDATE-satser matchar schema.sql och filtrerar på @target_family_id');

// Check all columns referenced with backticks in active DELETE/UPDATE statements
$badRefCols = [];
foreach ($delMatches as $dm) {
    $tbl = $dm[1];
    if (isset($schemaTables[$tbl]) && preg_match_all('/`([a-z0-9_]+)`/', $dm[2], $cm)) {
        foreach ($cm[1] as $c) {
            if (!isset($schemaTables[$tbl][$c])) {
                $badRefCols[] = "{$tbl}.{$c}";
            }
        }
    }
}
foreach ($updMatches as $um) {
    $tbl = $um[1];
    if (isset($schemaTables[$tbl])) {
        if (preg_match_all('/`([a-z0-9_]+)`\s*=/', $um[2], $cm)) {
            foreach ($cm[1] as $c) {
                if (!isset($schemaTables[$tbl][$c])) {
                    $badRefCols[] = "{$tbl}.{$c}";
                }
            }
        }
        if (preg_match_all('/`([a-z0-9_]+)`/', $um[3], $cm)) {
            foreach ($cm[1] as $c) {
                if (!isset($schemaTables[$tbl][$c])) {
                    $badRefCols[] = "{$tbl}.{$c}";
                }
            }
        }
    }
}
$assert($badRefCols === [], 'Alla refererade kolumner i DELETE/UPDATE finns i schema.sql' . ($badRefCols ? ' (' . implode(', ', $badRefCols) . ')' : ''));

// Optional ai_usage_logs DELETE is commented out
$assert(str_contains($resetSql, "-- DELETE FROM `ai_usage_logs` WHERE `family_id` = 1"), 'Valfri DELETE för ai_usage_logs är tydligt utkommenterad');

// Disk paths documented
$assert(
    str_contains($resetSql, 'storage/reports/raw/1/')
    && str_contains($resetSql, 'storage/reports/pdf_analyses/1/')
    && str_contains($resetSql, 'storage/reports/backups/1/'),
    'Fysiska rapportkataloger under storage/reports/*/1/ dokumenteras i kommentaren'
);

// -----------------------------------------------------------------------------
// 2. SQLite-hjälpare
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
    return implode("\n\n", $out);
}

/**
 * Exekverar reset_family_1_data.sql mot SQLite och returnerar resultatet av kontroll-SELECT samt @target_family_id.
 *
 * @return array{target_family_id: ?int, summary: list<array<string, mixed>>}
 */
function runResetScriptOnSqlite(PDO $pdo, string $sql): array
{
    $cleanLines = [];
    foreach (preg_split('/\r?\n/', $sql) ?: [] as $line) {
        if (preg_match('/^\s*--/', $line)) {
            continue;
        }
        $cleanLines[] = $line;
    }
    $clean = implode("\n", $cleanLines);

    $stmts = [];
    $buf = '';
    $inStr = false;
    $len = strlen($clean);
    for ($i = 0; $i < $len; $i++) {
        $ch = $clean[$i];
        if ($inStr) {
            $buf .= $ch;
            if ($ch === "'" && $i + 1 < $len && $clean[$i + 1] === "'") {
                $buf .= "'";
                $i++;
            } elseif ($ch === "'") {
                $inStr = false;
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

    $vars = ['@target_family_id' => null];
    $summary = [];

    foreach ($stmts as $stmt) {
        if (preg_match('/^SET\s+NAMES\b/i', $stmt)) {
            continue;
        }
        if (preg_match('/^SET\s+(@[a-z0-9_]+)\s*=\s*NULL$/i', $stmt, $sm)) {
            $vars[$sm[1]] = null;
            continue;
        }
        if (preg_match('/^SELECT\s+`id`\s+INTO\s+(@[a-z0-9_]+)\s+(FROM\s+.*)$/is', $stmt, $sm)) {
            $q = 'SELECT `id` ' . $sm[2];
            $val = $pdo->query($q)->fetchColumn();
            $vars[$sm[1]] = $val !== false ? (int) $val : null;
            continue;
        }
        if (preg_match('/^START\s+TRANSACTION$/i', $stmt)) {
            $pdo->beginTransaction();
            continue;
        }
        if (preg_match('/^COMMIT$/i', $stmt)) {
            $pdo->commit();
            continue;
        }

        // Substitute @target_family_id safely (int or NULL)
        $targetLit = $vars['@target_family_id'] === null ? 'NULL' : (string) $vars['@target_family_id'];
        $sqliteStmt = str_replace('@target_family_id', $targetLit, $stmt);

        if (preg_match('/^SELECT\b/i', $sqliteStmt)) {
            $res = $pdo->query($sqliteStmt);
            $summary = $res ? $res->fetchAll(PDO::FETCH_ASSOC) : [];
        } else {
            $pdo->exec($sqliteStmt);
        }
    }

    return [
        'target_family_id' => $vars['@target_family_id'],
        'summary' => $summary,
    ];
}

function seedTestDatabase(PDO $pdo, string $family1Slug): void
{
    $pdo->exec('PRAGMA foreign_keys = ON;');

    // Families
    $pdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'Sölvhammar i Kårsta', '{$family1Slug}'), (2, 'Annan Familj', 'annan-familj');");

    // Users & memberships
    $pdo->exec("INSERT INTO users (id, email, display_name) VALUES (1, 'jan@example.com', 'Jan'), (2, 'partner@example.com', 'Partner'), (3, 'other@example.com', 'Other');");
    $pdo->exec("INSERT INTO family_memberships (family_id, user_id, role) VALUES (1, 1, 'FAMILY_ADMIN'), (1, 2, 'FAMILY_MEMBER'), (2, 3, 'FAMILY_ADMIN');");
    $pdo->exec("INSERT INTO login_tokens (user_id, email, token_hash, control_code, challenge_id, expires_at) VALUES (1, 'jan@example.com', 'th1', '12', 'ch1', '2027-01-01 00:00:00');");
    $pdo->exec("INSERT INTO audit_logs (family_id, user_id, action) VALUES (1, 1, 'TEST_ACTION'), (2, 3, 'TEST_ACTION');");

    // Global tables
    $pdo->exec("INSERT INTO global_assets (id, isin, ticker, name) VALUES (1, 'SE0015811963', 'INVE-B', 'Investor B');");
    $pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price) VALUES (1, '2026-12-26', 310.50);");
    $pdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate) VALUES ('USD', 'SEK', '2026-12-26', 10.50);");
    $pdo->exec("INSERT INTO sectors (id, family_id, name) VALUES (1, NULL, 'Investmentbolag');");
    $pdo->exec("INSERT INTO kpi_definitions (id, family_id, sector_id, name) VALUES (1, NULL, 1, 'Substansrabatt');");
    $pdo->exec("INSERT INTO import_profiles (id, family_id, source_name, file_kind, target_domain, format_fingerprint, profile_json, is_verified) VALUES (1, NULL, 'Avanza Global', 'CSV', 'INVESTMENT_TRANSACTIONS', 'fp_global', '{}', 1);");
    $pdo->exec("INSERT INTO transaction_type_mappings (id, family_id, scope_key, institution, broker_type_raw, canonical_behavior_code) VALUES (1, NULL, 'global:AVANZA:kop', 'AVANZA', 'Köp', 'BUY');");
    $pdo->exec("INSERT INTO column_header_aliases (id, family_id, scope_key, source_profile, source_header, canonical_field) VALUES (1, NULL, 'global:AVANZA:datum', 'AVANZA', 'Datum', 'transaction_date');");

    // Categories, budget & rules (Family 1 — MUST BE KEPT)
    $pdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type) VALUES (1, 1, 'Boende', 'EXPENSE'), (2, 2, 'Boende', 'EXPENSE');");
    $pdo->exec("INSERT INTO categories (id, family_id, category_group_id, name) VALUES (1, 1, 1, 'El'), (2, 1, 1, 'Mat'), (3, 2, 2, 'El');");
    $pdo->exec("INSERT INTO budget_versions (id, family_id, budget_year, version_no) VALUES (1, 1, 2026, 1);");
    $pdo->exec("INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES (1, 1, 1, 1, 1500.00);");

    // Newsletter settings, macro sources & AI usage (Family 1 — MUST BE KEPT)
    $pdo->exec("INSERT INTO family_newsletter_settings (family_id, news_sweep_enabled, newsletter_enabled, ai_base_context) VALUES (1, 1, 1, 'Långsiktig sparhorisont.');");
    $pdo->exec("INSERT INTO ai_usage_logs (family_id, user_id, workflow_type, cost_usd, cost_sek) VALUES (1, 1, 'FINANCE_CHAT', 0.10, 1.05), (2, 3, 'FINANCE_CHAT', 0.20, 2.10);");

    // Accounts (Family 1 & 2)
    $pdo->exec("INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name) VALUES (1, 1, 'LIQUID_BANK', NULL, 'Skandiabanken', 'Allkonto'), (2, 1, 'PENSION', 1, 'Avanza', 'Min pension'), (3, 2, 'LIQUID_BANK', NULL, 'SEB', 'Familj 2 konto');");
    $pdo->exec("INSERT INTO account_access_grants (family_id, account_id, granted_to_user_id, granted_by_user_id) VALUES (1, 2, 2, 1);");
    $pdo->exec("INSERT INTO account_import_aliases (family_id, account_id, source_name, alias_bidx, alias_label_masked) VALUES (1, 1, 'SKANDIA', 'bidx1', '****-1');");
    $pdo->exec("INSERT INTO ignored_external_accounts (family_id, institution, account_number_bidx, label_masked) VALUES (1, 'SKANDIA', 'ign1', '****-9');");
    $pdo->exec("INSERT INTO reconciliation_checkpoints (family_id, account_id, checkpoint_date, expected_balance_sek, actual_balance_sek) VALUES (1, 1, '2026-12-01', 1000.00, 1000.00);");

    // Categorization rules (Family 1 — MUST BE KEPT, account_id becomes NULL)
    $pdo->exec("INSERT INTO categorization_rules (id, family_id, pattern, account_id, target_category_id) VALUES (1, 1, 'Ellevio', 1, 1), (2, 1, 'ICA', NULL, 2);");

    // Family-specific import profiles / mappings / aliases / batches / staging
    $pdo->exec("INSERT INTO import_profiles (id, family_id, source_name, file_kind, target_domain, format_fingerprint, profile_json, default_account_id) VALUES (2, 1, 'Egen CSV', 'CSV', 'BANK_TRANSACTIONS', 'fp_f1', '{}', 1), (3, 2, 'F2 CSV', 'CSV', 'BANK_TRANSACTIONS', 'fp_f2', '{}', 3);");
    $pdo->exec("INSERT INTO transaction_type_mappings (id, family_id, scope_key, institution, broker_type_raw, canonical_behavior_code) VALUES (2, 1, 'f1:AVANZA:special', 'AVANZA', 'Special', 'OTHER');");
    $pdo->exec("INSERT INTO column_header_aliases (id, family_id, scope_key, source_profile, source_header, canonical_field) VALUES (2, 1, 'f1:CUSTOM:text', 'CUSTOM', 'Text', 'description');");
    $pdo->exec("INSERT INTO import_batches (id, family_id, account_id, import_profile_id, source_type, original_filename, uploaded_by_user_id, status) VALUES (1, 1, 1, 2, 'GENERIC_CSV', 'f1.csv', 1, 'COMMITTED'), (2, 2, 3, 3, 'GENERIC_CSV', 'f2.csv', 3, 'COMMITTED');");
    $pdo->exec("INSERT INTO import_staging_sessions (token_hash, family_id, created_by_user_id, original_filename_clean, proposed_profile_json, payload_enc, gate_reasons_json, expires_at) VALUES ('st1', 1, 1, 'f1.csv', '{}', 'enc', '[]', '2027-01-01 00:00:00'), ('st2', 2, 3, 'f2.csv', '{}', 'enc', '[]', '2027-01-01 00:00:00');");
    $pdo->exec("INSERT INTO import_staging_rows (family_id, import_batch_id, row_index) VALUES (1, 1, 1), (2, 2, 1);");
    $pdo->exec("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, import_batch_id) VALUES (1, 1, '2026-12-01', 1000.00, 1), (2, 3, '2026-12-01', 2000.00, 2);");

    // Bank transactions, splits, transfers, AI suggestions
    $pdo->exec("INSERT INTO bank_transactions (id, family_id, account_id, import_batch_id, booking_date, description_clean, amount_sek, row_hash, category_id) VALUES (1, 1, 1, 1, '2026-12-10', 'ICA', -500.00, 'h1', 2), (2, 1, 1, 1, '2026-12-10', 'Överföring', 500.00, 'h2', NULL), (3, 2, 3, 2, '2026-12-10', 'F2 ICA', -100.00, 'h3', 3);");
    $pdo->exec("INSERT INTO transaction_splits (family_id, bank_transaction_id, category_id, amount_sek) VALUES (1, 1, 1, -200.00), (1, 1, 2, -300.00);");
    $pdo->exec("INSERT INTO transfer_links (family_id, from_transaction_id, to_transaction_id) VALUES (1, 1, 2);");
    $pdo->exec("INSERT INTO ai_categorization_suggestions (family_id, bank_transaction_id, suggested_category_id, confidence_pct) VALUES (1, 1, 2, 95);");

    // Investments (with self-referencing parent_asset_id & underlying_asset_id)
    $pdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, parent_asset_id, underlying_asset_id, isin, ticker, name, sector_id) VALUES (1, 1, 1, NULL, NULL, 'SE0015811963', 'INVE-B', 'Investor B', 1);");
    $pdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, parent_asset_id, underlying_asset_id, isin, ticker, name, asset_type) VALUES (2, 1, NULL, 1, 1, 'SE0099999999', 'INVE-BULL', 'Bull Investor', 'CERTIFICATE');");
    $pdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, isin, ticker, name) VALUES (3, 2, 1, 'SE0015811963', 'INVE-B', 'Investor B F2');");
    $pdo->exec("INSERT INTO investment_transactions (family_id, account_id, import_batch_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, amount_sek, row_hash) VALUES (1, 2, 1, 1, '2026-12-01', 'Köp', 'BUY', 10, -3000.00, 'ih1'), (2, 3, 2, 3, '2026-12-01', 'Köp', 'BUY', 5, -1500.00, 'ih2');");
    $pdo->exec("INSERT INTO position_snapshots (family_id, account_id, family_asset_id, snapshot_date, quantity, market_value_sek, import_batch_id) VALUES (1, 2, 1, '2026-12-26', 10, 3105.00, 1);");
    $pdo->exec("INSERT INTO investment_performance_snapshots (family_id, account_id, snapshot_date, total_market_value_sek) VALUES (1, 2, '2026-12-26', 3105.00);");

    // Reports
    $pdo->exec("INSERT INTO reports (id, family_id, family_asset_id, report_year, report_quarter) VALUES (1, 1, 1, 2026, 'Q3'), (2, 2, 3, 2026, 'Q3');");
    $pdo->exec("INSERT INTO report_files (family_id, report_id, original_file_name, stored_file_path, file_sha256) VALUES (1, 1, 'q3.pdf', 'reports/raw/1/1/q3.pdf', 'sha1'), (2, 2, 'q3_f2.pdf', 'reports/raw/2/3/q3.pdf', 'sha2');");

    // News, newsletters, analyses (both macro NULL and asset-linked NOT NULL)
    $pdo->exec("INSERT INTO news_search_sources (id, family_id, family_asset_id, source_type, label, value_url_or_topic) VALUES (1, 1, NULL, 'MACRO_TOPIC', 'Riksbanken', 'Riksbanken styrränta'), (2, 1, 1, 'MANDATORY_URL', 'Investor IR', 'https://www.investorab.com');");
    $pdo->exec("INSERT INTO asset_news (id, family_id, url_hash, source_url, headline, news_summary, published_at) VALUES (1, 1, 'uh1', 'https://example.com/1', 'Nyhet 1', 'Sammanfattning', '2026-12-20 10:00:00'), (2, 2, 'uh2', 'https://example.com/2', 'Nyhet F2', 'Sammanfattning F2', '2026-12-20 10:00:00');");
    $pdo->exec("INSERT INTO asset_news_links (family_id, news_id, family_asset_id) VALUES (1, 1, 1), (2, 2, 3);");
    $pdo->exec("INSERT INTO weekly_newsletters (family_id, year_week, newsletter_date) VALUES (1, '2026-W52', '2026-12-25'), (2, '2026-W52', '2026-12-25');");
    $pdo->exec("INSERT INTO asset_analyses (family_id, family_asset_id, analysis_date, card_json) VALUES (1, 1, '2026-12-25 10:00:00', '{}'), (2, 3, '2026-12-25 10:00:00', '{}');");

    // Chat
    $pdo->exec("INSERT INTO chat_sessions (id, family_id, user_id, context_family_asset_id, title) VALUES (1, 1, 1, 1, 'F1 chatt'), (2, 2, 3, 3, 'F2 chatt');");
    $pdo->exec("INSERT INTO chat_messages (family_id, chat_session_id, role, content) VALUES (1, 1, 'USER', 'Hej'), (2, 2, 'USER', 'Hej F2');");
}

// -----------------------------------------------------------------------------
// 3. Positivt FK-test (id = 1 och slug = 'solvhammar-i-karsta')
// -----------------------------------------------------------------------------
$sqliteDdl = convertMysqlSchemaToSqlite($schemaSql);
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec($sqliteDdl);
seedTestDatabase($pdo, 'solvhammar-i-karsta');

$result = runResetScriptOnSqlite($pdo, $resetSql);
$assert($result['target_family_id'] === 1, '@target_family_id sattes till 1 när id och slug matchade');
$assert(count($result['summary']) >= 40, 'Kontrollsummering returnerade ' . count($result['summary']) . ' rader');

$clearedQueries = [
    'accounts' => 'SELECT COUNT(*) FROM accounts WHERE family_id = 1',
    'account_access_grants' => 'SELECT COUNT(*) FROM account_access_grants WHERE family_id = 1',
    'account_balance_snapshots' => 'SELECT COUNT(*) FROM account_balance_snapshots WHERE family_id = 1',
    'reconciliation_checkpoints' => 'SELECT COUNT(*) FROM reconciliation_checkpoints WHERE family_id = 1',
    'account_import_aliases' => 'SELECT COUNT(*) FROM account_import_aliases WHERE family_id = 1',
    'ignored_external_accounts' => 'SELECT COUNT(*) FROM ignored_external_accounts WHERE family_id = 1',
    'bank_transactions' => 'SELECT COUNT(*) FROM bank_transactions WHERE family_id = 1',
    'transaction_splits' => 'SELECT COUNT(*) FROM transaction_splits WHERE family_id = 1',
    'transfer_links' => 'SELECT COUNT(*) FROM transfer_links WHERE family_id = 1',
    'ai_categorization_suggestions' => 'SELECT COUNT(*) FROM ai_categorization_suggestions WHERE family_id = 1',
    'import_batches' => 'SELECT COUNT(*) FROM import_batches WHERE family_id = 1',
    'import_staging_rows' => 'SELECT COUNT(*) FROM import_staging_rows WHERE family_id = 1',
    'import_staging_sessions' => 'SELECT COUNT(*) FROM import_staging_sessions WHERE family_id = 1',
    'import_profiles (familj 1)' => 'SELECT COUNT(*) FROM import_profiles WHERE family_id = 1',
    'transaction_type_mappings (familj 1)' => 'SELECT COUNT(*) FROM transaction_type_mappings WHERE family_id = 1',
    'column_header_aliases (familj 1)' => 'SELECT COUNT(*) FROM column_header_aliases WHERE family_id = 1',
    'family_assets' => 'SELECT COUNT(*) FROM family_assets WHERE family_id = 1',
    'investment_transactions' => 'SELECT COUNT(*) FROM investment_transactions WHERE family_id = 1',
    'position_snapshots' => 'SELECT COUNT(*) FROM position_snapshots WHERE family_id = 1',
    'investment_performance_snapshots' => 'SELECT COUNT(*) FROM investment_performance_snapshots WHERE family_id = 1',
    'reports' => 'SELECT COUNT(*) FROM reports WHERE family_id = 1',
    'report_files' => 'SELECT COUNT(*) FROM report_files WHERE family_id = 1',
    'asset_news' => 'SELECT COUNT(*) FROM asset_news WHERE family_id = 1',
    'asset_news_links' => 'SELECT COUNT(*) FROM asset_news_links WHERE family_id = 1',
    'weekly_newsletters' => 'SELECT COUNT(*) FROM weekly_newsletters WHERE family_id = 1',
    'asset_analyses' => 'SELECT COUNT(*) FROM asset_analyses WHERE family_id = 1',
    'news_search_sources (bolagskopplade)' => 'SELECT COUNT(*) FROM news_search_sources WHERE family_id = 1 AND family_asset_id IS NOT NULL',
    'chat_sessions' => 'SELECT COUNT(*) FROM chat_sessions WHERE family_id = 1',
    'chat_messages' => 'SELECT COUNT(*) FROM chat_messages WHERE family_id = 1',
];

$notZero = [];
foreach ($clearedQueries as $label => $sql) {
    $cnt = (int) $pdo->query($sql)->fetchColumn();
    if ($cnt !== 0) {
        $notZero[] = "{$label}={$cnt}";
    }
}
$assert($notZero === [], 'Samtliga 29 rensade datamängder för familj 1 har exakt 0 rader kvar' . ($notZero ? ' (' . implode(', ', $notZero) . ')' : ''));

$preservedExpected = [
    'families (id=1)' => ['SELECT COUNT(*) FROM families WHERE id = 1', 1],
    'users' => ['SELECT COUNT(*) FROM users', 3],
    'family_memberships (familj 1)' => ['SELECT COUNT(*) FROM family_memberships WHERE family_id = 1', 2],
    'login_tokens' => ['SELECT COUNT(*) FROM login_tokens', 1],
    'audit_logs (familj 1)' => ['SELECT COUNT(*) FROM audit_logs WHERE family_id = 1', 1],
    'category_groups (familj 1)' => ['SELECT COUNT(*) FROM category_groups WHERE family_id = 1', 1],
    'categories (familj 1)' => ['SELECT COUNT(*) FROM categories WHERE family_id = 1', 2],
    'budget_versions (familj 1)' => ['SELECT COUNT(*) FROM budget_versions WHERE family_id = 1', 1],
    'budget_lines (familj 1)' => ['SELECT COUNT(*) FROM budget_lines WHERE family_id = 1', 1],
    'categorization_rules (familj 1)' => ['SELECT COUNT(*) FROM categorization_rules WHERE family_id = 1', 2],
    'categorization_rules med account_id IS NULL' => ['SELECT COUNT(*) FROM categorization_rules WHERE family_id = 1 AND account_id IS NULL', 2],
    'family_newsletter_settings (familj 1)' => ['SELECT COUNT(*) FROM family_newsletter_settings WHERE family_id = 1', 1],
    'news_search_sources (makro)' => ['SELECT COUNT(*) FROM news_search_sources WHERE family_id = 1 AND family_asset_id IS NULL', 1],
    'ai_usage_logs (familj 1)' => ['SELECT COUNT(*) FROM ai_usage_logs WHERE family_id = 1', 1],
    'global import_profiles' => ['SELECT COUNT(*) FROM import_profiles WHERE family_id IS NULL', 1],
    'global transaction_type_mappings' => ['SELECT COUNT(*) FROM transaction_type_mappings WHERE family_id IS NULL', 1],
    'global column_header_aliases' => ['SELECT COUNT(*) FROM column_header_aliases WHERE family_id IS NULL', 1],
    'global_assets' => ['SELECT COUNT(*) FROM global_assets', 1],
    'daily_prices' => ['SELECT COUNT(*) FROM daily_prices', 1],
    'fx_rates' => ['SELECT COUNT(*) FROM fx_rates', 1],
    'global sectors' => ['SELECT COUNT(*) FROM sectors WHERE family_id IS NULL', 1],
    'global kpi_definitions' => ['SELECT COUNT(*) FROM kpi_definitions WHERE family_id IS NULL', 1],
    // Family 2 untouched
    'familj 2 accounts' => ['SELECT COUNT(*) FROM accounts WHERE family_id = 2', 1],
    'familj 2 bank_transactions' => ['SELECT COUNT(*) FROM bank_transactions WHERE family_id = 2', 1],
    'familj 2 import_batches' => ['SELECT COUNT(*) FROM import_batches WHERE family_id = 2', 1],
    'familj 2 import_profiles' => ['SELECT COUNT(*) FROM import_profiles WHERE family_id = 2', 1],
    'familj 2 family_assets' => ['SELECT COUNT(*) FROM family_assets WHERE family_id = 2', 1],
    'familj 2 reports' => ['SELECT COUNT(*) FROM reports WHERE family_id = 2', 1],
    'familj 2 asset_news' => ['SELECT COUNT(*) FROM asset_news WHERE family_id = 2', 1],
    'familj 2 weekly_newsletters' => ['SELECT COUNT(*) FROM weekly_newsletters WHERE family_id = 2', 1],
    'familj 2 chat_messages' => ['SELECT COUNT(*) FROM chat_messages WHERE family_id = 2', 1],
    'familj 2 ai_usage_logs' => ['SELECT COUNT(*) FROM ai_usage_logs WHERE family_id = 2', 1],
];

$badPreserved = [];
foreach ($preservedExpected as $label => [$sql, $expected]) {
    $actual = (int) $pdo->query($sql)->fetchColumn();
    if ($actual !== $expected) {
        $badPreserved[] = "{$label}={$actual} (förväntat {$expected})";
    }
}
$assert($badPreserved === [], 'Samtliga behållna tabeller, globala rader och familj 2 är 100 % intakta' . ($badPreserved ? ' (' . implode(', ', $badPreserved) . ')' : ''));

// Verify summary rows match expected zero counts
$summaryBad = [];
foreach ($result['summary'] as $row) {
    if ($row['grupp'] === 'RENSAD' && (int) $row['antal_rader'] !== 0) {
        $summaryBad[] = $row['tabell_eller_kontroll'] . '=' . $row['antal_rader'];
    }
}
$assert($summaryBad === [], 'Kontrollsummeringens RENSAD-rader visar 0 överallt');

// -----------------------------------------------------------------------------
// 4. Negativt säkerhetstest (fel slug => 0 rader raderas)
// -----------------------------------------------------------------------------
$pdoBad = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdoBad->exec($sqliteDdl);
seedTestDatabase($pdoBad, 'fel-familj');

$badRes = runResetScriptOnSqlite($pdoBad, $resetSql);
$assert($badRes['target_family_id'] === null, 'Skyddsspärr: @target_family_id förblir NULL när slug inte matchar');
$assert((int) $pdoBad->query('SELECT COUNT(*) FROM accounts WHERE family_id = 1')->fetchColumn() === 2, 'Skyddsspärr: 0 konton raderades');
$assert((int) $pdoBad->query('SELECT COUNT(*) FROM bank_transactions WHERE family_id = 1')->fetchColumn() === 2, 'Skyddsspärr: 0 banktransaktioner raderades');
$assert((int) $pdoBad->query('SELECT COUNT(*) FROM family_assets WHERE family_id = 1')->fetchColumn() === 2, 'Skyddsspärr: 0 family_assets raderades');
$assert((int) $pdoBad->query('SELECT COUNT(*) FROM chat_messages WHERE family_id = 1')->fetchColumn() === 1, 'Skyddsspärr: 0 chat_messages raderades');

echo "\nTotalt: {$passed} PASS, {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
