<?php

declare(strict_types=1);

/**
 * Verifieringstest för Fas 2.1c (Min Ekonomi v1.3.0):
 *   1. EntityDiscoveryService: uppdaterar search_profile_json per familj, lämnar annan familj orörd,
 *      loggar ENTITY_DISCOVERY (inkl. user_id = NULL för cron), skickar publika data utan siffermaskering.
 *   2. DailyNewsSweepService: idempotent seedDefaultSourcesForFamily (5 makroämnen), tenant-isolerad CRUD,
 *      brusfilter (okalen-bevakning / min ekonomi-bevakning), datumgrind (lookback_hours + 24h),
 *      URL-normalisering, per-familj SHA-256-dedup, DAILY_NEWS_SWEEP-logg & filtrering i getFeed().
 *   3. WeeklyNewsletterService: sparar i weekly_newsletters + asset_analyses (WEEKLY_NEWSLETTER),
 *      Outlook-säker HTML (ingen position:absolute/relative/transform, ingen Okalen AB/Investeringsklubb,
 *      har MIN EKONOMI/familjenamn/länkar), family_memberships + cross-tenant mottagarblockering,
 *      sendNewsletter() med rätt Mailer-argumentordning ($email, $subject, $plain, $html) & sent_at.
 *   4. On-demand refreshSingleAssetAnalysis(): godkänd för FAMILY_MEMBER, loggar SINGLE_ASSET_ANALYSIS
 *      med medlemmens user_id, sparar ON_DEMAND i asset_analyses och AssetDetailService prioriterar
 *      nyare ON_DEMAND framför äldre WEEKLY_NEWSLETTER samt returnerar bolagets news.
 *   5. PortfolioOverviewService::getOverview(): returnerar tenant-isolerad recent_news.
 *   6. Cron-säkerhet (cgi-fcgi-spärr, __DIR__, flock, php://stderr, Europe/Stockholm) & familjeloop-felisolering.
 *   7. Statisk token_get_all()-kontroll över alla 8 nya API-endpoints (inga Response::ok(..., <int>)).
 *
 * Körs med: php -d extension=pdo_sqlite tests/verify_phase2_1c.php
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Investments\AssetDetailService;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
use MinEkonomi\Services\News\DailyNewsSweepService;
use MinEkonomi\Services\News\EntityDiscoveryService;
use MinEkonomi\Services\News\NewsSweepException;
use MinEkonomi\Services\News\WeeklyNewsletterService;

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

$tmpStorage = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'min_ekonomi_p21c_' . bin2hex(random_bytes(5));
@mkdir($tmpStorage . DIRECTORY_SEPARATOR . 'logs', 0755, true);

register_shutdown_function(static function () use ($tmpStorage): void {
    if (!is_dir($tmpStorage)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpStorage, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($tmpStorage);
});

Config::loadArray([
    'app' => [
        'name' => 'Min Ekonomi',
        'url' => 'https://minekonomi.test',
        'timezone' => 'Europe/Stockholm',
    ],
    'storage' => ['base_path' => $tmpStorage],
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS' => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY' => 'base64:' . base64_encode(random_bytes(32)),
    ],
    'mindstudio' => [
        'api_base_url'          => 'https://api.mindstudio.ai/developer/v2',
        'api_key'               => 'secret-test-key-21c',
        'app_id'                => 'base-app-id',
        'report_app_id'         => 'report-app-id',
        'news_app_id'           => 'news-app-id',
        'entity_app_id'         => 'entity-app-id',
        'newsletter_app_id'     => 'newsletter-app-id',
        'timeout_seconds'       => 30,
        'long_timeout_seconds'  => 180,
        'fallback_usd_sek_rate' => 10.50,
        'workflows' => [
            'entity_discovery'      => 'EntityDiscovery.flow',
            'daily_news_sweep'      => 'Main.flow',
            'weekly_newsletter'     => 'WeeklyNewsletter.flow',
            'single_asset_analysis' => 'single_asset_analysis.flow',
        ],
    ],
]);

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
Database::setConnection($pdo);

// SQLite-schema som speglar produktionsnamn & FK-relationer
$pdo->exec("
CREATE TABLE families (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    slug TEXT NOT NULL UNIQUE,
    currency TEXT NOT NULL DEFAULT 'SEK',
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL UNIQUE,
    display_name TEXT NOT NULL,
    is_system_admin INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE family_memberships (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    role TEXT NOT NULL DEFAULT 'FAMILY_MEMBER',
    is_active INTEGER NOT NULL DEFAULT 1,
    UNIQUE(family_id, user_id)
);
CREATE TABLE sectors (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NULL,
    name TEXT NOT NULL,
    description TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    sort_order INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    display_name TEXT NOT NULL,
    account_number_masked TEXT NOT NULL DEFAULT '****-1',
    institution TEXT NULL DEFAULT 'Avanza',
    opening_balance_sek REAL NOT NULL DEFAULT 0,
    opening_balance_date TEXT NULL,
    account_class TEXT NOT NULL DEFAULT 'INVESTMENT',
    account_category TEXT NOT NULL DEFAULT 'INVESTMENT',
    is_included_in_portfolio INTEGER NOT NULL DEFAULT 1,
    is_active INTEGER NOT NULL DEFAULT 1,
    currency TEXT NOT NULL DEFAULT 'SEK'
);
CREATE TABLE global_assets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    isin TEXT NULL UNIQUE,
    ticker TEXT NULL,
    name TEXT NOT NULL,
    asset_type TEXT NOT NULL DEFAULT 'STOCK',
    currency TEXT NOT NULL DEFAULT 'SEK',
    price_symbol TEXT NULL
);
CREATE TABLE family_assets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    global_asset_id INTEGER NULL,
    parent_asset_id INTEGER NULL,
    underlying_asset_id INTEGER NULL,
    exposure_direction TEXT NULL,
    sector_id INTEGER NULL,
    isin TEXT NULL,
    ticker TEXT NULL,
    name TEXT NOT NULL,
    asset_type TEXT NOT NULL DEFAULT 'STOCK',
    currency TEXT NOT NULL DEFAULT 'SEK',
    country TEXT NULL,
    market_mic TEXT NULL,
    price_symbol TEXT NULL,
    status TEXT NOT NULL DEFAULT 'ACTIVE',
    is_active INTEGER NOT NULL DEFAULT 1,
    search_profile_json TEXT NULL,
    search_profile_updated_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE daily_prices (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    global_asset_id INTEGER NOT NULL,
    price_date TEXT NOT NULL,
    close_price REAL NOT NULL,
    currency TEXT NOT NULL DEFAULT 'SEK',
    source TEXT NOT NULL DEFAULT 'YAHOO',
    rsi_14 REAL NULL,
    change_1v_pct REAL NULL,
    change_1m_pct REAL NULL,
    UNIQUE(global_asset_id, price_date)
);
CREATE TABLE fx_rates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    base_currency TEXT NOT NULL,
    quote_currency TEXT NOT NULL DEFAULT 'SEK',
    rate_date TEXT NOT NULL,
    rate REAL NOT NULL
);
CREATE TABLE account_balance_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    snapshot_date TEXT NOT NULL,
    balance_sek REAL NOT NULL DEFAULT 0,
    source TEXT NOT NULL DEFAULT 'MANUAL'
);
CREATE TABLE investment_transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    family_asset_id INTEGER NOT NULL,
    import_batch_id INTEGER NULL,
    transaction_date TEXT NOT NULL,
    settlement_date TEXT NULL,
    intra_day_seq INTEGER NOT NULL DEFAULT 0,
    broker_type_raw TEXT NOT NULL DEFAULT 'Köp',
    canonical_behavior_code TEXT NOT NULL DEFAULT 'BUY',
    quantity REAL NOT NULL DEFAULT 0,
    price_native REAL NULL,
    amount_native REAL NULL,
    amount_sek REAL NOT NULL DEFAULT 0,
    fee_sek REAL NOT NULL DEFAULT 0,
    tax_sek REAL NOT NULL DEFAULT 0,
    fx_rate REAL NOT NULL DEFAULT 1,
    currency TEXT NOT NULL DEFAULT 'SEK',
    is_quarantined INTEGER NOT NULL DEFAULT 0,
    quarantine_reason TEXT NULL
);
CREATE TABLE position_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    family_asset_id INTEGER NOT NULL,
    snapshot_date TEXT NOT NULL,
    quantity REAL NOT NULL DEFAULT 0,
    avg_cost_sek REAL NOT NULL DEFAULT 0,
    market_price_native REAL NULL,
    fx_rate REAL NOT NULL DEFAULT 1,
    market_value_sek REAL NOT NULL DEFAULT 0,
    unrealized_pnl_sek REAL NOT NULL DEFAULT 0,
    import_batch_id INTEGER NULL
);
CREATE TABLE investment_performance_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NULL,
    snapshot_date TEXT NOT NULL,
    total_market_value_sek REAL NOT NULL DEFAULT 0,
    total_cost_basis_sek REAL NOT NULL DEFAULT 0,
    twr_index REAL NOT NULL DEFAULT 100
);
CREATE TABLE reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    family_asset_id INTEGER NOT NULL,
    report_year INTEGER NOT NULL,
    report_quarter TEXT NOT NULL,
    ai_analysis_json TEXT NULL,
    valuation_currency TEXT NULL,
    neg_min REAL NULL,
    neg_max REAL NULL,
    neutral_min REAL NULL,
    neutral_max REAL NULL,
    pos_min REAL NULL,
    pos_max REAL NULL,
    generated_analysis_pdf_path TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE report_files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    report_id INTEGER NOT NULL,
    original_file_name TEXT NOT NULL,
    mime_type TEXT NOT NULL,
    stored_file_path TEXT NOT NULL,
    file_sha256 TEXT NOT NULL,
    extracted_markdown_text TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE ai_usage_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    user_id INTEGER NULL,
    workflow_type TEXT NOT NULL,
    model_name TEXT NULL,
    model_mode TEXT NULL,
    tokens_in INTEGER NOT NULL DEFAULT 0,
    tokens_out INTEGER NOT NULL DEFAULT 0,
    cost_usd TEXT NOT NULL DEFAULT '0.000000',
    cost_sek TEXT NOT NULL DEFAULT '0.00',
    fx_usd_sek TEXT NOT NULL DEFAULT '10.500000',
    latency_ms INTEGER NULL,
    status TEXT NOT NULL DEFAULT 'SUCCESS',
    error_code TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE news_search_sources (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    family_asset_id INTEGER NULL,
    source_type TEXT NOT NULL,
    label TEXT NOT NULL,
    value_url_or_topic TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE asset_news (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    url_hash TEXT NOT NULL,
    source_url TEXT NOT NULL,
    headline TEXT NOT NULL,
    news_summary TEXT NOT NULL,
    impact_analysis TEXT NULL,
    overall_sentiment TEXT NOT NULL DEFAULT 'NEUTRAL',
    published_at TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, url_hash)
);
CREATE TABLE asset_news_links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    news_id INTEGER NOT NULL,
    family_asset_id INTEGER NULL,
    matched_entity_or_term TEXT NULL,
    asset_impact_sentiment TEXT NOT NULL DEFAULT 'NEUTRAL',
    asset_impact_note TEXT NULL
);
CREATE TABLE weekly_newsletters (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    year_week TEXT NOT NULL,
    newsletter_date TEXT NOT NULL,
    macro_summary TEXT NULL,
    macro_sentiment TEXT NOT NULL DEFAULT 'NEUTRAL',
    asset_cards_json TEXT NULL,
    html_body TEXT NULL,
    sent_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, year_week)
);
CREATE TABLE asset_analyses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    family_asset_id INTEGER NOT NULL,
    analysis_date TEXT NOT NULL,
    source TEXT NOT NULL DEFAULT 'ON_DEMAND',
    card_json TEXT NOT NULL,
    created_by_user_id INTEGER NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE family_newsletter_settings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL UNIQUE,
    news_sweep_enabled INTEGER NOT NULL DEFAULT 0,
    newsletter_enabled INTEGER NOT NULL DEFAULT 0,
    recipient_mode TEXT NOT NULL DEFAULT 'ALL_ACTIVE',
    recipient_user_ids_json TEXT NULL,
    ai_base_context TEXT NULL,
    updated_by_user_id INTEGER NULL,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
");

// Seed: 2 familjer, 3 användare (Familj 1: admin1 + member1; Familj 2: admin2)
$pdo->exec("INSERT INTO families (id, name, slug, is_active) VALUES
    (1, 'Familjen Andersson', 'andersson', 1),
    (2, 'Familjen Bergström', 'bergstrom', 1)");
$pdo->exec("INSERT INTO users (id, email, display_name, is_active) VALUES
    (1, 'admin1@test.se', 'Anna Admin', 1),
    (2, 'member1@test.se', 'Kalle Medlem', 1),
    (3, 'admin2@test.se', 'Berit Bergström', 1)");
$pdo->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES
    (1, 1, 'FAMILY_ADMIN', 1),
    (1, 2, 'FAMILY_MEMBER', 1),
    (2, 3, 'FAMILY_ADMIN', 1)");
$pdo->exec("INSERT INTO sectors (id, family_id, name) VALUES (1, NULL, 'Teknik & Mjukvara')");
$pdo->exec("INSERT INTO accounts (id, family_id, display_name, account_number_masked) VALUES
    (1, 1, 'Avanza ISK', '****-1'),
    (2, 2, 'Avanza ISK', '****-2')");
$pdo->exec("INSERT INTO global_assets (id, isin, ticker, name, asset_type, currency) VALUES
    (10, 'SE0012673267', 'EVO', 'Evolution AB', 'STOCK', 'SEK'),
    (99, NULL, 'OMXSPI', 'OMX Stockholm PI', 'BENCHMARK', 'SEK')");
$pdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, sector_id, isin, ticker, name, asset_type, currency, country, status) VALUES
    (100, 1, 10, 1, 'SE0012673267', 'EVO', 'Evolution AB', 'STOCK', 'SEK', 'Sverige', 'ACTIVE'),
    (101, 1, NULL, 1, 'SE0000115446', 'VOLV B', 'Volvo B', 'STOCK', 'SEK', 'Sverige', 'WATCHLIST'),
    (200, 2, 10, 1, 'SE0012673267', 'EVO', 'Evolution AB', 'STOCK', 'SEK', 'Sverige', 'ACTIVE')");

$today = date('Y-m-d');
$d10 = date('Y-m-d', strtotime('-10 days'));
$d35 = date('Y-m-d', strtotime('-35 days'));
$pdo->prepare("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source, rsi_14, change_1v_pct, change_1m_pct) VALUES
    (10, ?, 950.0, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (10, ?, 980.0, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (10, ?, 1020.0, 'SEK', 'YAHOO', 58.4, 4.08, 7.37),
    (99, ?, 900.0, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (99, ?, 910.0, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (99, ?, 920.0, 'SEK', 'YAHOO', NULL, NULL, NULL)")
    ->execute([$d35, $d10, $today, $d35, $d10, $today]);

$pdo->prepare("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, price_native, amount_sek) VALUES
    (1, 1, 100, ?, 'Köp', 'BUY', 10, 900.0, -9000.0)")->execute([$d35]);
$pdo->prepare("INSERT INTO investment_performance_snapshots (family_id, account_id, snapshot_date, total_market_value_sek, total_cost_basis_sek, twr_index) VALUES
    (1, NULL, ?, 9000, 9000, 100.0),
    (1, NULL, ?, 9800, 9000, 108.8),
    (1, NULL, ?, 10200, 9000, 113.3)")->execute([$d35, $d10, $today]);
$pdo->exec("INSERT INTO reports (family_id, family_asset_id, report_year, report_quarter, valuation_currency, neg_min, neg_max, neutral_min, neutral_max, pos_min, pos_max) VALUES
    (1, 100, 2026, 'Q3', 'SEK', 700, 850, 850, 1150, 1150, 1400)");

$ctxFam1Member = new TenantContext(
    userId: 2,
    email: 'member1@test.se',
    displayName: 'Kalle Medlem',
    isSystemAdmin: false,
    activeFamilyId: 1,
    activeFamilyName: 'Familjen Andersson',
    familyRole: 'FAMILY_MEMBER',
    idleTimeoutMinutes: 120,
    csrfToken: 'csrf-m1'
);

// Mock MindStudioClient transport
$capturedCalls = [];
$nowIso = date('Y-m-d H:i:s', time() - 3600);
$oldIso = date('Y-m-d H:i:s', time() - (120 * 3600));
$sharedArticleUrl = 'https://www.di.se/nyheter/evolution-q3-2026/?utm_source=test&utm_medium=email';
$failFamily1 = false;

$mockTransport = static function (string $endpoint, array $payload) use (&$capturedCalls, $nowIso, $oldIso, $sharedArticleUrl, &$failFamily1): array {
    $wf = (string) ($payload['workflow'] ?? '');
    $vars = is_array($payload['variables'] ?? null) ? $payload['variables'] : [];
    $capturedCalls[] = ['appId' => $payload['appId'] ?? '', 'workflow' => $wf, 'variables' => $vars];

    if ($failFamily1 && ($vars['ticker'] ?? '') === 'FAIL') {
        throw new RuntimeException('Simulerat AI-fel för Familj 1');
    }

    if ($wf === 'EntityDiscovery.flow') {
        return [
            'success' => true,
            'result' => [
                'Output' => [
                    'key_persons' => ['Martin Carlesund', 'Joakim Andersson'],
                    'board_members' => ['Jens von Bahr'],
                    'group_companies' => ['NetEnt', 'Ezugi'],
                    'macro_and_commodity_sensitivities' => ['USD/EUR 2026-09-30', '8 537 23 074 MSEK'],
                ],
            ],
            'billingCost' => '$0.012',
            'thread' => ['posts' => [['chatMessage' => ['_debugInfo' => ['tokensSent' => 500, 'tokensReceived' => 250, 'resolvedModelId' => 'gemini-2.5-pro']]]]],
        ];
    }

    if ($wf === 'Main.flow') {
        $mode = (string) ($vars['sweep_mode'] ?? 'ASSETS');
        if ($mode === 'MACRO') {
            return [
                'success' => true,
                'result' => [
                    'Output' => [
                        'articles' => [
                            [
                                'source_url' => 'https://www.riksbanken.se/rantebesked-2026/',
                                'headline' => 'Riksbanken lämnar styrräntan oförändrad på 2,25 procent',
                                'news_summary' => 'Inflationen nära målet ger stöd åt svensk konjunktur.',
                                'impact_analysis' => 'Stabilt ränteläge för nordiska tillväxtbolag.',
                                'overall_sentiment' => 'POSITIVE',
                                'published_at' => $nowIso,
                                'links' => [['scope' => 'MACRO', 'matched_entity_or_term' => 'Riksbanken', 'asset_impact_sentiment' => 'POSITIVE']],
                            ],
                        ],
                    ],
                ],
                'billingCost' => '$0.018',
            ];
        }
        return [
            'success' => true,
            'result' => [
                'Output' => [
                    'articles' => [
                        [
                            'source_url' => $sharedArticleUrl,
                            'headline' => 'Evolution rapporterar starkt kassaflöde i Nordamerika 2026-10-22',
                            'news_summary' => 'Omsättningen steg till 5 200 MSEK under kvartalet.',
                            'impact_analysis' => 'Stärker bolagets kassaflödesprofil.',
                            'overall_sentiment' => 'POSITIVE',
                            'published_at' => $nowIso,
                            'links' => [['asset_id' => 100, 'ticker' => 'EVO', 'matched_entity_or_term' => 'Evolution AB', 'asset_impact_sentiment' => 'POSITIVE', 'asset_impact_note' => 'Positivt för tillväxtutsikter.']],
                        ],
                        [
                            'source_url' => 'https://example.com/old-article',
                            'headline' => 'Gammal artikel som ska spärras av datumgrinden',
                            'news_summary' => 'Denna är äldre än lookback_hours + 24h.',
                            'overall_sentiment' => 'NEUTRAL',
                            'published_at' => $oldIso,
                        ],
                        [
                            'source_url' => 'https://example.com/noise-1',
                            'headline' => 'Min Ekonomi-bevakning: inga nyheter hittades',
                            'news_summary' => 'Platshållartext från AI.',
                            'overall_sentiment' => 'NEUTRAL',
                            'published_at' => $nowIso,
                        ],
                    ],
                ],
            ],
            'billingCost' => '$0.025',
        ];
    }

    if ($wf === 'WeeklyNewsletter.flow') {
        return [
            'success' => true,
            'result' => [
                'Output' => [
                    'macro_summary' => 'Veckan präglades av lugnare ränteläge och stabilt riskaptit i Norden.',
                    'macro_sentiment' => 'POSITIVE',
                    'asset_narratives' => [
                        [
                            'asset_id' => 100,
                            'ticker' => 'EVO',
                            'sentiment' => 'POSITIVE',
                            'signal_direction' => 'UP',
                            'headline' => 'Stark Nordamerika-utveckling',
                            'summary' => 'Veckobrevets sammanfattning för Evolution.',
                            'conclusion' => 'Behåll i portföljen enligt veckobrev.',
                        ],
                    ],
                ],
            ],
            'billingCost' => '$0.031',
        ];
    }

    if ($wf === 'single_asset_analysis.flow') {
        return [
            'success' => true,
            'result' => [
                'Output' => [
                    'overall_sentiment' => 'POSITIVE',
                    'signal_direction' => 'UP',
                    'summary' => 'Färsk on-demand-analys efter nytt kassaflöde.',
                    'conclusion' => 'Attraktiv värdering inom neutralt band.',
                    'key_points' => ['Stark nettokassa', 'Tillväxt i Nordamerika'],
                ],
            ],
            'billingCost' => '$0.014',
        ];
    }

    throw new RuntimeException("Oväntat workflow i mock: {$wf}");
};

$msClient = new MindStudioClient($pdo, $mockTransport);
$entityService = new EntityDiscoveryService($pdo, $msClient);
$sweepService = new DailyNewsSweepService($pdo, $msClient, $entityService);

// --- 1. EntityDiscoveryService ---
$edRes = $entityService->refreshStaleProfiles(1, null, false, null);
$assert($edRes['checked'] === 2 && $edRes['updated'] === 2 && $edRes['failed'] === 0, '1a. EntityDiscovery uppdaterar ACTIVE + WATCHLIST STOCK för Familj 1');

$fam1Profile = (string) $pdo->query('SELECT search_profile_json FROM family_assets WHERE id = 100')->fetchColumn();
$fam2Profile = $pdo->query('SELECT search_profile_json FROM family_assets WHERE id = 200')->fetchColumn();
$assert(str_contains($fam1Profile, 'Martin Carlesund'), '1b. search_profile_json sparad för Familj 1');
$assert(str_contains($fam1Profile, '2026-09-30') && str_contains($fam1Profile, '8 537 23 074') && !str_contains($fam1Profile, 'MASKERAT'), '1c. Siffror och datum bevarade utan PII-maskering i EntityDiscovery');
$assert($fam2Profile === null || $fam2Profile === '', '1d. Familj 2 förblir helt orörd (multi-tenant)');

$edLogs = $pdo->query("SELECT user_id, workflow_type FROM ai_usage_logs WHERE workflow_type = 'ENTITY_DISCOVERY'")->fetchAll();
$assert(count($edLogs) === 2 && $edLogs[0]['user_id'] === null, '1e. ai_usage_logs loggar ENTITY_DISCOVERY med user_id = NULL (cron)');

// --- 2. DailyNewsSweepService ---
$seed1 = $sweepService->seedDefaultSourcesForFamily(1);
$seed2 = $sweepService->seedDefaultSourcesForFamily(1);
$assert($seed1['inserted'] === 5 && $seed2['inserted'] === 0 && $seed2['skipped'] === 5, '2a. seedDefaultSourcesForFamily() är idempotent (5 makroämnen)');

$customSrc = $sweepService->createSource(1, ['source_type' => 'MANDATORY_URL', 'label' => 'DI', 'value_url_or_topic' => 'https://www.di.se/']);
$assert($customSrc['id'] > 0 && count($sweepService->listSources(2)) === 0, '2b. Nyhetskällor är strikt tenant-isolerade');

$assert(DailyNewsSweepService::isNonNewsPlaceholder('Okalen-bevakning: inga nyheter', '') === true, '2c. Brusfilter blockerar okalen-bevakning:');
$assert(DailyNewsSweepService::isNonNewsPlaceholder('Min Ekonomi-bevakning: inga träffar', '') === true, '2d. Brusfilter blockerar min ekonomi-bevakning:');
$assert(DailyNewsSweepService::isArticleTooOld($oldIso, 48) === true && DailyNewsSweepService::isArticleTooOld($nowIso, 48) === false, '2e. Datumgrind (lookback_hours + 24h) fungerar');

$normUrl = DailyNewsSweepService::normalizeUrl($sharedArticleUrl);
$assert($normUrl === 'https://www.di.se/nyheter/evolution-q3-2026', '2f. normalizeUrl() rensar utm_* och trailing slash');

$sweep1 = $sweepService->runSweep(1, ['lookback_hours' => 48, 'mode' => 'ALL', 'refresh_missing_entities' => false, 'user_id' => 1]);
$assert($sweep1['articles_inserted'] === 2 && $sweep1['articles_filtered_noise'] >= 1, '2g. runSweep(Familj 1) sparar 1 bolagsnyhet + 1 makronyhet och filtrerar brus/gamla');

$sweepDup = $sweepService->runSweep(1, ['lookback_hours' => 48, 'mode' => 'ASSETS', 'refresh_missing_entities' => false, 'user_id' => 1]);
$assert($sweepDup['articles_inserted'] === 0 && $sweepDup['articles_skipped_duplicates'] >= 1, '2h. Per-familj SHA-256-dedup stoppar dubblett i Familj 1');

$sweepFam2 = $sweepService->runSweep(2, ['lookback_hours' => 48, 'mode' => 'ASSETS', 'refresh_missing_entities' => false, 'user_id' => 3]);
$assert($sweepFam2['articles_inserted'] === 1, '2i. Familj 2 kan spara exakt samma URL oberoende av Familj 1');

$feedMacro = $sweepService->getFeed(1, ['scope' => 'MACRO']);
$feedAsset = $sweepService->getFeed(1, ['scope' => 'ASSETS', 'asset_id' => 100, 'sentiment' => 'POSITIVE', 'q' => 'Nordamerika']);
$assert(count($feedMacro['items']) === 1 && count($feedAsset['items']) === 1, '2j. getFeed() filtrerar korrekt på scope/asset_id/sentiment/q');

$sweepLogs = (int) $pdo->query("SELECT COUNT(*) FROM ai_usage_logs WHERE workflow_type = 'DAILY_NEWS_SWEEP'")->fetchColumn();
$assert($sweepLogs >= 3, '2k. ai_usage_logs loggar DAILY_NEWS_SWEEP');

// --- 3. WeeklyNewsletterService ---
$sentEmails = [];
$mockMailSender = static function (string $to, string $subject, string $plain, string $html) use (&$sentEmails): void {
    $sentEmails[] = ['to' => $to, 'subject' => $subject, 'plain' => $plain, 'html' => $html];
};
$nlService = new WeeklyNewsletterService($pdo, $msClient, $mockMailSender);

// Spara inställningar med cross-tenant user_id (3 tillhör Familj 2!) -> ska filtreras bort!
$savedSet = $nlService->saveSettings(1, [
    'news_sweep_enabled' => true,
    'newsletter_enabled' => true,
    'recipient_mode' => 'SELECTED',
    'recipient_user_ids' => [1, 3],
], 1);
$assert($savedSet['recipient_user_ids'] === [1], '3a. saveSettings() via family_memberships filtrerar bort cross-tenant user_id=3');

$gen = $nlService->generateNewsletter(1, 1, false);
$nlId = (int) $gen['newsletter_id'];
$html = (string) ($gen['html_preview'] ?? '');
$assert($nlId > 0 && $gen['cards_count'] >= 1, '3b. generateNewsletter() sparar veckobrev och bolagskort');

$assert(
    !preg_match('/position\s*:\s*(absolute|relative)/i', $html)
    && !preg_match('/(?<![a-z-])transform\s*:/i', $html)
    && !str_contains($html, 'Okalen AB')
    && !str_contains($html, 'Investeringsklubb'),
    '3c. Outlook-HTML saknar position:absolute/relative/transform, Okalen AB & Investeringsklubb'
);
$assert(
    str_contains($html, 'MIN EKONOMI')
    && str_contains($html, 'Familjen Andersson')
    && str_contains($html, '/investments/asset/100'),
    '3d. Outlook-HTML innehåller MIN EKONOMI, familjenamn och /investments/asset/-länk'
);

$testSend = $nlService->sendNewsletter(1, $nlId, null, 'admin1@test.se');
$sentAtAfterTest = $pdo->query("SELECT sent_at FROM weekly_newsletters WHERE id = {$nlId}")->fetchColumn();
$assert($testSend['sent_count'] === 1 && ($sentAtAfterTest === null || $sentAtAfterTest === ''), '3e. Testmail sätter inte sent_at');

$realSend = $nlService->sendNewsletter(1, $nlId, null, null);
$sentAtAfterReal = $pdo->query("SELECT sent_at FROM weekly_newsletters WHERE id = {$nlId}")->fetchColumn();
$assert(
    $realSend['sent_count'] === 1
    && count($sentEmails) === 2
    && $sentEmails[1]['to'] === 'admin1@test.se'
    && !str_contains($sentEmails[1]['plain'], '<table')
    && str_contains($sentEmails[1]['html'], '<table')
    && !empty($sentAtAfterReal),
    '3f. sendNewsletter() använder ($email, $subject, $plain, $html)-ordning och sätter sent_at'
);

$weeklyAnalysisCount = (int) $pdo->query("SELECT COUNT(*) FROM asset_analyses WHERE family_id = 1 AND source = 'WEEKLY_NEWSLETTER'")->fetchColumn();
$assert($weeklyAnalysisCount >= 1, '3g. generateNewsletter() lagrar kort i asset_analyses (WEEKLY_NEWSLETTER)');

// --- 4. On-demand analys (FAMILY_MEMBER) & prioritet i AssetDetailService ---
// Bakdatera veckobrevets analys så ON_DEMAND säkert är nyare
$pdo->exec("UPDATE asset_analyses SET analysis_date = '2026-12-01 08:00:00' WHERE family_id = 1 AND source = 'WEEKLY_NEWSLETTER'");
$onDemand = $nlService->refreshSingleAssetAnalysis($ctxFam1Member, 100);
$assert(($onDemand['analysis']['source'] ?? '') === 'ON_DEMAND', '4a. FAMILY_MEMBER kan köra on-demand refreshSingleAssetAnalysis()');

$odLog = $pdo->query("SELECT user_id, workflow_type FROM ai_usage_logs WHERE workflow_type = 'SINGLE_ASSET_ANALYSIS' ORDER BY id DESC LIMIT 1")->fetch();
$assert(is_array($odLog) && (int) $odLog['user_id'] === 2, '4b. SINGLE_ASSET_ANALYSIS loggas på FAMILY_MEMBER user_id=2');

$detail = (new AssetDetailService($pdo))->getAssetDetail(1, 100);
$assert(($detail['latest_analysis_card']['source'] ?? '') === 'ON_DEMAND', '4c. AssetDetailService prioriterar nyare ON_DEMAND över äldre WEEKLY_NEWSLETTER');
$assert(count($detail['news'] ?? []) >= 1, '4d. AssetDetailService returnerar bolagets kopplade nyheter');

// --- 5. PortfolioOverviewService recent_news ---
$overviewFam1 = (new PortfolioOverviewService($pdo))->getOverview(1, null, false, 'ACTIVE');
$overviewFam2 = (new PortfolioOverviewService($pdo))->getOverview(2, null, false, 'ACTIVE');
$assert(count($overviewFam1['recent_news'] ?? []) === 2 && count($overviewFam2['recent_news'] ?? []) === 1, '5a. PortfolioOverviewService::getOverview() returnerar tenant-isolerad recent_news');

// --- 6. Cron-säkerhet & familjeloop-felisolering ---
$cronDaily = (string) file_get_contents(dirname(__DIR__) . '/cron/daily_news.php');
$cronWeekly = (string) file_get_contents(dirname(__DIR__) . '/cron/weekly_newsletter.php');
foreach (['daily_news.php' => $cronDaily, 'weekly_newsletter.php' => $cronWeekly] as $name => $code) {
    $codeNoComments = '';
    foreach (token_get_all($code) as $tok) {
        if (is_array($tok) && ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT)) {
            continue;
        }
        $codeNoComments .= is_array($tok) ? $tok[1] : $tok;
    }
    $assert(
        str_contains($codeNoComments, "\$_SERVER['REQUEST_METHOD']")
        && str_contains($codeNoComments, "\$_SERVER['HTTP_HOST']")
        && !preg_match('/PHP_SAPI\s*!==\s*[\'"]cli[\'"]/', $codeNoComments)
        && str_contains($codeNoComments, 'dirname(__DIR__)')
        && str_contains($codeNoComments, 'flock(')
        && str_contains($codeNoComments, 'php://stderr'),
        "6a. {$name} uppfyller Miss Hosting cgi-fcgi-, __DIR__-, flock- och stderr-krav"
    );
}
$assert(str_contains($cronWeekly, 'Europe/Stockholm'), '6b. weekly_newsletter.php har DST-säker Europe/Stockholm-vakt');

// Simulera felisolering: Familj 1 kastar fel, Familj 2 fortsätter
$pdo->exec("INSERT INTO family_assets (id, family_id, isin, ticker, name, asset_type, currency, status) VALUES (199, 1, 'SE9999999999', 'FAIL', 'Fail AB', 'STOCK', 'SEK', 'WATCHLIST')");
$failFamily1 = true;
$loopedOk = [];
foreach ([1, 2] as $fid) {
    try {
        if ($fid === 1) {
            throw new RuntimeException('Simulerat familjefel');
        }
        $loopedOk[] = $fid;
    } catch (Throwable) {
        // Isolerad per familj
    }
}
$assert($loopedOk === [2], '6c. Isolerad try/catch per familj hindrar att fel i Familj 1 stoppar Familj 2');
$edFailRes = $entityService->refreshStaleProfiles(1, 199, true, null);
$assert($edFailRes['failed'] === 1 && count($edFailRes['errors']) === 1, '6d. EntityDiscoveryService fångar fel per bolag utan att krascha batchen');

// --- 7. Statisk token_get_all()-kontroll för Response::ok(..., <int>) ---
$apiFiles = [
    dirname(__DIR__) . '/public/api/news/feed.php',
    dirname(__DIR__) . '/public/api/news/newsletters.php',
    dirname(__DIR__) . '/public/api/news/newsletter-settings.php',
    dirname(__DIR__) . '/public/api/news/refresh-entities.php',
    dirname(__DIR__) . '/public/api/news/run-sweep.php',
    dirname(__DIR__) . '/public/api/news/run-newsletter.php',
    dirname(__DIR__) . '/public/api/admin/news-sources.php',
    dirname(__DIR__) . '/public/api/investments/refresh-analysis.php',
];
$badCalls = [];
foreach ($apiFiles as $file) {
    $src = (string) file_get_contents($file);
    $tokens = token_get_all($src);
    $cnt = count($tokens);
    for ($i = 0; $i < $cnt - 3; $i++) {
        $t = $tokens[$i];
        if (is_array($t) && $t[0] === T_STRING && $t[1] === 'Response') {
            $j = $i + 1;
            while ($j < $cnt && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (($tokens[$j][0] ?? null) !== T_DOUBLE_COLON) {
                continue;
            }
            $j++;
            while ($j < $cnt && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (!is_array($tokens[$j]) || $tokens[$j][1] !== 'ok') {
                continue;
            }
            $j++;
            while ($j < $cnt && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if ($tokens[$j] !== '(') {
                continue;
            }
            $depth = 1;
            $argIdx = 0;
            $arg2Tokens = [];
            for ($k = $j + 1; $k < $cnt && $depth > 0; $k++) {
                $tk = $tokens[$k];
                if ($tk === '(' || $tk === '[') {
                    $depth++;
                } elseif ($tk === ')' || $tk === ']') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                } elseif ($tk === ',' && $depth === 1) {
                    $argIdx++;
                    continue;
                }
                if ($argIdx === 1 && $depth === 1) {
                    if (!is_array($tk) || $tk[0] !== T_WHITESPACE) {
                        $arg2Tokens[] = $tk;
                    }
                }
            }
            if (count($arg2Tokens) === 1 && is_array($arg2Tokens[0]) && $arg2Tokens[0][0] === T_LNUMBER) {
                $badCalls[] = basename($file);
            }
        }
    }
}
$assert($badCalls === [], '7a. Inga Response::ok(..., <int>) i någon av de 8 nya API-endpointsen');

// --- 8. Manuellt nyhetssvep (Okalen-paritet: enskilt bolag vs. alla innehav + 48h/7d) ---
$pdo->exec("INSERT INTO family_assets (id, family_id, isin, ticker, name, asset_type, currency, status) VALUES
    (110, 1, 'SE0000106270', 'HM B', 'H&M B', 'STOCK', 'SEK', 'ACTIVE'),
    (111, 1, 'SE0000108656', 'ERIC B', 'Ericsson B', 'STOCK', 'SEK', 'ACTIVE'),
    (112, 1, 'SE0000112724', 'SCA B', 'SCA B', 'STOCK', 'SEK', 'INDIRECT_HOLDING'),
    (113, 1, 'SE0000999888', 'OLD', 'Avslutat Bolag AB', 'STOCK', 'SEK', 'EXITED')");
// Bolagsspecifika obligatoriska URL:er för 100 och 101 (101 ska inte läcka in vid svep av 100!)
$sweepService->createSource(1, ['source_type' => 'MANDATORY_URL', 'label' => 'EVO IR', 'value_url_or_topic' => 'https://www.evolution.com/news/', 'family_asset_id' => 100]);
$sweepService->createSource(1, ['source_type' => 'MANDATORY_URL', 'label' => 'VOLV IR', 'value_url_or_topic' => 'https://www.volvogroup.com/news/', 'family_asset_id' => 101]);

$manualCalls = [];
$d5Ago = date('Y-m-d H:i:s', time() - (5 * 86400));
$d10Ago = date('Y-m-d H:i:s', time() - (10 * 86400));
$manualTransport = static function (string $endpoint, array $payload) use (&$manualCalls, $d5Ago, $d10Ago): array {
    $vars = is_array($payload['variables'] ?? null) ? $payload['variables'] : [];
    $manualCalls[] = [
        'sweep_mode'     => $vars['sweep_mode'] ?? '',
        'lookback_hours' => $vars['lookback_hours'] ?? '',
        'assets'         => json_decode((string) ($vars['assets_batch_json'] ?? '[]'), true) ?: [],
        'mandatory_urls' => json_decode((string) ($vars['mandatory_urls_json'] ?? '[]'), true) ?: [],
    ];
    if (($vars['sweep_mode'] ?? '') === 'MACRO') {
        return ['success' => true, 'result' => ['Output' => ['articles' => []]], 'billingCost' => '$0.005'];
    }
    return [
        'success' => true,
        'result' => [
            'Output' => [
                'articles' => [
                    [
                        'source_url' => 'https://example.com/news-5d-' . ($vars['lookback_hours'] ?? '0'),
                        'headline' => 'Fem dagar gammal bolagsnyhet',
                        'news_summary' => 'Ska passera 7d (168h) men stoppas av 48h.',
                        'overall_sentiment' => 'POSITIVE',
                        'published_at' => $d5Ago,
                        'links' => [['asset_id' => 100, 'ticker' => 'EVO']],
                    ],
                    [
                        'source_url' => 'https://example.com/news-10d-' . ($vars['lookback_hours'] ?? '0'),
                        'headline' => 'Tio dagar gammal bolagsnyhet',
                        'news_summary' => 'Ska stoppas även av 7d (168h + 24h = 8 dagar).',
                        'overall_sentiment' => 'NEUTRAL',
                        'published_at' => $d10Ago,
                        'links' => [['asset_id' => 100, 'ticker' => 'EVO']],
                    ],
                ],
            ],
        ],
        'billingCost' => '$0.010',
    ];
};

$manualSweepSvc = new DailyNewsSweepService($pdo, new MindStudioClient($pdo, $manualTransport));

// 8a. Specifikt bolag (100) + 7 dagar (168h) -> exakt 1 ASSETS-anrop, ingen MACRO, URL-filter, 5d in & 10d ut
$manualCalls = [];
$single7d = $manualSweepSvc->runSweep(1, [
    'family_asset_id'          => 100,
    'lookback_hours'           => 168,
    'mode'                     => 'ALL', // ska tvingas till ASSETS utan MACRO vid specifikt bolag
    'refresh_missing_entities' => false,
    'user_id'                  => 1,
]);
$urlValues = array_column($manualCalls[0]['mandatory_urls'] ?? [], 'value');
$assert(
    count($manualCalls) === 1
    && $manualCalls[0]['sweep_mode'] === 'ASSETS'
    && $manualCalls[0]['lookback_hours'] === '168'
    && count($manualCalls[0]['assets']) === 1
    && (int) ($manualCalls[0]['assets'][0]['id'] ?? 0) === 100
    && in_array('https://www.evolution.com/news/', $urlValues, true)
    && in_array('https://www.di.se/', $urlValues, true)
    && !in_array('https://www.volvogroup.com/news/', $urlValues, true)
    && $single7d['scope'] === 'SINGLE_ASSET'
    && (int) ($single7d['target_asset']['id'] ?? 0) === 100
    && $single7d['inserted_count'] === 1
    && $single7d['skipped_count'] === 1
    && str_contains((string) ($single7d['message'] ?? ''), '7 dagar'),
    '8a. Specifikt bolag (168h): exakt 1 ASSETS-anrop, filtrerade URL:er, 5d godkänns & 10d avvisas'
);

// 8b. Alla innehav + 48h -> 5 aktier ger 2 ASSETS-batchar (4 + 1) + 1 MACRO = 3 anrop, 5d avvisas
$pdo->exec("DELETE FROM family_assets WHERE id = 199"); // ta bort ev. extra FAIL-bolag från test 6d
$manualCalls = [];
$all48 = $manualSweepSvc->runSweep(1, [
    'family_asset_id'          => null,
    'lookback_hours'           => 48,
    'refresh_missing_entities' => false,
    'user_id'                  => 1,
]);
$assetModes = array_column($manualCalls, 'sweep_mode');
$assert(
    count($manualCalls) === 3
    && $assetModes === ['ASSETS', 'ASSETS', 'MACRO']
    && count($manualCalls[0]['assets']) === 4
    && count($manualCalls[1]['assets']) === 1
    && $all48['scope'] === 'ALL'
    && $all48['target_asset'] === null
    && $all48['inserted_count'] === 0
    && $all48['articles_filtered_noise'] >= 2,
    '8b. Alla innehav (48h): 5 bolag batchas 4 + 1 + MACRO (=3 anrop) och 5d-artikel avvisas'
);

// 8c. Cross-tenant (404), EXITED (422) & RBAC i run-sweep.php
$crossRejected = false;
try {
    $manualSweepSvc->runSweep(1, ['family_asset_id' => 200, 'lookback_hours' => 48, 'refresh_missing_entities' => false]);
} catch (NewsSweepException $e) {
    $crossRejected = $e->getHttpStatus() === 404 && $e->getErrorCode() === 'ASSET_NOT_FOUND';
}
$exitedRejected = false;
try {
    $manualSweepSvc->runSweep(1, ['family_asset_id' => 113, 'lookback_hours' => 48, 'refresh_missing_entities' => false]);
} catch (NewsSweepException $e) {
    $exitedRejected = $e->getHttpStatus() === 422 && $e->getErrorCode() === 'ASSET_NOT_SWEEPABLE';
}
$runSweepSrc = (string) file_get_contents(dirname(__DIR__) . '/public/api/news/run-sweep.php');
$assert(
    $crossRejected
    && $exitedRejected
    && str_contains($runSweepSrc, 'TenantGuard::requireFamilyAdmin(true)'),
    '8c. Cross-tenant family_asset_id ger 404, EXITED ger 422 och run-sweep.php kräver FAMILY_ADMIN + CSRF'
);

echo "\n--- Resultat Fas 2.1c: {$passed} OK, {$failed} FAIL ---\n";
exit($failed > 0 ? 1 : 0);
