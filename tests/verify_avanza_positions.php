#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifiering av smart AI-formatanalys, global Avanza Positioner-profil (12 kolumner)
 * och dubbelriktad kontomatchning i Steg B.
 *
 * Körs via CLI: php -d extension=pdo_sqlite tests/verify_avanza_positions.php
 */

if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST'])) {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

define('MIN_EKONOMI_SKIP_ENV_LOAD', true);
require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Import\ImportFormatAnalyzer;
use MinEkonomi\Services\Import\ImportProfileMatcher;
use MinEkonomi\Services\Import\SwedishBankHintDetector;
use MinEkonomi\Services\Import\UniversalImportGate;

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

Config::loadArray([
    'app' => ['timezone' => 'Europe/Stockholm'],
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS'          => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY'          => 'base64:' . base64_encode(random_bytes(32)),
    ],
    'mindstudio' => [
        'api_base_url'            => 'https://api.mindstudio.ai/developer/v2',
        'api_key'                 => 'test-key',
        'app_id'                  => 'test-app',
        'analyze_import_workflow' => 'analyze_import_format',
        'import_auto_confidence'  => 90,
        'workflows'               => ['analyze_import_format' => 'analyze_import_format'],
        'timeout_seconds'         => 10,
        'fallback_usd_sek_rate'   => 10.50,
    ],
]);

// Convert schema.sql to SQLite DDL
$schemaSql = (string) file_get_contents(dirname(__DIR__) . '/database/schema.sql');
$sqliteParts = [];
preg_match_all('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`([a-z_]+)`\s*\((.*?)\)\s*ENGINE=/is', $schemaSql, $matches, PREG_SET_ORDER);
foreach ($matches as $m) {
    $tbl = $m[1];
    $body = $m[2];
    $lines = [];
    foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
        $t = trim(rtrim(trim($line), ','));
        if ($t === '' || preg_match('/^(UNIQUE\s+)?KEY\b/i', $t) || (preg_match('/^PRIMARY\s+KEY/i', $t) && str_contains($body, 'AUTO_INCREMENT')) || preg_match('/^CONSTRAINT\s+/i', $t)) {
            continue;
        }
        if (preg_match('/^`([a-z0-9_]+)`\s+(.*)$/i', $t, $cm)) {
            $col = $cm[1];
            $def = preg_replace("/\s+COMMENT\s+'[^']*'/i", '', $cm[2]) ?? $cm[2];
            $def = preg_replace('/\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP/i', '', $def) ?? $def;
            if (stripos($def, 'AUTO_INCREMENT') !== false) {
                $lines[] = "`{$col}` INTEGER PRIMARY KEY AUTOINCREMENT";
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
            $lines[] = "`{$col}` {$def}";
        }
    }
    $sqliteParts[] = "CREATE TABLE `{$tbl}` (\n  " . implode(",\n  ", $lines) . "\n);";
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec(implode("\n\n", $sqliteParts));
Database::setConnection($pdo);

$pdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'Testfamiljen', 'testfamiljen');");
$pdo->exec("INSERT INTO users (id, email, display_name) VALUES (1, 'admin@test.se', 'Anna Admin'), (2, 'member@test.se', 'Erik Member');");
$pdo->exec("INSERT INTO family_memberships (family_id, user_id, role) VALUES (1, 1, 'FAMILY_ADMIN'), (1, 2, 'FAMILY_MEMBER');");

$crypto = new CryptoService();
$adminCtx = new TenantContext(
    userId: 1,
    email: 'admin@test.se',
    displayName: 'Anna Admin',
    isSystemAdmin: false,
    activeFamilyId: 1,
    activeFamilyName: 'Testfamiljen',
    familyRole: 'FAMILY_ADMIN',
    idleTimeoutMinutes: 120,
    csrfToken: 'csrf-admin'
);

$tmpDir = MIN_EKONOMI_ROOT . '/storage/tmp_uploads';
if (!is_dir($tmpDir)) {
    @mkdir($tmpDir, 0750, true);
}

$positionsCsvContent = "\xEF\xBB\xBF"
    . "Kontonummer;Namn;Kortnamn;Volym;Marknadsvärde;GAV (SEK);GAV;Valuta;Land;ISIN;Marknad;Typ\n"
    . "9551-4878491;Generic Sweden;GENI;512;20633,60;39,49;39,49;SEK;SE;SE0001790791;FNSE;STOCK\n"
    . "9551-4878491;Rize Cybersecurity and Data Privacy UCITS ETF - USD Acc;RCRS;125;20104,51;160,12;14,19;EUR;DE;IE00BJXRZJ40;XETR;EXCHANGE_TRADED_FUND\n"
    . "9551-4878491;Spiltan Räntefond Sverige;Spiltan Räntefond Sverige;121,835203;18689,52;135,14;135,14;SEK;SE;SE0002152140;FUND;FUND\n"
    . "9551-4878491;JD.com ADR;JD;71;20367,06;279,87;26,51;USD;US;US47215P1066;XNAS;STOCK\n";

// =============================================================================
// 1. SwedishBankHintDetector & Anti-hallucinationsspärr (0 PII skickas till AI)
// =============================================================================
$hintRows = [
    ['row_index' => 0, 'cells' => ['Kontonummer', 'Namn', 'Volym', 'Marknadsvärde', 'GAV (SEK)', 'GAV', 'ISIN']],
    ['row_index' => 1, 'cells' => ['9551-4878491', 'Generic Sweden', '512', '20633,60', '39,49', '39,49', 'SE0001790791']],
];
$hints = SwedishBankHintDetector::detect($hintRows, '2026-12-27_positioner.csv');
$assert($hints['detected_bank_hint'] === 'Avanza', 'SwedishBankHintDetector: 9551-4878491 -> Avanza');
$assert($hints['detection_source'] === 'clearing_number', 'SwedishBankHintDetector: detection_source = clearing_number');
$assert($hints['detected_snapshot_date'] === '2026-12-27', 'SwedishBankHintDetector: extraherar snapshot-datum 2026-12-27 ur filnamn');
$assert($hints['filename_domain_hint'] === 'INVESTMENT_POSITIONS', 'SwedishBankHintDetector: känner igen domänledtråd positioner');
$assert(SwedishBankHintDetector::detectBankFromClearingNumber('9101-1234567') === 'Nordnet', 'Clearing 9101 -> Nordnet');
$assert(SwedishBankHintDetector::detectBankFromClearingNumber('9250-1234567') === 'SBAB', 'Clearing 9250 -> SBAB');
$assert(SwedishBankHintDetector::detectBankFromClearingNumber('5001-1234567') === 'SEB', 'Clearing 5001 -> SEB');
$assert(SwedishBankHintDetector::detectBankFromClearingNumber('6001-1234567') === 'Handelsbanken', 'Clearing 6001 -> Handelsbanken');
$assert(SwedishBankHintDetector::detectBankFromClearingNumber('9159-123.456-4') === 'Skandia', 'Clearing 9159 -> Skandia');
$assert(SwedishBankHintDetector::detectBankFromClearingNumber('2026-12-27') === null, 'ISO-datum matchas aldrig som clearingnummer');
$assert(SwedishBankHintDetector::detectBankFromClearingNumber('SE0001790791') === null, 'ISIN matchas aldrig som clearingnummer');

// Mockad AI som hallucinerar "Generic Sweden" och verifiering att råa numret aldrig skickas
$capturedPayloads = [];
$hallucinatingTransport = static function (string $url, array $payload) use (&$capturedPayloads): array {
    $capturedPayloads[] = $payload;
    return [
        'success' => true,
        'result' => [
            'import_format_result' => [
                'source_name' => 'Generic Sweden',
                'target_domain' => 'INVESTMENT_POSITIONS',
                'suggested_account_category' => 'INVESTMENT',
                'confidence_pct' => 92,
                'header_row_index' => 0,
                'column_map' => [
                    'account_number' => 'Kontonummer',
                    'security_name'  => 'Namn',
                    'short_name'     => 'Kortnamn',
                    'volume'         => 'Volym',
                    'market_value'   => 'Marknadsvärde',
                    'avg_price'      => 'GAV', // Ska uppgraderas till "GAV (SEK)"!
                    'currency'       => 'Valuta',
                    'isin'           => 'ISIN',
                    'type'           => 'Typ',
                ],
                'parsing_rules' => ['date_format' => 'YYYY-MM-DD', 'decimal_separator' => ',', 'invert_amount_sign' => false],
                'account_source' => ['mode' => 'NONE'],
                'uncertainties' => [],
            ],
        ],
        'billingCost' => '$0.0020',
    ];
};

$mockClient = new MindStudioClient($pdo, $hallucinatingTransport);
$analyzer = new ImportFormatAnalyzer($pdo, $mockClient);
$aiRes = $analyzer->analyze($adminCtx, [
    'filename_clean' => '2026-12-27_positioner.csv',
    'file_kind'      => 'CSV',
    'delimiter'      => ';',
    'rows'           => [
        ['row_index' => 0, 'cells' => ['Kontonummer', 'Namn', 'Kortnamn', 'Volym', 'Marknadsvärde', 'GAV (SEK)', 'GAV', 'Valuta', 'Land', 'ISIN', 'Marknad', 'Typ']],
        ['row_index' => 1, 'cells' => ['9551-4878491', 'Generic Sweden', 'GENI', '512', '20633,60', '39,49', '39,49', 'SEK', 'SE', 'SE0001790791', 'FNSE', 'STOCK']],
    ],
]);
$assert($aiRes['success'] === true, 'ImportFormatAnalyzer körde mockat AI-anrop');
$sentBlob = json_encode($capturedPayloads[0] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
$assert(!str_contains($sentBlob, '9551-4878491') && !str_contains($sentBlob, '4878491'), 'Rått kontonummer 9551-4878491 skickades ALDRIG till AI');
$assert(str_contains($sentBlob, 'detected_bank_hint') && str_contains($sentBlob, 'Avanza'), 'Anonym detected_bank_hint = Avanza skickades till AI');
$assert(str_contains($sentBlob, 'detected_snapshot_date') && str_contains($sentBlob, '2026-12-27'), 'detected_snapshot_date = 2026-12-27 skickades till AI');
$assert(str_contains($sentBlob, 'canonical_column_keys'), 'canonical_column_keys skickades i AI-payload');
$assert(($aiRes['proposal']['source_name'] ?? '') === 'Avanza', 'Anti-hallucination: "Generic Sweden" ersattes med "Avanza"');
$cm = $aiRes['proposal']['profile_json']['column_map'] ?? [];
$assert(($cm['instrument_name'] ?? '') === 'Namn', 'Nyckelnormalisering: security_name -> instrument_name');
$assert(($cm['quantity'] ?? '') === 'Volym', 'Nyckelnormalisering: volume -> quantity');
$assert(($cm['market_value_sek'] ?? '') === 'Marknadsvärde', 'Nyckelnormalisering: market_value -> market_value_sek');
$assert(($cm['avg_cost_sek'] ?? '') === 'GAV (SEK)', 'SEK-prioritering: avg_price/GAV uppgraderades till "GAV (SEK)"');
$assert(($cm['ticker'] ?? '') === 'Kortnamn', 'Nyckelnormalisering: short_name -> ticker');
$assert(($cm['account'] ?? '') === 'Kontonummer', 'Nyckelnormalisering: account_number -> account');
$assert(($aiRes['proposal']['profile_json']['account_source']['mode'] ?? '') === 'COLUMN', 'account_source sattes automatiskt till COLUMN');

// Anti-hallucination UTAN bank-hint => tomt "", aldrig "Generic Sweden"
$noHintSan = $analyzer->sanitizeAiResult(
    ['source_name' => 'Generic Sweden', 'target_domain' => 'INVESTMENT_POSITIONS', 'header_row_index' => 0, 'column_map' => ['name' => 'Namn']],
    [
        ['row_index' => 0, 'cells' => ['Namn', 'Antal', 'Värde']],
        ['row_index' => 1, 'cells' => ['Generic Sweden', '10', '1000']],
    ],
    [],
    ['detected_bank_hint' => null]
);
$assert($noHintSan['source_name'] === '', 'Anti-hallucination utan bank-hint lämnar source_name tomt ("") i stället för "Generic Sweden"');

// =============================================================================
// 2. Global Avanza Positioner-profil (12 kolumner) i Spår 1 (0 AI-tokens)
// =============================================================================
$expectedFp = '9415f8faf8f7fd86532253b23029aa0bc29e00fba22d03ae1864024275c36f0b';
$computedFp = ImportProfileMatcher::computeFingerprint('CSV', ['Kontonummer', 'Namn', 'Kortnamn', 'Volym', 'Marknadsvärde', 'GAV (SEK)', 'GAV', 'Valuta', 'Land', 'ISIN', 'Marknad', 'Typ']);
$assert($computedFp === $expectedFp, 'Exakt format_fingerprint för Avanza 12-kolumners positioner matchar migreringen');
$migSql = (string) file_get_contents(dirname(__DIR__) . '/database/migrations/2026_12_27_avanza_positions_profile.sql');
$assert(str_contains($migSql, $expectedFp), 'Migreringsfilen innehåller exakt format_fingerprint');

$aiCallsPos = 0;
$countingClient = new MindStudioClient($pdo, static function () use (&$aiCallsPos): array {
    $aiCallsPos++;
    return ['status' => 500, 'body' => '{}'];
});
$gate = new UniversalImportGate($pdo, $crypto, $countingClient);

$posFile = $tmpDir . '/test_pos_12col.tmp';
file_put_contents($posFile, $positionsCsvContent);
$posRes = $gate->processUpload($adminCtx, $posFile, '2026-12-27_positioner.csv');

$assert(!is_file($posFile), 'Originalfilen raderades omedelbart efter uppladdning');
$assert($aiCallsPos === 0, 'Global Avanza Positioner-profil matchade i Spår 1 med 0 AI-anrop');
$assert(($posRes['status'] ?? '') === 'NEEDS_CONFIRMATION', 'Pausade i Steg B för nytt konto ****8491');
$assert(($posRes['match_type'] ?? '') === 'EXACT', 'match_type === EXACT mot global 12-kolumners profil');
$assert(($posRes['parse_stats']['valid_count'] ?? 0) === 4 && ($posRes['parse_stats']['validity_pct'] ?? 0) === 100, '100 % giltiga rader (4 av 4) i förhandsvisningen');
$assert(($posRes['snapshot_date_resolved'] ?? '') === '2026-12-27', 'snapshot_date_resolved === 2026-12-27 från filnamnet');

$previewByIsin = [];
foreach ($posRes['preview_rows'] ?? [] as $pr) {
    $previewByIsin[(string) ($pr['isin'] ?? '')] = $pr;
}
$assert(($previewByIsin['IE00BJXRZJ40']['asset_type'] ?? '') === 'ETF', 'EXCHANGE_TRADED_FUND normaliserades till ETF (inte FUND)');
$assert(($previewByIsin['IE00BJXRZJ40']['avg_cost_sek'] ?? '') === '160.120000', 'GAV (SEK) används för Rize ETF (160.12, inte 14.19)');
$assert(($previewByIsin['US47215P1066']['avg_cost_sek'] ?? '') === '279.870000', 'GAV (SEK) används för JD.com ADR (279.87, inte 26.51)');
$assert(($previewByIsin['SE0002152140']['asset_type'] ?? '') === 'FUND', 'FUND normaliserades till FUND');
$assert(($previewByIsin['SE0001790791']['market_price_native'] ?? '') === '40.300000', 'Härledd last_price_sek = 20633.60 / 512 = 40.300000');

$ua = $posRes['unknown_accounts'][0] ?? [];
$assert(($ua['suggested_institution'] ?? '') === 'Avanza', 'Steg B föreslår rent institutnamn "Avanza"');
$assert(($ua['suggested_display_name'] ?? '') === 'Avanza ****8491', 'Steg B föreslår rent kontonamn "Avanza ****8491"');
$assert(($ua['suggested_action'] ?? '') === 'CREATE_NEW', 'Utan befintliga konton föreslås CREATE_NEW');

// Commit via confirmStagingSession
$confirmRes = $gate->confirmStagingSession($adminCtx, (string) $posRes['staging_token'], [
    'save_profile' => false,
    'snapshot_date' => '2026-12-27',
    'account_decisions' => [
        $ua['account_key'] => [
            'action'           => 'CREATE_NEW',
            'account_key'      => $ua['account_key'],
            'bidx'             => $ua['bidx'],
            'display_name'     => 'Avanza ****8491',
            'institution'      => 'Avanza',
            'account_category' => 'INVESTMENT',
        ],
    ],
]);
$assert(($confirmRes['inserted_new'] ?? 0) === 4 && ($confirmRes['quarantined_rows'] ?? 0) === 0, 'Commit skapade 4 position_snapshots med 0 karantänrader');
$rizeType = (string) $pdo->query("SELECT asset_type FROM family_assets WHERE family_id = 1 AND isin = 'IE00BJXRZJ40'")->fetchColumn();
$rizeTicker = (string) $pdo->query("SELECT ticker FROM family_assets WHERE family_id = 1 AND isin = 'IE00BJXRZJ40'")->fetchColumn();
$assert($rizeType === 'ETF' && $rizeTicker === 'RCRS', 'family_assets sparade Rize ETF med asset_type=ETF och ticker=RCRS');

// =============================================================================
// 3. AI-reparationsförsök (max 1 anrop vid < 95 % giltighet på okända rubriker)
// =============================================================================
$repairCallCount = 0;
$repairTransport = static function (string $url, array $payload) use (&$repairCallCount): array {
    $repairCallCount++;
    if ($repairCallCount === 1) {
        // Första svaret mappar fel kolumner => 0 % giltighet
        return [
            'success' => true,
            'result' => [
                'import_format_result' => [
                    'source_name' => 'Okänd mäklare',
                    'target_domain' => 'INVESTMENT_POSITIONS',
                    'confidence_pct' => 70,
                    'header_row_index' => 0,
                    'column_map' => ['instrument_name' => 'Mäklarnot', 'quantity' => 'Mäklarnot'],
                ],
            ],
            'billingCost' => '$0.0010',
        ];
    }
    // Andra svaret (reparation) kontrollerar att repair_context skickades och rättar mappningen
    $hasRepairCtx = str_contains((string) ($payload['variables']['schema_context_json'] ?? ''), 'repair_context');
    if (!$hasRepairCtx) {
        return ['success' => false];
    }
    return [
        'success' => true,
        'result' => [
            'import_format_result' => [
                'source_name' => 'Degiro',
                'target_domain' => 'INVESTMENT_POSITIONS',
                'confidence_pct' => 94,
                'header_row_index' => 0,
                'column_map' => [
                    'security_name' => 'ProduktX',
                    'volume'        => 'StX',
                    'market_value'  => 'VärdeX',
                    'avg_price'     => 'SnittX',
                ],
            ],
        ],
        'billingCost' => '$0.0015',
    ];
};
$repairGate = new UniversalImportGate($pdo, $crypto, new MindStudioClient($pdo, $repairTransport));
$unknownPosFile = $tmpDir . '/test_degiro_pos.tmp';
file_put_contents($unknownPosFile, "ProduktX;StX;VärdeX;SnittX;Mäklarnot\nVolvo B;10;2500,00;220,00;OK\nInvestor B;5;1500,00;260,00;OK\n");
$repRes = $repairGate->processUpload($adminCtx, $unknownPosFile, 'degiro_innehav_2026-12-27.csv');
$assert($repairCallCount === 2, 'Automatiskt reparationsförsök kördes exakt 1 gång (totalt 2 anrop)');
$assert(($repRes['parse_stats']['validity_pct'] ?? 0) === 100 && ($repRes['parse_stats']['valid_count'] ?? 0) === 2, 'Reparationsförsök lyfte giltighetsgraden till 100 % (2 av 2)');

// =============================================================================
// 4. Dubbelriktad smart kontomatchning i Steg B + Pensions-RBAC-isolering
// =============================================================================
// A) Skapa konto från positionsfil (9553-6328575) -> importera transaktionsfil (6328575)
$posFile2 = $tmpDir . '/test_pos_6328575.tmp';
file_put_contents(
    $posFile2,
    "\xEF\xBB\xBFKontonummer;Namn;Kortnamn;Volym;Marknadsvärde;GAV (SEK);GAV;Valuta;Land;ISIN;Marknad;Typ\n"
    . "9553-6328575;Investor B;INVE B;10;3000,00;250,00;250,00;SEK;SE;SE0015811963;XSTO;STOCK\n"
);
$p2 = $gate->processUpload($adminCtx, $posFile2, '2026-12-27_positioner.csv');
$ua2 = $p2['unknown_accounts'][0];
$gate->confirmStagingSession($adminCtx, (string) $p2['staging_token'], [
    'save_profile' => false,
    'account_decisions' => [
        $ua2['account_key'] => [
            'action'           => 'CREATE_NEW',
            'account_key'      => $ua2['account_key'],
            'bidx'             => $ua2['bidx'],
            'display_name'     => 'ISK Avanza 8575',
            'institution'      => 'Avanza',
            'account_category' => 'INVESTMENT',
        ],
    ],
]);
$iskAcctId = (int) $pdo->query("SELECT id FROM accounts WHERE family_id = 1 AND display_name = 'ISK Avanza 8575'")->fetchColumn();
$assert($iskAcctId > 0, 'Skapade ISK Avanza 8575 från positionsfil med 9553-6328575');

$txFileMatch = $tmpDir . '/test_tx_6328575.tmp';
file_put_contents(
    $txFileMatch,
    "\xEF\xBB\xBFDatum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Transaktionsvaluta;Courtage;Valutakurs;Instrumentvaluta;ISIN;Resultat\n"
    . "2026-12-22;6328575;Köp;Investor B;10;250,00;-2500,00;SEK;0,00;1,00;SEK;SE0015811963;\n"
);
$txRes = $gate->processUpload($adminCtx, $txFileMatch, 'transaktioner.csv');
$txUa = $txRes['unknown_accounts'][0] ?? [];
$assert(($txUa['suggested_action'] ?? '') === 'LINK_EXISTING', 'Omvänd matchning (9553-6328575 -> 6328575) föreslår LINK_EXISTING');
$assert((int) ($txUa['suggested_target_account_id'] ?? 0) === $iskAcctId, 'Föreslaget målkonto pekar exakt på ISK Avanza 8575');

// B) Omvänt: befintligt konto lagrat med enbart 7771234 -> positionsfil med 9552-7771234
$bidx777 = $crypto->computeBlindIndex(1, 'Avanza', '7771234');
$enc777 = $crypto->encryptAccountNumber(1, '7771234');
$pdo->prepare(
    "INSERT INTO accounts (family_id, account_category, institution, display_name, account_number_enc, account_number_bidx, account_number_masked, currency, opening_balance_sek, is_active)
     VALUES (1, 'INVESTMENT', 'Avanza', 'KF Avanza 1234', :enc, :bidx, '****1234', 'SEK', 0.00, 1)"
)->execute([':enc' => $enc777, ':bidx' => $bidx777]);
$kfAcctId = (int) $pdo->lastInsertId();

$posFileRev = $tmpDir . '/test_pos_7771234.tmp';
file_put_contents(
    $posFileRev,
    "\xEF\xBB\xBFKontonummer;Namn;Kortnamn;Volym;Marknadsvärde;GAV (SEK);GAV;Valuta;Land;ISIN;Marknad;Typ\n"
    . "9552-7771234;Investor B;INVE B;5;1500,00;250,00;250,00;SEK;SE;SE0015811963;XSTO;STOCK\n"
);
$revRes = $gate->processUpload($adminCtx, $posFileRev, '2026-12-27_positioner.csv');
$revUa = $revRes['unknown_accounts'][0] ?? [];
$assert(($revUa['suggested_action'] ?? '') === 'LINK_EXISTING' && (int) ($revUa['suggested_target_account_id'] ?? 0) === $kfAcctId, 'Framåtriktad matchning (6328575 -> 9552-7771234) föreslår rätt befintligt konto');

// C) RBAC: Annan medlems privata PENSION-konto (ägare user_id = 2) föreslås ALDRIG för admin (user_id = 1)
//    via smart matchning (clearing+konto) OCH blockeras (403) vid exakt bidx-träff
$bidxPriv = $crypto->computeBlindIndex(1, 'Avanza', '9994444');
$encPriv = $crypto->encryptAccountNumber(1, '9553-9994444');
$pdo->prepare(
    "INSERT INTO accounts (family_id, account_category, owner_user_id, institution, display_name, account_number_enc, account_number_bidx, account_number_masked, currency, opening_balance_sek, is_active)
     VALUES (1, 'PENSION', 2, 'Avanza', 'Eriks hemliga pension', :enc, :bidx, '****4444', 'SEK', 0.00, 1)"
)->execute([':enc' => $encPriv, ':bidx' => $bidxPriv]);

$posFilePrivSmart = $tmpDir . '/test_pos_priv_smart.tmp';
file_put_contents(
    $posFilePrivSmart,
    "\xEF\xBB\xBFKontonummer;Namn;Kortnamn;Volym;Marknadsvärde;GAV (SEK);GAV;Valuta;Land;ISIN;Marknad;Typ\n"
    . "9553-9994444;Investor B;INVE B;5;1500,00;250,00;250,00;SEK;SE;SE0015811963;XSTO;STOCK\n"
);
$privRes = $gate->processUpload($adminCtx, $posFilePrivSmart, '2026-12-27_positioner.csv');
$privUa = $privRes['unknown_accounts'][0] ?? [];
$assert(($privUa['suggested_target_account_id'] ?? null) === null && ($privUa['suggested_action'] ?? '') === 'CREATE_NEW', 'RBAC: Annan medlems privata PENSION-konto föreslås aldrig via clearing/last-4');

$posFilePrivExact = $tmpDir . '/test_pos_priv_exact.tmp';
file_put_contents(
    $posFilePrivExact,
    "\xEF\xBB\xBFKontonummer;Namn;Kortnamn;Volym;Marknadsvärde;GAV (SEK);GAV;Valuta;Land;ISIN;Marknad;Typ\n"
    . "9994444;Investor B;INVE B;5;1500,00;250,00;250,00;SEK;SE;SE0015811963;XSTO;STOCK\n"
);
$exactBlocked = false;
try {
    $gate->processUpload($adminCtx, $posFilePrivExact, '2026-12-27_positioner.csv');
} catch (\RuntimeException $e) {
    $exactBlocked = ($e->getCode() === 403);
}
$assert($exactBlocked, 'RBAC: Exakt träff på annan medlems privata PENSION-konto blockeras med 403');

echo "\nTotalt: {$passed} PASS, {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
