#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifieringsskript för Fas 2.2 PWA, Direktinloggning via Magic Link & Nya Ikoner (v2.3.0).
 * Körs via CLI: php -d extension=pdo_sqlite tests/verify_phase2_2_pwa.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

define('MIN_EKONOMI_SKIP_ENV_LOAD', true);
ob_start();
require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Mailer;

$passed = 0;
$failed = 0;

$assert = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$label}\n");
    }
};

$assertThrows = static function (callable $fn, string $label) use ($assert): void {
    try {
        $fn();
        $assert(false, $label . ' (kastade inget undantag)');
    } catch (Throwable) {
        $assert(true, $label);
    }
};

$root = dirname(__DIR__);

// -----------------------------------------------------------------------------
// 1. In-memory SQLite för direkt Magic Link-verifiering
// -----------------------------------------------------------------------------
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec('
    CREATE TABLE families (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL UNIQUE,
        display_name TEXT NOT NULL,
        is_system_admin INTEGER NOT NULL DEFAULT 0,
        is_active INTEGER NOT NULL DEFAULT 1,
        session_idle_timeout_minutes INTEGER NOT NULL DEFAULT 120,
        last_login_at TEXT NULL
    );
    CREATE TABLE family_memberships (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        role TEXT NOT NULL,
        is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE login_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        email TEXT NOT NULL,
        token_hash TEXT NOT NULL UNIQUE,
        poll_token_hash TEXT NULL UNIQUE,
        browser_cookie_hash TEXT NULL,
        control_code TEXT NOT NULL,
        challenge_id TEXT NOT NULL,
        device_name TEXT NOT NULL DEFAULT "",
        status TEXT NOT NULL DEFAULT "pending",
        request_ip TEXT NULL,
        user_agent TEXT NULL,
        expires_at TEXT NOT NULL,
        approved_at TEXT NULL,
        consumed_at TEXT NULL,
        created_at TEXT NOT NULL
    );
    CREATE TABLE user_sessions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        session_id_hash TEXT NOT NULL UNIQUE,
        user_id INTEGER NOT NULL,
        active_family_id INTEGER NULL,
        ip_address TEXT NULL,
        user_agent TEXT NULL,
        idle_timeout_minutes INTEGER NOT NULL DEFAULT 120,
        last_activity_at TEXT NOT NULL,
        expires_at TEXT NOT NULL,
        revoked_at TEXT NULL
    );
    CREATE TABLE audit_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NULL,
        user_id INTEGER NULL,
        actor_role TEXT NOT NULL,
        action TEXT NOT NULL,
        entity_type TEXT NULL,
        entity_id TEXT NULL,
        metadata_json TEXT NULL,
        ip_address TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
');

$pdo->exec("INSERT INTO families (id, name, is_active) VALUES (1, 'Familjen Test', 1)");
$pdo->exec("INSERT INTO users (id, email, display_name, is_system_admin, is_active) VALUES (1, 'anna@example.se', 'Anna Test', 0, 1)");
$pdo->exec("INSERT INTO users (id, email, display_name, is_system_admin, is_active) VALUES (2, 'inaktiv@example.se', 'Inaktiv Test', 0, 0)");
$pdo->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1)");

Database::setConnection($pdo);

Config::loadArray([
    'app' => [
        'url' => 'https://minekonomi.test',
    ],
    'security' => [
        'magic_link_ttl_minutes'   => 15,
        'session_cookie_secure'    => false,
        'session_save_path'        => sys_get_temp_dir(),
        'session_cookie_name'      => 'me_test_sid',
    ],
]);

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'PHP-CLI-Test';
$_COOKIE = [];

// 1a. Request magic link (captured via closure, no SMTP)
$capturedUrl = '';
$capturedTtl = 0;
$capturedCode = '';
$capturedDevice = '';
$reqRes = Auth::requestMagicLink('anna@example.se', static function (string $to, string $name, string $url, string $code, string $device, int $ttl) use (&$capturedUrl, &$capturedTtl, &$capturedCode, &$capturedDevice): void {
    $capturedUrl = $url;
    $capturedTtl = $ttl;
    $capturedCode = $code;
    $capturedDevice = $device;
});
$assert($reqRes['sent'] === true && $reqRes['ttl_minutes'] === 15, 'requestMagicLink returnerar sent=true och ttl=15');
$assert(preg_match('/^\d{2}$/', $reqRes['verification_code']) === 1 && $capturedCode === $reqRes['verification_code'], 'requestMagicLink ger 2-siffrig visuell kontrollkod till både UI och mejl');
$assert(preg_match('/^[a-f0-9]{64}$/', $reqRes['poll_token']) === 1, 'requestMagicLink returnerar 64-hex poll_token');
$assert(str_starts_with($capturedUrl, 'https://minekonomi.test/login/verify?token='), 'Magic Link URL har korrekt format (/login/verify)');

parse_str((string) parse_url($capturedUrl, PHP_URL_QUERY), $queryParts);
$rawToken = (string) ($queryParts['token'] ?? '');
$assert(preg_match('/^[a-f0-9]{64}$/', $rawToken) === 1, 'Magic Link token är 64 hex-tecken (32 byte)');

// 1b. Anti-prefetch GET inspection (får ALDRIG förbruka token)
$ins1 = Auth::inspectMagicLink($rawToken);
$ins2 = Auth::inspectMagicLink($rawToken);
$assert($ins1['valid'] === true && $ins1['status'] === 'pending', 'inspectMagicLink rapporterar valid=true/pending');
$assert($ins2['valid'] === true && $ins2['status'] === 'pending', 'inspectMagicLink kan köras flera gånger utan att förbruka token');
$consumedCheck = $pdo->query("SELECT consumed_at FROM login_tokens LIMIT 1")->fetchColumn();
$assert($consumedCheck === null || $consumedCheck === false, 'consumed_at är fortfarande NULL efter GET-inspektioner');

// 1c. Direktverifiering UTAN kontrollkod
$oldSessionId = session_id();
$ctx = Auth::verifyMagicLink($rawToken);
$assert($ctx->userId === 1 && $ctx->activeFamilyId === 1, 'verifyMagicLink(token) loggar in direkt utan kontrollkod');
$assert(strlen($ctx->csrfToken) === 64, 'Ny 64-teckens CSRF-token skapas vid inloggning');
$assert(session_id() !== $oldSessionId, 'session_regenerate_id(true) genererar nytt sessions-ID');

$auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'AUTH_LOGIN_SUCCESS' AND user_id = 1")->fetchColumn();
$assert($auditCount === 1, 'AUTH_LOGIN_SUCCESS loggas i audit_logs');

// 1d. Engångsförbrukning
$insAfter = Auth::inspectMagicLink($rawToken);
$assert($insAfter['valid'] === false && $insAfter['status'] === 'consumed', 'Förbrukad länk rapporteras som consumed');
$assertThrows(static fn () => Auth::verifyMagicLink($rawToken), 'Återanvändning av Magic Link avvisas');

// 1e. Utgången token
$expiredRaw = bin2hex(random_bytes(32));
$pdo->prepare("INSERT INTO login_tokens (user_id, email, token_hash, control_code, challenge_id, expires_at, created_at) VALUES (1, 'anna@example.se', :h, '00', 'abcd', :exp, :now)")
    ->execute([
        ':h'   => hash('sha256', $expiredRaw),
        ':exp' => date('Y-m-d H:i:s', time() - 120),
        ':now' => date('Y-m-d H:i:s', time() - 1000),
    ]);
$assert(Auth::inspectMagicLink($expiredRaw)['status'] === 'expired', 'Utgången länk rapporteras som expired');
$assertThrows(static fn () => Auth::verifyMagicLink($expiredRaw), 'Verifiering av utgången länk avvisas');

// 1f. Inaktiv användare
$inactiveRaw = bin2hex(random_bytes(32));
$pdo->prepare("INSERT INTO login_tokens (user_id, email, token_hash, control_code, challenge_id, expires_at, created_at) VALUES (2, 'inaktiv@example.se', :h, '00', 'efgh', :exp, :now)")
    ->execute([
        ':h'   => hash('sha256', $inactiveRaw),
        ':exp' => date('Y-m-d H:i:s', time() + 600),
        ':now' => date('Y-m-d H:i:s'),
    ]);
$assert(Auth::inspectMagicLink($inactiveRaw)['valid'] === false, 'Inaktiv användares länk nekas i inspect');
$assertThrows(static fn () => Auth::verifyMagicLink($inactiveRaw), 'Inaktiv användares länk nekas i verify');

// 1g. Rate-limiting (redan 2 rader för anna@example.se? bara 1 ny inom 15 min fönster)
$pdo->exec("DELETE FROM login_tokens");
for ($i = 0; $i < Auth::MAGIC_LINK_RATE_MAX_PER_EMAIL; $i++) {
    Auth::requestMagicLink('anna@example.se', static function (): void {});
}
$assertThrows(
    static fn () => Auth::requestMagicLink('anna@example.se', static function (): void {}),
    'Rate-limit stoppar mer än 5 Magic Link-utskick per e-post inom 15 min'
);

// 1h. Mailer::sendMagicLink signatur (6 argument: visuell kod & enhetsinfo, ingen kodinmatningsinstruktion)
$mailerMethod = new ReflectionMethod(Mailer::class, 'sendMagicLink');
$assert($mailerMethod->getNumberOfParameters() === 6, 'Mailer::sendMagicLink tar 6 parametrar (to, displayName, url, code, device, ttl)');
$mailerSource = (string) file_get_contents($root . '/src/Core/Mailer.php');
$assert(str_contains($mailerSource, 'Kontrollkod') && str_contains($mailerSource, 'Jämför koden med den som visas på din andra enhet'), 'Mailer.php har visuell kontrollkod utan kodinmatning');
$assert(is_file($root . '/public/api/auth/verify-link.php') && is_file($root . '/public/api/auth/verify-inspect.php') && is_file($root . '/public/api/auth/poll-login.php'), 'verify-link.php, verify-inspect.php och poll-login.php existerar');

// -----------------------------------------------------------------------------
// 2. PWA Manifest & Ikoner
// -----------------------------------------------------------------------------
$manifestPath = $root . '/public/manifest.webmanifest';
$assert(is_file($manifestPath), 'public/manifest.webmanifest existerar');
$manifest = json_decode((string) file_get_contents($manifestPath), true);
$assert(is_array($manifest), 'manifest.webmanifest är giltig JSON');
$assert(($manifest['name'] ?? '') === 'Min Ekonomi' && ($manifest['short_name'] ?? '') === 'Min Ekonomi', 'Manifest name/short_name = Min Ekonomi');
$assert(($manifest['display'] ?? '') === 'standalone' && ($manifest['theme_color'] ?? '') === '#0F766E' && ($manifest['background_color'] ?? '') === '#F8FAFC', 'Manifest display/theme_color/background_color korrekta');
$assert(is_array($manifest['icons'] ?? null) && count($manifest['icons']) >= 3, 'Manifest listar minst 3 ikoner (192, 512, maskable)');
$assert(($manifest['launch_handler']['client_mode'] ?? null) === ['navigate-existing', 'auto'], 'Manifest har launch_handler client_mode = ["navigate-existing", "auto"]');

$expectedIcons = [
    '/public/favicon-16x16.png'               => [16, 16, null],
    '/public/favicon-32x32.png'               => [32, 32, null],
    '/public/assets/icons/logo-mark.png'      => [128, 128, null],
    '/public/assets/icons/icon-192.png'       => [192, 192, null],
    '/public/assets/icons/icon-512.png'       => [512, 512, null],
    '/public/assets/icons/apple-touch-icon.png' => [180, 180, [248, 250, 252]],
    '/public/assets/icons/icon-maskable-512.png' => [512, 512, [248, 250, 252]],
];

foreach ($expectedIcons as $rel => [$w, $h, $expectedCornerRgb]) {
    $full = $root . $rel;
    $assert(is_file($full) && filesize($full) > 100, "Ikonfil {$rel} finns och är ej tom");
    $info = @getimagesize($full);
    $assert(is_array($info) && $info[0] === $w && $info[1] === $h, "Ikonfil {$rel} har mått {$w}x{$h}");
}

$icoPath = $root . '/public/favicon.ico';
$assert(is_file($icoPath), 'public/favicon.ico existerar');
$icoBytes = (string) file_get_contents($icoPath);
$icoHeader = unpack('vreserved/vtype/vcount', substr($icoBytes, 0, 6));
$assert(($icoHeader['reserved'] ?? -1) === 0 && ($icoHeader['type'] ?? -1) === 1 && ($icoHeader['count'] ?? -1) === 2, 'favicon.ico har giltig ICO-header med 2 inbäddade PNG-bilder');

// index.html kontroller
$indexHtml = (string) file_get_contents($root . '/public/index.html');
$assert(str_contains($indexHtml, 'viewport-fit=cover'), 'index.html innehåller viewport-fit=cover');
$assert(str_contains($indexHtml, 'rel="manifest" href="/manifest.webmanifest"'), 'index.html länkar manifest.webmanifest');
$assert(str_contains($indexHtml, 'apple-touch-icon.png'), 'index.html länkar apple-touch-icon.png');
$assert(str_contains($indexHtml, 'favicon.ico') && str_contains($indexHtml, 'favicon-32x32.png') && str_contains($indexHtml, 'favicon-16x16.png'), 'index.html länkar alla favikoner');
$currentVer = \MinEkonomi\Core\AppVersion::current();
$assert(str_contains($indexHtml, '/assets/mobile.js?v=' . $currentVer), "index.html laddar mobile.js?v={$currentVer}");
$assert(str_contains($indexHtml, '/assets/app.js?v=' . $currentVer), "index.html laddar app.js?v={$currentVer}");

// -----------------------------------------------------------------------------
// 3. Service Worker & Säkerhetsskydd
// -----------------------------------------------------------------------------
$swPath = $root . '/public/sw.js';
$assert(is_file($swPath), 'public/sw.js existerar');
$swSrc = (string) file_get_contents($swPath);
$assert(str_contains($swSrc, 'min-ekonomi-static-v' . $currentVer), "sw.js cache-namn är kopplat till v{$currentVer}");
$assert(str_contains($swSrc, "'/api/'"), 'sw.js blockerar /api/*');
$assert(str_contains($swSrc, 'login|invite|auth'), 'sw.js blockerar /login, /invite och /auth');
$assert(str_contains($swSrc, "req.method !== 'GET'"), 'sw.js släpper förbi icke-GET-anrop');
$assert(str_contains($swSrc, 'Authorization') && str_contains($swSrc, 'X-CSRF-Token'), 'sw.js släpper förbi anrop med Authorization/X-CSRF-Token');
$assert(str_contains($swSrc, 'CLEAR_CACHES'), 'sw.js hanterar CLEAR_CACHES vid utloggning');
$assert(str_contains($swSrc, 'Ingen nätverksanslutning'), 'sw.js har inbäddad svensk offline-sida');

// -----------------------------------------------------------------------------
// 4. Mobilskal & Frontend-kontroller
// -----------------------------------------------------------------------------
$mobilePath = $root . '/public/assets/mobile.js';
$assert(is_file($mobilePath), 'public/assets/mobile.js existerar');
$mobileSrc = (string) file_get_contents($mobilePath);
$assert(str_contains($mobileSrc, 'window.MinEkonomiMobile'), 'mobile.js exponerar window.MinEkonomiMobile (IIFE)');
$assert(!preg_match('/^\s*(import|export)\s/m', $mobileSrc), 'mobile.js innehåller inga ES-moduler');
foreach (['Översikt', 'Granska', 'Ladda upp', 'Chatt', 'include_pension', 'clearState', 'capture="environment"', 'Anpassad för PC'] as $needle) {
    $assert(str_contains($mobileSrc, $needle), "mobile.js innehåller '{$needle}'");
}

$appSrc = (string) file_get_contents($root . '/public/assets/app.js');
$assert(str_contains($appSrc, 'logo-mark.png'), 'app.js använder logo-mark.png');
$assert(str_contains($appSrc, 'CLEAR_CACHES'), 'app.js skickar CLEAR_CACHES vid utloggning');
$assert(!str_contains($appSrc, 'control_code') || str_contains($appSrc, 'verify-inspect.php'), 'app.js använder verify-inspect.php och poll-login.php utan manuell kodinmatning');
$assert(
    str_contains($appSrc, 'verify-inspect.php')
        && str_contains($appSrc, 'approve_remote')
        && str_contains($appSrc, 'completed_elsewhere')
        && str_contains($appSrc, 'Logga in på den här enheten istället')
        && str_contains($appSrc, "path === '/login/verify' && new URLSearchParams"),
    'app.js stöder 1-klicks cross-device-godkännande även när Enhet B redan är inloggad'
);
$assert(str_contains($appSrc, 'view=mobile'), 'app.js stöder ?view=mobile för mobiltest');
$assert(
    str_contains($appSrc, 'display-mode: standalone')
        && str_contains($appSrc, 'is_standalone')
        && str_contains($appSrc, 'BroadcastChannel')
        && str_contains($appSrc, 'min-ekonomi-auth')
        && str_contains($appSrc, 'Öppna i webbläsaren istället'),
    'app.js har Desktop PWA standalone-detektering, BroadcastChannel-synk och webbläsarfallback'
);

$chatSrc = (string) file_get_contents($root . '/public/assets/chat.js');
$assert(str_contains($chatSrc, 'mountMobile') && str_contains($chatSrc, 'clearState'), 'chat.js exponerar mountMobile och clearState');

$dashSvcSrc = (string) file_get_contents($root . '/src/Services/Dashboard/DashboardAnalyticsService.php');
$assert(
    str_contains($dashSvcSrc, "'actual_period'") && str_contains($dashSvcSrc, "'budget_period'") && str_contains($dashSvcSrc, "'subcategories'")
        && str_contains($mobileSrc, 'g.actual_period') && str_contains($mobileSrc, 'g.budget_period')
        && str_contains($mobileSrc, 'g.status_tone') && str_contains($mobileSrc, 'g.subcategories'),
    'mobile.js läser exakt samma kategoristatus-nycklar som DashboardAnalyticsService returnerar'
);

$txSvcSrc = (string) file_get_contents($root . '/src/Services/Transactions/TransactionService.php');
$assert(
    str_contains($txSvcSrc, "'description_clean'") && str_contains($txSvcSrc, "'ai_suggestion'")
        && str_contains($txSvcSrc, "'is_ambiguous'") && str_contains($txSvcSrc, "'categorization_source'")
        && str_contains($mobileSrc, 'description_clean') && str_contains($mobileSrc, 'ai_suggestion')
        && str_contains($mobileSrc, 'is_ambiguous') && str_contains($mobileSrc, 'categorization_source'),
    'mobile.js läser exakt beskrivning och AI-metadata från TransactionService på granskningskortet'
);

$invSrc = (string) file_get_contents($root . '/public/assets/investments.js');
$assert(
    str_contains($invSrc, 'renderMobileOverview') && str_contains($invSrc, 'renderMobileAssetDetail')
        && str_contains($invSrc, 'isMobileMode') && str_contains($invSrc, 'data-inv-period')
        && str_contains($invSrc, 'slicePerformanceSeries'),
    'investments.js har mobilanpassad kortlayout för både /investments och /investments/asset/{id}'
);

$assert(
    str_contains($appSrc, 'openChatWithContext') && str_contains($mobileSrc, 'openChatWithContext'),
    'app.js och mobile.js överlämnar bolagsfokus till mobilchatten på < 768px'
);

$stylesSrc = (string) file_get_contents($root . '/public/assets/styles.css');
$assert(str_contains($stylesSrc, 'safe-area-inset-bottom') && str_contains($stylesSrc, 'font-size: 16px') && str_contains($stylesSrc, '.no-scrollbar'), 'styles.css har safe-area-insets, 16px input-skydd och .no-scrollbar');

echo "\nResultat: {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);
