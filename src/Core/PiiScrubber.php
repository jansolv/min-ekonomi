<?php

declare(strict_types=1);

namespace MinEkonomi\Core;

/**
 * Tvättar bort känsliga finansiella identifierare (kontonummer, clearingnummer, kortnummer, IBAN)
 * ur strängar, rådata (raw_row_json), felloggar och AI-payloads.
 */
final class PiiScrubber
{
    private const MASK = '[MASKERAT]';

    /** Nyckelnamn i associativa arrayer som aldrig ska exponeras i klartext */
    private const SENSITIVE_KEY_PATTERN = '/^(?:.*(?:account_?num|kontonr|kontonummer|clearing|card_?num|kortnr|kortnummer|iban|bic|loan_?num|lanenummer|personnummer|ssn|password|secret|token).*)$/i';

    /** Säkra nycklar som undantas från nyckelbaserad maskning (t.ex. maskade värden och ID:n) */
    private const SAFE_KEY_PATTERN = '/^(?:.*(?:_id|_masked|_bidx|_enc|_hash|_count|_type|_category|_name|_label)|token_type|tokens_in|tokens_out)$/i';

    /**
     * Maskerar IBAN, kortnummer, svenska clearing-/kontonummer och långa siffersekvenser i fri text.
     */
    public static function scrubString(string $input): string
    {
        if ($input === '') {
            return '';
        }

        $result = $input;

        // 1. IBAN (t.ex. SE45 5000 0000 0583 9825 7466)
        $result = preg_replace(
            '/\b[A-Z]{2}\d{2}(?:[\s\-]?[A-Z0-9]{4}){2,7}(?:[\s\-]?[A-Z0-9]{1,4})?\b/i',
            '[IBAN-MASKERAT]',
            $result
        ) ?? $result;

        // 2. Betal-/kreditkort (13–19 siffror med valfria mellanslag/bindestreck, t.ex. 4539 1234 5678 9012)
        $result = preg_replace(
            '/(?<!\d)(?:\d{4}[\s\-]?){3}\d{1,7}(?!\d)/',
            '[KORTNR-MASKERAT]',
            $result
        ) ?? $result;

        // 3. Svenska bankkontonummer med clearingnummer (t.ex. 9159-123.456-4, 9159 123 456 4, 8327-9,904 123 456-7)
        $result = preg_replace(
            '/(?<!\d)\d{4}(?:-\d)?[\s\-,]\d{2,4}[\s.\-]?\d{3,4}(?:[\s.\-]?\d{1,4}){0,2}(?!\d)/',
            '[KONTONR-MASKERAT]',
            $result
        ) ?? $result;

        // 3b. Svenska personnummer (YYYYMMDD-XXXX / YYMMDD-XXXX / YYMMDD+XXXX; undviker ISO-datum YYYY-MM-DD)
        $result = preg_replace(
            '/(?<!\d)(?:19|20)?\d{2}(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01])[\-\+]\d{4}(?!\d)/',
            '[PERSONNR-MASKERAT]',
            $result
        ) ?? $result;

        // 4. Sammanhängande kontonummer / kundnummer med 7+ siffror (undviker ISO-datum 2026-12-04 och belopp)
        $result = preg_replace(
            '/(?<!\d)\d{7,19}(?!\d)/',
            '[KONTONR-MASKERAT]',
            $result
        ) ?? $result;

        return $result;
    }

    /**
     * Tvättar rekursivt en associativ eller indexerad array (t.ex. raw_row_json eller AI-payload).
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function scrubArray(array $data): array
    {
        $cleaned = [];

        foreach ($data as $key => $value) {
            $keyStr = is_string($key) ? $key : '';
            $isSensitiveKey = $keyStr !== ''
                && preg_match(self::SENSITIVE_KEY_PATTERN, $keyStr) === 1
                && preg_match(self::SAFE_KEY_PATTERN, $keyStr) !== 1;

            if (is_array($value)) {
                $cleaned[$key] = self::scrubArray($value);
            } elseif ($isSensitiveKey && ($value !== null && $value !== '')) {
                $cleaned[$key] = self::MASK;
            } elseif (is_string($value)) {
                $cleaned[$key] = self::scrubString($value);
            } else {
                $cleaned[$key] = $value;
            }
        }

        return $cleaned;
    }

    /**
     * Tvättar och JSON-kodar en rårad för säker lagring i databasen.
     *
     * @param array<mixed> $row
     */
    public static function scrubToJson(array $row): string
    {
        $scrubbed = self::scrubArray($row);
        $json = json_encode($scrubbed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json !== false ? $json : '{}';
    }
}
