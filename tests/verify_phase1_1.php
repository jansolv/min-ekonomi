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
require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\AppVersion;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\CryptoService;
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

echo "\nResultat: {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);
