<?php

declare(strict_types=1);

namespace MinEkonomi\Core;

use InvalidArgumentException;
use RuntimeException;

/**
 * Applikationskryptering (AES-256-GCM med per-tenant HKDF + AAD) samt HMAC-SHA256 Blind Index.
 *
 * Nyckelformat i config/.env.php:
 * - security.APP_ENC_ACTIVE_KEY_ID = 'v1'
 * - security.APP_ENC_KEYS = ['v1' => 'base64:<32-bytes-base64>']
 * - security.APP_BIDX_KEY = 'base64:<32-bytes-base64>'
 * (Stöder även 64-teckens hex som fallback.)
 */
final class CryptoService
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;
    private const KEY_LENGTH = 32;

    private string $activeKeyId;

    /** @var array<string, string> Nyckel-ID => rå 32-bytes nyckel */
    private array $encKeys = [];

    private string $bidxKey;

    /**
     * @param array<string, string>|null $encKeys
     */
    public function __construct(
        ?string $activeKeyId = null,
        ?array $encKeys = null,
        ?string $bidxKey = null
    ) {
        if (!extension_loaded('openssl')) {
            throw new RuntimeException('PHP-tillägget openssl krävs för CryptoService.');
        }

        $resolvedActiveId = $activeKeyId ?? (string) Config::require('security.APP_ENC_ACTIVE_KEY_ID');
        $resolvedEncKeys = $encKeys ?? Config::require('security.APP_ENC_KEYS');
        $resolvedBidxKey = $bidxKey ?? (string) Config::require('security.APP_BIDX_KEY');

        if (!is_array($resolvedEncKeys) || $resolvedEncKeys === []) {
            throw new RuntimeException('security.APP_ENC_KEYS måste vara en icke-tom array.');
        }

        if (!preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $resolvedActiveId)) {
            throw new RuntimeException('security.APP_ENC_ACTIVE_KEY_ID har ogiltigt format.');
        }

        foreach ($resolvedEncKeys as $keyId => $rawKey) {
            $idStr = (string) $keyId;
            if (!preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $idStr)) {
                throw new RuntimeException('Ogiltigt nyckel-ID i security.APP_ENC_KEYS.');
            }
            if (!is_string($rawKey)) {
                throw new RuntimeException(sprintf('Krypteringsnyckel "%s" måste vara en sträng.', $idStr));
            }
            $this->encKeys[$idStr] = self::decodeKey($rawKey, 'APP_ENC_KEYS[' . $idStr . ']');
        }

        if (!isset($this->encKeys[$resolvedActiveId])) {
            throw new RuntimeException(sprintf(
                'Aktivt nyckel-ID "%s" saknas i security.APP_ENC_KEYS.',
                $resolvedActiveId
            ));
        }

        $this->activeKeyId = $resolvedActiveId;
        $this->bidxKey = self::decodeKey($resolvedBidxKey, 'APP_BIDX_KEY');
    }

    /**
     * Avkodar en 256-bitars (32 bytes) nyckel från 'base64:<...>' med strikt validering,
     * eller 64-teckens hex som fallback.
     */
    public static function decodeKey(string $rawKey, string $label = 'key'): string
    {
        $trimmed = trim($rawKey);

        if (str_starts_with($trimmed, 'base64:')) {
            $encoded = substr($trimmed, 7);
            $decoded = base64_decode($encoded, true);
            if ($decoded === false) {
                throw new RuntimeException(sprintf('Ogiltig base64-kodning för %s.', $label));
            }
            if (strlen($decoded) !== self::KEY_LENGTH) {
                throw new RuntimeException(sprintf(
                    '%s måste vara exakt 32 bytes (256 bitar) efter base64-avkodning.',
                    $label
                ));
            }
            return $decoded;
        }

        // Fallback: 64-teckens hex (32 bytes)
        if (preg_match('/^[0-9a-fA-F]{64}$/', $trimmed) === 1) {
            $decoded = hex2bin($trimmed);
            if ($decoded !== false && strlen($decoded) === self::KEY_LENGTH) {
                return $decoded;
            }
        }

        throw new RuntimeException(sprintf(
            '%s måste anges som "base64:<32-bytes-base64>" (eller 64-teckens hex).',
            $label
        ));
    }

    /**
     * Krypterar ett känsligt värde (t.ex. bankkonto-, clearing-, kort- eller lånenummer)
     * bundet kryptografiskt till rätt family_id via HKDF + AAD.
     *
     * Lagringsformat: <key_id>:<base64(iv || tag || ciphertext)>
     */
    public function encryptAccountNumber(int $familyId, string $plaintext): string
    {
        $this->assertValidFamilyId($familyId);

        $masterKey = $this->encKeys[$this->activeKeyId];
        $tenantKey = $this->deriveTenantKey($masterKey, $familyId);
        $iv = random_bytes(self::IV_LENGTH);
        $aad = $this->buildAad($familyId);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $tenantKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
            self::TAG_LENGTH
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new RuntimeException('AES-256-GCM kryptering misslyckades.');
        }

        return $this->activeKeyId . ':' . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Dekrypterar ett lagrat värde i formatet <key_id>:<base64(iv || tag || ciphertext)>.
     * Misslyckas om family_id, nyckel eller autentiseringstag inte stämmer.
     */
    public function decryptAccountNumber(int $familyId, string $storedCiphertext): string
    {
        $this->assertValidFamilyId($familyId);

        $colonPos = strpos($storedCiphertext, ':');
        if ($colonPos === false || $colonPos === 0) {
            throw new RuntimeException('Ogiltigt chiffertextformat (nyckel-ID saknas).');
        }

        $keyId = substr($storedCiphertext, 0, $colonPos);
        $encodedPayload = substr($storedCiphertext, $colonPos + 1);

        if (!isset($this->encKeys[$keyId])) {
            throw new RuntimeException(sprintf('Okänt krypteringsnyckel-ID: %s.', $keyId));
        }

        $payload = base64_decode($encodedPayload, true);
        if ($payload === false || strlen($payload) < self::IV_LENGTH + self::TAG_LENGTH) {
            throw new RuntimeException('Ogiltig chiffertextpayload.');
        }

        $iv = substr($payload, 0, self::IV_LENGTH);
        $tag = substr($payload, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($payload, self::IV_LENGTH + self::TAG_LENGTH);

        $tenantKey = $this->deriveTenantKey($this->encKeys[$keyId], $familyId);
        $aad = $this->buildAad($familyId);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $tenantKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad
        );

        if ($plaintext === false) {
            throw new RuntimeException('Dekryptering misslyckades (felaktig tenant, nyckel eller skadad data).');
        }

        return $plaintext;
    }

    /**
     * Normaliserar ett kontonummer till enbart siffror (tar bort mellanslag, bindestreck, punkter m.m.).
     */
    public function normalizeAccountNumber(string $rawAccountNumber): string
    {
        $digits = preg_replace('/\D+/', '', $rawAccountNumber) ?? '';
        if ($digits === '') {
            throw new InvalidArgumentException('Kontonummer saknar siffror efter normalisering.');
        }
        return $digits;
    }

    /**
     * Avgör om en rå kontoidentifierare är rent numerisk (innehåller siffror och inga bokstäver).
     */
    public function isNumericAccountIdentifier(string $rawAccountIdentifier): bool
    {
        $trimmed = trim($rawAccountIdentifier);
        if ($trimmed === '') {
            return false;
        }
        return preg_match('/\d/', $trimmed) === 1 && preg_match('/\p{L}/u', $trimmed) !== 1;
    }

    /**
     * Beräknar deterministiskt, källoberoende HMAC-SHA256 Blind Index för kontonummer
     * eller textbaserade kontonamn (t.ex. "Barnspar ISK").
     *
     * Fullt bakåtkompatibel med befintliga Skandiabanken- och Avanza-hashar.
     */
    public function buildSourceAccountBlindIndex(int $familyId, string $sourceKey, string $rawIdentifier): string
    {
        $this->assertValidFamilyId($familyId);

        $sourceTrimmed = trim($sourceKey);
        if ($sourceTrimmed === '') {
            throw new InvalidArgumentException('Källnamn (sourceKey) får inte vara tomt.');
        }

        $trimmed = trim($rawIdentifier);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Kontoidentifierare får inte vara tom.');
        }

        if ($this->isNumericAccountIdentifier($trimmed)) {
            return $this->computeBlindIndex($familyId, $sourceTrimmed, $trimmed);
        }

        $collapsed = preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;
        $normalizedAlias = mb_strtolower($collapsed, 'UTF-8');

        // Bevara exakt format för befintliga Avanza textalias
        if (strcasecmp($sourceTrimmed, 'Avanza') === 0) {
            $message = sprintf('%d:Avanza:alias:%s', $familyId, $normalizedAlias);
        } else {
            $message = sprintf('%d:%s:alias:%s', $familyId, strtoupper($sourceTrimmed), $normalizedAlias);
        }

        return hash_hmac('sha256', $message, $this->bidxKey);
    }

    /**
     * Beräknar deterministiskt HMAC-SHA256 Blind Index för Avanza-kontoidentifierare,
     * med stöd för både numeriska kontonummer ("6328575") och textbaserade kontonamn ("Bilspar").
     */
    public function buildAvanzaAccountBlindIndex(int $familyId, string $rawAccountIdentifier): string
    {
        return $this->buildSourceAccountBlindIndex($familyId, 'Avanza', $rawAccountIdentifier);
    }

    /**
     * Formaterar säker UI-etikett för valfri kontoidentifierare ("****8575", "****-4" eller "Barnspar ISK").
     */
    public function formatAccountIdentifierLabel(string $rawIdentifier): string
    {
        $trimmed = trim($rawIdentifier);
        if ($trimmed === '') {
            return 'Okänt konto';
        }

        if ($this->isNumericAccountIdentifier($trimmed)) {
            $digits = $this->normalizeAccountNumber($trimmed);
            if (strlen($digits) <= 4) {
                return '****-' . substr($digits, -1);
            }
            return '****' . substr($digits, -4);
        }

        $collapsed = preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;
        return mb_substr($collapsed, 0, 80, 'UTF-8');
    }

    /**
     * Formaterar säker UI-etikett för en Avanza-kontoidentifierare ("****8575" eller "Bilspar").
     */
    public function formatAvanzaAccountLabel(string $rawAccountIdentifier): string
    {
        return $this->formatAccountIdentifierLabel($rawAccountIdentifier);
    }

    /**
     * Krypterar en godtycklig textsträng (t.ex. chattmeddelanden) med AES-256-GCM + HKDF + AAD
     * bunden till både family_id och syfte.
     */
    public function encryptString(int $familyId, string $plaintext, string $purpose = 'chat_message'): string
    {
        $this->assertValidFamilyId($familyId);

        $masterKey = $this->encKeys[$this->activeKeyId];
        $tenantKey = $this->deriveTenantKey($masterKey, $familyId);
        $iv = random_bytes(self::IV_LENGTH);
        $aad = sprintf('family:%d:%s', $familyId, $purpose);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $tenantKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
            self::TAG_LENGTH
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new RuntimeException('AES-256-GCM strängkryptering misslyckades.');
        }

        return $this->activeKeyId . ':' . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Dekrypterar en lagrad AES-256-GCM sträng bunden till family_id och syfte.
     */
    public function decryptString(int $familyId, string $storedCiphertext, string $purpose = 'chat_message'): string
    {
        $this->assertValidFamilyId($familyId);

        $colonPos = strpos($storedCiphertext, ':');
        if ($colonPos === false || $colonPos === 0) {
            throw new RuntimeException('Ogiltigt chiffertextformat för krypterad sträng.');
        }

        $keyId = substr($storedCiphertext, 0, $colonPos);
        $encodedPayload = substr($storedCiphertext, $colonPos + 1);

        if (!isset($this->encKeys[$keyId])) {
            throw new RuntimeException(sprintf('Okänt krypteringsnyckel-ID: %s.', $keyId));
        }

        $payload = base64_decode($encodedPayload, true);
        if ($payload === false || strlen($payload) < self::IV_LENGTH + self::TAG_LENGTH) {
            throw new RuntimeException('Ogiltig krypterad strängpayload.');
        }

        $iv = substr($payload, 0, self::IV_LENGTH);
        $tag = substr($payload, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($payload, self::IV_LENGTH + self::TAG_LENGTH);

        $tenantKey = $this->deriveTenantKey($this->encKeys[$keyId], $familyId);
        $aad = sprintf('family:%d:%s', $familyId, $purpose);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $tenantKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad
        );

        if ($plaintext === false) {
            throw new RuntimeException('Kunde inte dekryptera sträng (fel tenant eller skadad data).');
        }

        return $plaintext;
    }

    /**
     * Krypterar en strukturerad JSON-payload (t.ex. pausad import-staging) med AES-256-GCM + HKDF + AAD
     * bunden till både family_id och syfte.
     *
     * @param array<mixed> $payload
     */
    public function encryptJsonPayload(int $familyId, array $payload, string $purpose = 'import_staging'): string
    {
        $this->assertValidFamilyId($familyId);

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Kunde inte JSON-koda payload för kryptering.');
        }

        $masterKey = $this->encKeys[$this->activeKeyId];
        $tenantKey = $this->deriveTenantKey($masterKey, $familyId);
        $iv = random_bytes(self::IV_LENGTH);
        $aad = sprintf('family:%d:%s', $familyId, $purpose);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $json,
            self::CIPHER,
            $tenantKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
            self::TAG_LENGTH
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new RuntimeException('AES-256-GCM payload-kryptering misslyckades.');
        }

        return $this->activeKeyId . ':' . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Dekrypterar en lagrad AES-256-GCM JSON-payload och returnerar avkodad array.
     *
     * @return array<mixed>
     */
    public function decryptJsonPayload(int $familyId, string $storedCiphertext, string $purpose = 'import_staging'): array
    {
        $this->assertValidFamilyId($familyId);

        $colonPos = strpos($storedCiphertext, ':');
        if ($colonPos === false || $colonPos === 0) {
            throw new RuntimeException('Ogiltigt chiffertextformat för staging-payload.');
        }

        $keyId = substr($storedCiphertext, 0, $colonPos);
        $encodedPayload = substr($storedCiphertext, $colonPos + 1);

        if (!isset($this->encKeys[$keyId])) {
            throw new RuntimeException(sprintf('Okänt krypteringsnyckel-ID: %s.', $keyId));
        }

        $payload = base64_decode($encodedPayload, true);
        if ($payload === false || strlen($payload) < self::IV_LENGTH + self::TAG_LENGTH) {
            throw new RuntimeException('Ogiltig krypterad staging-payload.');
        }

        $iv = substr($payload, 0, self::IV_LENGTH);
        $tag = substr($payload, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($payload, self::IV_LENGTH + self::TAG_LENGTH);

        $tenantKey = $this->deriveTenantKey($this->encKeys[$keyId], $familyId);
        $aad = sprintf('family:%d:%s', $familyId, $purpose);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $tenantKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad
        );

        if ($plaintext === false) {
            throw new RuntimeException('Kunde inte dekryptera staging-payload (fel tenant eller skadad data).');
        }

        $decoded = json_decode($plaintext, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Dekrypterad staging-payload innehåller ogiltig JSON.');
        }

        return $decoded;
    }

    /**
     * Beräknar deterministiskt HMAC-SHA256 Blind Index för säker kontomatchning vid import.
     */
    public function computeBlindIndex(int $familyId, string $institution, string $rawAccountNumber): string
    {
        $this->assertValidFamilyId($familyId);

        $inst = strtoupper(trim($institution));
        if ($inst === '') {
            throw new InvalidArgumentException('Institution får inte vara tom vid Blind Index-beräkning.');
        }

        $normalized = $this->normalizeAccountNumber($rawAccountNumber);
        $message = sprintf('%d:%s:%s', $familyId, $inst, $normalized);

        return hash_hmac('sha256', $message, $this->bidxKey);
    }

    /**
     * Skapar ett säkert maskat suffix för UI-visning (t.ex. "****-4" eller "****-8912").
     *
     * Om råsträngen slutar på svenskt kontrollsifferformat ("-X", t.ex. "9159-123.456-4")
     * och $visibleDigits inte uttryckligen tvingas till annat kan den maskas som "****-4" eller "****-4564".
     */
    public function maskAccountNumber(string $rawAccountNumber, int $visibleDigits = 4): string
    {
        $digits = $this->normalizeAccountNumber($rawAccountNumber);
        $len = strlen($digits);

        if ($visibleDigits < 1) {
            $visibleDigits = 1;
        }

        // Om rånumret är mycket kort eller uttryckligen ber om 1 siffra, visa max 1 slutsiffra
        if ($len <= $visibleDigits) {
            return '****-' . substr($digits, -1);
        }

        return '****-' . substr($digits, -$visibleDigits);
    }

    public function getActiveKeyId(): string
    {
        return $this->activeKeyId;
    }

    private function deriveTenantKey(string $masterKey, int $familyId): string
    {
        return hash_hkdf('sha256', $masterKey, self::KEY_LENGTH, 'family-enc:' . $familyId);
    }

    private function buildAad(int $familyId): string
    {
        return 'family:' . $familyId . ':account';
    }

    private function assertValidFamilyId(int $familyId): void
    {
        if ($familyId <= 0) {
            throw new InvalidArgumentException('family_id måste vara ett positivt heltal.');
        }
    }
}
