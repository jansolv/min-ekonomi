#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifieringsskript för Fas 1.1 (Core: Config, CryptoService, PiiScrubber, DecimalMath, TenantContext).
 * Körs via CLI: php tests/verify_phase1_1.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

define('MIN_EKONOMI_SKIP_ENV_LOAD', true);
ob_start();
require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\AppVersion;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;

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

// -----------------------------------------------------------------------------
// 1. Config
// -----------------------------------------------------------------------------
$keyV1 = 'base64:' . base64_encode(random_bytes(32));
$keyV2 = 'base64:' . base64_encode(random_bytes(32));
$bidxKey = 'base64:' . base64_encode(random_bytes(32));
$hexFallbackKey = bin2hex(random_bytes(32));

Config::loadArray([
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS'          => [
            'v1' => $keyV1,
        ],
        'APP_BIDX_KEY' => $bidxKey,
    ],
]);

$assert(Config::get('security.APP_ENC_ACTIVE_KEY_ID') === 'v1', 'Config punktnoterad hämtning');
$assert(Config::get('security.missing_key', 'fallback') === 'fallback', 'Config defaultvärde');
$assert(preg_match('/^\d+\.\d+\.\d+$/', AppVersion::current()) === 1, 'AppVersion läser giltig SemVer från VERSION');
$assert(AppVersion::current(__DIR__ . '/nonexistent_version_file') === AppVersion::FALLBACK, 'AppVersion fallback till 0.0.0-dev vid saknad fil');

// -----------------------------------------------------------------------------
// 2. CryptoService (base64 + hex fallback, AES-256-GCM, HKDF/AAD tenant-isolering, Blind Index, maskning)
// -----------------------------------------------------------------------------
$crypto = new CryptoService();

$assert(strlen(CryptoService::decodeKey($keyV1, 'v1')) === 32, 'CryptoService avkodar 32-bytes base64-nyckel');
$assert(strlen(CryptoService::decodeKey($hexFallbackKey, 'hex')) === 32, 'CryptoService stöder 64-teckens hex som fallback');

$assertThrows(
    static fn () => CryptoService::decodeKey('base64:' . base64_encode('too-short'), 'short'),
    'CryptoService avvisar base64-nyckel med fel byte-längd'
);
$assertThrows(
    static fn () => CryptoService::decodeKey('base64:!!!ej-base64!!!', 'bad'),
    'CryptoService avvisar ogiltig base64 (strikt validering)'
);

$accountPlain = '9159-123.456-4';
$enc1 = $crypto->encryptAccountNumber(1, $accountPlain);
$enc2 = $crypto->encryptAccountNumber(1, $accountPlain);

$assert(str_starts_with($enc1, 'v1:'), 'Chiffertext börjar med aktivt nyckel-ID (v1:)');
$assert($enc1 !== $enc2, 'Slumpmässig IV ger unik chiffertext vid varje kryptering');
$assert($crypto->decryptAccountNumber(1, $enc1) === $accountPlain, 'Dekryptering återger exakt klartext för rätt family_id');

// Tenant-isolering via HKDF + AAD
$assertThrows(
    static fn () => $crypto->decryptAccountNumber(2, $enc1),
    'Tenant-isolering: family_id=2 kan INTE dekryptera data krypterad för family_id=1'
);

// Manipulationsskydd (GCM autentiseringstag)
$tampered = substr($enc1, 0, -2) . (substr($enc1, -2, 1) === 'A' ? 'B' : 'A') . substr($enc1, -1);
$assertThrows(
    static fn () => $crypto->decryptAccountNumber(1, $tampered),
    'GCM-tag avvisar manipulerad chiffertext'
);

// Nyckelrotation (v1 -> v2)
$cryptoRotated = new CryptoService('v2', ['v1' => $keyV1, 'v2' => $keyV2], $bidxKey);
$encV2 = $cryptoRotated->encryptAccountNumber(1, $accountPlain);
$assert(str_starts_with($encV2, 'v2:'), 'Nyckelrotation: ny chiffertext märks med v2:');
$assert($cryptoRotated->decryptAccountNumber(1, $enc1) === $accountPlain, 'Nyckelrotation: äldre v1-data kan fortfarande dekrypteras');
$assert($cryptoRotated->decryptAccountNumber(1, $encV2) === $accountPlain, 'Nyckelrotation: ny v2-data dekrypteras korrekt');

// Blind Index
$bidxA = $crypto->computeBlindIndex(1, 'Skandiabanken', '9159-123.456-4');
$bidxB = $crypto->computeBlindIndex(1, 'SKANDIABANKEN', '9159 123 456 4');
$bidxOtherTenant = $crypto->computeBlindIndex(2, 'Skandiabanken', '9159-123.456-4');
$bidxOtherInst = $crypto->computeBlindIndex(1, 'Avanza', '9159-123.456-4');

$assert(strlen($bidxA) === 64 && ctype_xdigit($bidxA), 'Blind Index är 64 tecken HMAC-SHA256 hex');
$assert($bidxA === $bidxB, 'Blind Index matchar oavsett formatering och skiftläge på bank');
$assert($bidxA !== $bidxOtherTenant, 'Blind Index är tenant-isolerat mellan olika family_id');
$assert($bidxA !== $bidxOtherInst, 'Blind Index skiljer på olika institutioner');

// Maskning
$assert($crypto->maskAccountNumber('9159-123.456-4', 1) === '****-4', 'Maskning med 1 slutsiffra ger ****-4');
$assert($crypto->maskAccountNumber('12348912', 4) === '****-8912', 'Maskning med 4 slutsiffror ger ****-8912');

// -----------------------------------------------------------------------------
// 3. PiiScrubber
// -----------------------------------------------------------------------------
$rawText = 'Köp 2026-12-04 belopp -544,13 kr från konto 9159-123.456-4 kort 4539 1234 5678 9012 IBAN SE45 5000 0000 0583 9825 7466';
$scrubbedText = PiiScrubber::scrubString($rawText);

$assert(str_contains($scrubbedText, '2026-12-04'), 'PiiScrubber bevarar ISO-datum');
$assert(str_contains($scrubbedText, '-544,13 kr'), 'PiiScrubber bevarar belopp');
$assert(!str_contains($scrubbedText, '9159-123.456-4'), 'PiiScrubber maskerar svenskt kontonummer');
$assert(!str_contains($scrubbedText, '4539 1234 5678 9012'), 'PiiScrubber maskerar kortnummer');
$assert(!str_contains($scrubbedText, 'SE45 5000 0000 0583 9825 7466'), 'PiiScrubber maskerar IBAN');

$scrubbedArr = PiiScrubber::scrubArray([
    'account_id'            => 12,
    'account_number'        => '9159-123.456-4',
    'account_number_masked' => '****-4',
    'description'           => 'Överföring till 8327-9,904 123 456-7',
]);

$assert($scrubbedArr['account_id'] === 12, 'PiiScrubber bevarar säkra ID-fält');
$assert($scrubbedArr['account_number'] === '[MASKERAT]', 'PiiScrubber maskerar känsligt nyckelnamn (account_number)');
$assert($scrubbedArr['account_number_masked'] === '****-4', 'PiiScrubber bevarar redan maskat suffix');
$assert(!str_contains((string) $scrubbedArr['description'], '8327-9'), 'PiiScrubber maskerar kontonummer i fritext i array');

// -----------------------------------------------------------------------------
// 4. DecimalMath (Zero AI Math)
// -----------------------------------------------------------------------------
$assert(DecimalMath::add('0.1', '0.2') === '0.30', 'DecimalMath::add undviker flyttalsfel (0.1 + 0.2 = 0.30)');
$assert(DecimalMath::sub('1000,50', '−250,25') === '1250.75', 'DecimalMath::sub hanterar svensk formatering och äkta minustecken');
$assert(DecimalMath::mul('12.345', '2', 2) === '24.69', 'DecimalMath::mul avrundar half-away-from-zero');
$assert(DecimalMath::div('100', '3', 4) === '33.3333', 'DecimalMath::div ger exakt 4 decimaler');
$assert(DecimalMath::sum(['1 200,50', '300,25', '-500,75']) === '1000.00', 'DecimalMath::sum summerar exakt');
$assert(DecimalMath::percent('15', '200', 1) === '7.5', 'DecimalMath::percent beräknar 7.5 %');
$assert(DecimalMath::formatSek(-14857, 0) === "\u{2212}14\u{00A0}857 kr", 'DecimalMath::formatSek använder äkta minustecken och hårt mellanslag');
$assert(DecimalMath::formatSek('1276.00', 2) === "1\u{00A0}276,00 kr", 'DecimalMath::formatSek med 2 decimaler');

$assertThrows(
    static fn () => DecimalMath::div('10', '0'),
    'DecimalMath::div kastar undantag vid division med noll'
);

// -----------------------------------------------------------------------------
// 5. TenantContext
// -----------------------------------------------------------------------------
$sysCtx = new TenantContext(1, 'admin@example.se', 'Admin', true, null, null, null, 120, 'csrf123');
$assertThrows(
    static fn () => $sysCtx->requireFamilyId(),
    'TenantContext::requireFamilyId kastar undantag om ingen familj finns i sessionen'
);
$famCtx = new TenantContext(2, 'fam@example.se', 'Anna', false, 7, 'Familjen Test', TenantContext::ROLE_FAMILY_ADMIN, 60, 'csrf456');
$assert($famCtx->requireFamilyId() === 7 && $famCtx->isFamilyAdmin(), 'TenantContext returnerar verifierat family_id och roll');

// -----------------------------------------------------------------------------
// 6. Min Lista 3-stegs Magic Link (visuell 2-siffrig kod, polling & ingen kodinmatning)
// -----------------------------------------------------------------------------
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('
    CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, display_name TEXT NOT NULL, is_system_admin INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1, session_idle_timeout_minutes INTEGER NOT NULL DEFAULT 120, last_login_at TEXT NULL);
    CREATE TABLE family_memberships (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1);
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
        requested_from_pwa INTEGER NOT NULL DEFAULT 0,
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
$pdo->exec("INSERT INTO users (id, email, display_name, is_system_admin, is_active) VALUES (1, 'janne@example.se', 'Janne Test', 0, 1)");
$pdo->exec("INSERT INTO users (id, email, display_name, is_system_admin, is_active) VALUES (2, 'erik@example.se', 'Erik Test', 0, 1)");
$pdo->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1)");
$pdo->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 2, 'FAMILY_MEMBER', 1)");
Database::setConnection($pdo);
Config::loadArray([
    'app' => ['url' => 'https://minekonomi.test'],
    'security' => [
        'magic_link_ttl_minutes' => 15,
        'session_cookie_secure'  => false,
        'session_save_path'      => sys_get_temp_dir(),
        'session_cookie_name'    => 'me_phase1_1_sid',
    ],
]);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Edg/131.0';
$_COOKIE = [];

// 6a. Begär länk -> visuell 2-siffrig kod, poll_token, device_name & mejlinnehåll
$mailCapture = [];
$req1 = Auth::requestMagicLink('janne@example.se', static function (string $to, string $name, string $url, string $code, string $dev, int $ttl) use (&$mailCapture): void {
    $mailCapture = compact('to', 'name', 'url', 'code', 'dev', 'ttl');
});
$assert(preg_match('/^\d{2}$/', $req1['verification_code']) === 1, 'requestMagicLink returnerar 2-siffrig visuell kontrollkod');
$assert(preg_match('/^[a-f0-9]{64}$/', $req1['poll_token']) === 1, 'requestMagicLink returnerar 64-hex poll_token');
$assert($req1['device_name'] === 'Edge på Windows', 'parseDeviceName identifierar Edge på Windows');
$assert(str_starts_with($mailCapture['url'] ?? '', 'https://minekonomi.test/login/verify?token='), 'Mejllänken pekar på /login/verify?token=...');
$assert(($mailCapture['code'] ?? '') === $req1['verification_code'], 'Mejlet får samma 2-siffriga visuella kontrollkod');
$assert(($mailCapture['dev'] ?? '') === 'Edge på Windows', 'Mejlet får begärande enhetsnamn');

parse_str((string) parse_url((string) $mailCapture['url'], PHP_URL_QUERY), $q1);
$tok1 = (string) ($q1['token'] ?? '');
$ins1 = Auth::inspectMagicLink($tok1);
$assert($ins1['valid'] === true && $ins1['status'] === 'pending' && $ins1['verification_code'] === $req1['verification_code'] && $ins1['device_name'] === 'Edge på Windows', 'inspectMagicLink läser status/kod/enhet utan att förbruka token');
$assert(Auth::pollMagicLinkLogin($req1['poll_token'])['status'] === 'pending', 'Polling svarar pending före godkännande');

// 6b. Direktinloggning utan kodinmatning + delad cookie-burk (Desktop PWA) & cross-device-isolering
$ctxDirect = Auth::verifyMagicLink($tok1);
$assert($ctxDirect->userId === 1 && $ctxDirect->activeFamilyId === 1, 'verifyMagicLink(token) loggar in direkt utan manuell kodinmatning');

// Delad cookie-burk: samma webbläsarsession (user_id = 1) får authenticated istället för consumed
$pollShared = Auth::pollMagicLinkLogin($req1['poll_token']);
$assert(
    $pollShared['status'] === 'authenticated'
        && ($pollShared['user']['user_id'] ?? 0) === 1
        && strlen((string) ($pollShared['csrf_token'] ?? '')) === 64,
    'Delad cookie-burk: pollMagicLinkLogin returnerar authenticated när samma användare redan har aktiv session'
);

// Helt annan oautentiserad enhet/session efter direktinloggning (approved_at IS NULL) -> completed_elsewhere
Auth::logout($ctxDirect);
$pollOtherDevice = Auth::pollMagicLinkLogin($req1['poll_token']);
$assert($pollOtherDevice['status'] === 'completed_elsewhere', 'Cross-device: oautentiserad polling efter direktinloggning returnerar completed_elsewhere');

// Annan inloggad användare (user_id = 2) får ALDRIG user_id = 1:s session via poll
Auth::establishSessionForUser([
    'user_id'                      => 2,
    'email'                        => 'erik@example.se',
    'display_name'                 => 'Erik Test',
    'is_system_admin'              => 0,
    'session_idle_timeout_minutes' => 120,
]);
$assert(Auth::pollMagicLinkLogin($req1['poll_token'])['status'] === 'completed_elsewhere', 'Annan användares aktiva session matchar inte poll_token (strikt user_id-kontroll)');
Auth::logout();
$assertThrows(static fn () => Auth::verifyMagicLink($tok1), 'Återanvändning av förbrukad token nekas');

// 6c. Cross-Device: PC begär -> Mobil (utan initiator-cookie) godkänner -> PC pollar -> authenticated & atomisk engångsförbrukning
$pdo->exec('DELETE FROM login_tokens');
$_COOKIE = [];
$mailCapture2 = [];
$req2 = Auth::requestMagicLink('janne@example.se', static function (string $to, string $name, string $url, string $code, string $dev, int $ttl) use (&$mailCapture2): void {
    $mailCapture2 = compact('to', 'name', 'url', 'code', 'dev', 'ttl');
});
parse_str((string) parse_url((string) $mailCapture2['url'], PHP_URL_QUERY), $q2);
$tok2 = (string) ($q2['token'] ?? '');

// Sätt känd initiator-cookie på PC (Enhet A)
$pcCookie = 'browser:' . bin2hex(random_bytes(32));
$pdo->prepare('UPDATE login_tokens SET browser_cookie_hash = :ch WHERE token_hash = :th')
    ->execute([':ch' => hash('sha256', $pcCookie), ':th' => hash('sha256', $tok2)]);

// Enhet A (samma vanliga webbläsare): matchande initiator-cookie -> requires_approval = false
$_COOKIE[Auth::LOGIN_CTX_COOKIE] = $pcCookie;
$insSameBrowser = Auth::inspectMagicLink($tok2, false);
$assert(
    $insSameBrowser['valid'] === true
        && $insSameBrowser['requires_approval'] === false
        && $insSameBrowser['same_browser'] === true,
    'Samma vanliga webbläsare med matchande initiator-cookie får requires_approval=false'
);

// Enhet B (mobilen): saknar initiator-cookie -> requires_approval = true, länkskanner förbrukar aldrig
$_COOKIE = [];
$insMobile = Auth::inspectMagicLink($tok2, false);
$insMobile2 = Auth::inspectMagicLink($tok2, false);
$assert(
    $insMobile['valid'] === true
        && $insMobile['requires_approval'] === true
        && $insMobile['same_browser'] === false
        && $insMobile['request_device_label'] === 'Edge på Windows'
        && $insMobile['control_code'] === $req2['verification_code']
        && $insMobile2['status'] === 'pending',
    'Cross-device: mobil utan initiator-cookie får requires_approval=true med enhetsnamn och kod utan att förbruka token'
);

$approveRes = Auth::approveMagicLink($tok2);
$assert($approveRes['status'] === 'approved' && $approveRes['mode'] === 'approve_remote', 'approveMagicLink godkänner länk (mode=approve_remote) utan att starta session på mobilen');
$assert(Auth::currentContext() === null, 'approveMagicLink skapar aldrig PHP-session på Enhet B (mobilen)');

// Säkerhet: fel initiator-cookie avvisas vid polling
$_COOKIE[Auth::LOGIN_CTX_COOKIE] = 'browser:' . bin2hex(random_bytes(32));
$assertThrows(static fn () => Auth::pollMagicLinkLogin($req2['poll_token']), 'pollMagicLinkLogin nekar felaktig initiator-cookie (401)');

// PC (Enhet A) pollar med rätt initiator-cookie -> authenticated
$_COOKIE[Auth::LOGIN_CTX_COOKIE] = $pcCookie;
$pollAuth = Auth::pollMagicLinkLogin($req2['poll_token']);
$assert($pollAuth['status'] === 'authenticated' && ($pollAuth['user']['user_id'] ?? 0) === 1 && strlen((string) ($pollAuth['csrf_token'] ?? '')) === 64, 'pollMagicLinkLogin startar aktiv session på Enhet A efter godkännande');
Auth::logout();
$_COOKIE = [];
$assert(Auth::pollMagicLinkLogin($req2['poll_token'])['status'] === 'consumed', 'Samma poll_token kan inte logga in två gånger från annan session');

// 6d. Desktop PWA (isStandalone = true) öppnad i vanlig webbläsarflik (viewerIsStandalone = false)
$pdo->exec('DELETE FROM login_tokens');
$mailCapturePwa = [];
$reqPwa = Auth::requestMagicLink('janne@example.se', static function (string $to, string $name, string $url, string $code, string $dev, int $ttl) use (&$mailCapturePwa): void {
    $mailCapturePwa = compact('to', 'name', 'url', 'code', 'dev', 'ttl');
}, true);
$assert(
    $reqPwa['requested_from_pwa'] === true && $reqPwa['request_device_label'] === 'Min Ekonomi-appen på Windows',
    'requestMagicLink(isStandalone=true) märker begäran med requested_from_pwa och Min Ekonomi-appen på Windows'
);
parse_str((string) parse_url((string) $mailCapturePwa['url'], PHP_URL_QUERY), $qPwa);
$tokPwa = (string) ($qPwa['token'] ?? '');

// Simulera delad cookie-burk på datorn (samma browser_cookie_hash i Edge/Chrome PWA och vanlig flik)
$sharedPwaCookie = 'pwa:' . bin2hex(random_bytes(32));
$pdo->prepare('UPDATE login_tokens SET browser_cookie_hash = :ch WHERE token_hash = :th')
    ->execute([':ch' => hash('sha256', $sharedPwaCookie), ':th' => hash('sha256', $tokPwa)]);
$_COOKIE[Auth::LOGIN_CTX_COOKIE] = $sharedPwaCookie;

$insBrowserTab = Auth::inspectMagicLink($tokPwa, false);
$assert(
    $insBrowserTab['valid'] === true
        && $insBrowserTab['requested_from_pwa'] === true
        && $insBrowserTab['requires_approval'] === true
        && ($insBrowserTab['same_browser_cookie'] ?? false) === true
        && $insBrowserTab['same_browser'] === false,
    'Desktop PWA-länk öppnad i vanlig webbläsarflik kräver 1-klicks godkännande (requires_approval=true trots delad cookie)'
);

$insInsidePwa = Auth::inspectMagicLink($tokPwa, true);
$assert(
    $insInsidePwa['valid'] === true
        && $insInsidePwa['requested_from_pwa'] === true
        && $insInsidePwa['requires_approval'] === false
        && $insInsidePwa['same_browser'] === true,
    'Desktop PWA-länk öppnad inne i PWA-appen får same_browser=true för direktinloggning'
);

$approvePwa = Auth::approveMagicLink($tokPwa);
$assert($approvePwa['status'] === 'approved', 'Vanlig webbläsarflik kan godkänna Desktop PWA-inloggning');
$pollPwa = Auth::pollMagicLinkLogin($reqPwa['poll_token']);
$assert($pollPwa['status'] === 'authenticated' && ($pollPwa['user']['user_id'] ?? 0) === 1, 'Pollande Desktop PWA-fönster loggas in automatiskt efter godkännande');
Auth::logout();
$_COOKIE = [];

// 6e. Ogiltig poll_token & utgången token nekas
$assertThrows(static fn () => Auth::pollMagicLinkLogin('invalid'), 'Ogiltig poll_token nekas');
$expiredTok = bin2hex(random_bytes(32));
$expiredPoll = bin2hex(random_bytes(32));
$pdo->prepare("INSERT INTO login_tokens (user_id, email, token_hash, poll_token_hash, browser_cookie_hash, control_code, challenge_id, device_name, status, expires_at, created_at) VALUES (1, 'janne@example.se', :th, :ph, :ch, '42', 'cid_exp', 'Safari på iPhone', 'pending', :exp, :now)")
    ->execute([
        ':th'  => hash('sha256', $expiredTok),
        ':ph'  => hash('sha256', $expiredPoll),
        ':ch'  => hash('sha256', 'ctx'),
        ':exp' => date('Y-m-d H:i:s', time() - 60),
        ':now' => date('Y-m-d H:i:s', time() - 1000),
    ]);
$assert(Auth::inspectMagicLink($expiredTok)['status'] === 'expired', 'inspectMagicLink markerar utgången token som expired');
$assert(Auth::pollMagicLinkLogin($expiredPoll)['status'] === 'expired', 'pollMagicLinkLogin returnerar expired för utgången token');
$assertThrows(static fn () => Auth::verifyMagicLink($expiredTok), 'verifyMagicLink nekar utgången token');

echo "\nResultat: {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);
