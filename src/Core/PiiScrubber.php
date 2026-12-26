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

        // 1. IBAN (15–34 tecken; hoppa över exakta 12-teckens ISIN som t.ex. SE0012673267)
        $result = preg_replace_callback(
            '/\b[A-Z]{2}\d{2}(?:[\s\-]?[A-Z0-9]{4}){2,7}(?:[\s\-]?[A-Z0-9]{1,4})?\b/i',
            static function (array $m): string {
                $compact = preg_replace('/[\s\-]+/', '', $m[0]) ?? $m[0];
                if (strlen($compact) === 12 && preg_match('/^[A-Z]{2}[A-Z0-9]{9}\d$/i', $compact) === 1) {
                    return $m[0];
                }
                return '[IBAN-MASKERAT]';
            },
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

        // 3c. E-postadresser
        $result = preg_replace(
            '/\b[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}\b/i',
            '[EPOST-MASKERAT]',
            $result
        ) ?? $result;

        // 4. Sammanhängande kontonummer / kundnummer med 7+ siffror (undviker ISO-datum 2026-12-04, belopp och 12-teckens ISIN)
        $result = preg_replace_callback(
            '/\b[A-Z]{2}[A-Z0-9]{9}\d\b|(?<!\d)\d{7,19}(?!\d)/i',
            static function (array $m): string {
                $token = $m[0];
                if (preg_match('/^[A-Z]{2}[A-Z0-9]{9}\d$/i', $token) === 1) {
                    return $token;
                }
                return '[KONTONR-MASKERAT]';
            },
            $result
        ) ?? $result;

        return $result;
    }

    /**
     * Tvättar publika bolags- och investeringstexter (kvartalsrapporter, nyheter, portföljposter)
     * utan att förstöra ISIN-koder, ISO-datum eller finansiella siffertabeller.
     * Maskerar e-postadresser, svenska personnummer, IBAN och kortnummer.
     */
    public static function scrubPublicFinanceText(string $input): string
    {
        if ($input === '') {
            return '';
        }

        $result = $input;

        // 1. IBAN (15–34 tecken; hoppa över exakta 12-teckens ISIN som t.ex. SE0012673267)
        $result = preg_replace_callback(
            '/\b[A-Z]{2}\d{2}(?:[\s\-]?[A-Z0-9]{4}){2,7}(?:[\s\-]?[A-Z0-9]{1,4})?\b/i',
            static function (array $m): string {
                $compact = preg_replace('/[\s\-]+/', '', $m[0]) ?? $m[0];
                if (strlen($compact) === 12 && preg_match('/^[A-Z]{2}[A-Z0-9]{9}\d$/i', $compact) === 1) {
                    return $m[0];
                }
                return '[IBAN-MASKERAT]';
            },
            $result
        ) ?? $result;

        // 2. Betal-/kreditkort (13–19 siffror med bindestreck/mellanslag)
        $result = preg_replace(
            '/(?<!\d)(?:\d{4}[\s\-]?){3}\d{1,7}(?!\d)/',
            '[KORTNR-MASKERAT]',
            $result
        ) ?? $result;

        // 3. Svenska personnummer (YYYYMMDD-XXXX / YYMMDD-XXXX / YYMMDD+XXXX; bevarar YYYY-MM-DD)
        $result = preg_replace(
            '/(?<!\d)(?:19|20)?\d{2}(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01])[\-\+]\d{4}(?!\d)/',
            '[PERSONNR-MASKERAT]',
            $result
        ) ?? $result;

        // 4. E-postadresser
        $result = preg_replace(
            '/\b[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}\b/i',
            '[EPOST-MASKERAT]',
            $result
        ) ?? $result;

        return $result;
    }

    /**
     * Rekursiv tvätt för publika finansstrukturer (bevarar ISIN, datum och siffertabeller).
     * Maskerar alltid känsliga nyckelnamn (kontonr, kortnr, IBAN, SSN, token m.m.).
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function scrubPublicFinanceArray(array $data): array
    {
        $cleaned = [];

        foreach ($data as $key => $value) {
            $keyStr = is_string($key) ? $key : '';
            $isSensitiveKey = $keyStr !== ''
                && preg_match(self::SENSITIVE_KEY_PATTERN, $keyStr) === 1
                && preg_match(self::SAFE_KEY_PATTERN, $keyStr) !== 1;

            if (is_array($value)) {
                $cleaned[$key] = self::scrubPublicFinanceArray($value);
            } elseif ($isSensitiveKey && ($value !== null && $value !== '')) {
                $cleaned[$key] = self::MASK;
            } elseif (is_string($value)) {
                $cleaned[$key] = self::scrubPublicFinanceText($value);
            } else {
                $cleaned[$key] = $value;
            }
        }

        return $cleaned;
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
        $json = json_encode($scrubbed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return $json !== false ? $json : '{}';
    }

    /**
     * Tvättar exempelrader inför MindStudio formatanalys (`analyze_import_format`).
     *
     * Ersätter kontonummer/clearingnummer, kortnummer, IBAN och svenska personnummer
     * konsekvent med typade, numrerade platshållare (<ACCOUNT_NO_1>, <CARD_NO_1>,
     * <IBAN_1>, <SSN_1>) så att AI ser strukturen utan att någonsin se riktiga nummer.
     * Bevarar 12-teckens ISIN (t.ex. SE0000108656), ISO-datum och belopp.
     *
     * @param array<mixed> $rows
     * @return array<mixed>
     */
    public static function scrubForFormatAnalysis(array $rows): array
    {
        /** @var array<string, array<string, string>> $maps */
        $maps = [
            'IBAN'       => [],
            'CARD_NO'    => [],
            'ACCOUNT_NO' => [],
            'SSN'        => [],
        ];

        $assign = static function (string $type, string $rawMatch) use (&$maps): string {
            $norm = strtoupper(preg_replace('/[\s.\-\+]+/', '', $rawMatch) ?? $rawMatch);
            if ($norm === '') {
                return "<{$type}_1>";
            }
            if (!isset($maps[$type][$norm])) {
                $idx = count($maps[$type]) + 1;
                $maps[$type][$norm] = sprintf('<%s_%d>', $type, $idx);
            }
            return $maps[$type][$norm];
        };

        $scrubCell = static function (string $input) use ($assign): string {
            if ($input === '') {
                return '';
            }

            $result = $input;

            // 1. IBAN: minst 15 alfanumeriska tecken ({3,7} grupper) så 12-teckens ISIN (SE0000108656) aldrig matchas
            $result = preg_replace_callback(
                '/\b[A-Z]{2}\d{2}(?:[\s\-]?[A-Z0-9]{4}){3,7}(?:[\s\-]?[A-Z0-9]{1,4})?\b/i',
                static function (array $m) use ($assign): string {
                    $compact = preg_replace('/[\s\-]+/', '', $m[0]) ?? $m[0];
                    if (strlen($compact) < 15) {
                        return $m[0];
                    }
                    return $assign('IBAN', $m[0]);
                },
                $result
            ) ?? $result;

            // 2. Betal-/kreditkort (13–19 siffror, ej föregånget/följt av siffra/bokstav)
            $result = preg_replace_callback(
                '/(?<![A-Za-z0-9])(?:\d{4}[\s\-]?){3}\d{1,7}(?![A-Za-z0-9])/',
                static function (array $m) use ($assign): string {
                    $digits = preg_replace('/\D+/', '', $m[0]) ?? '';
                    if (strlen($digits) < 13 || strlen($digits) > 19) {
                        return $m[0];
                    }
                    return $assign('CARD_NO', $digits);
                },
                $result
            ) ?? $result;

            // 3. Svenska personnummer (YYYYMMDD-XXXX / YYMMDD-XXXX / YYYYMMDD+XXXX / YYMMDD+XXXX)
            $result = preg_replace_callback(
                '/(?<![A-Za-z0-9])(?:19|20)?\d{2}(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01])[\-\+]\d{4}(?![A-Za-z0-9])/',
                static fn (array $m): string => $assign('SSN', $m[0]),
                $result
            ) ?? $result;

            // 4. Svenska clearing- + bankkontonummer (t.ex. 9159-123.456-4, 8327-9,904 123 456-7, 1234 56 78901)
            $result = preg_replace_callback(
                '/(?<![A-Za-z0-9])\d{4}(?:-\d)?[\s\-,]\d{2,4}[\s.\-]?\d{3,4}(?:[\s.\-]?\d{1,4}){0,2}(?![A-Za-z0-9])/',
                static function (array $m) use ($assign): string {
                    // Undvik vanliga svenska datum-/beloppsformat med enbart decimaler
                    $digits = preg_replace('/\D+/', '', $m[0]) ?? '';
                    if (strlen($digits) < 7) {
                        return $m[0];
                    }
                    return $assign('ACCOUNT_NO', $digits);
                },
                $result
            ) ?? $result;

            // 5. Sammanhängande kontonummer / kundnummer (7–19 siffror; undviker ISIN som har bokstäver före och decimaltal)
            $result = preg_replace_callback(
                '/(?<![A-Za-z0-9.,])\d{7,19}(?![A-Za-z0-9.,])/',
                static fn (array $m): string => $assign('ACCOUNT_NO', $m[0]),
                $result
            ) ?? $result;

            return $result;
        };

        $walk = static function (array $node) use (&$walk, $scrubCell): array {
            $out = [];
            foreach ($node as $k => $v) {
                if (is_array($v)) {
                    $out[$k] = $walk($v);
                } elseif (is_string($v)) {
                    $out[$k] = $scrubCell($v);
                } else {
                    $out[$k] = $v;
                }
            }
            return $out;
        };

        $result = $walk($rows);

        // Steg 2: Maska personnamn, gatuadresser och postnummer+ort i brev-/utdragshuvudet
        // samt cellen direkt under/bredvid rubriker som Innehavare/Kontohavare/Kund.
        return self::scrubAddressAndHolderLines($result);
    }

    /**
     * Post-pass för `scrubForFormatAnalysis()`: ersätter namn- och adressrader i metahuvudet
     * med typade platshållare (<HOLDER_NAME>, <ADDRESS>, <POSTAL_CITY>).
     *
     * @param array<mixed> $rows
     * @return array<mixed>
     */
    private static function scrubAddressAndHolderLines(array $rows): array
    {
        $rowCount = count($rows);
        if ($rowCount === 0) {
            return $rows;
        }

        // Hjälpare för att avgöra om en rad ser ut som en riktig transaktions- eller tabellrad
        $isDataOrDateRow = static function (array $cells): bool {
            if ($cells === []) {
                return false;
            }
            $first = trim((string) ($cells[0] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $first) === 1 || preg_match('/^\d{1,2}[.\-\/]\d{1,2}[.\-\/]\d{4}/', $first) === 1) {
                return true;
            }
            foreach ($cells as $c) {
                $s = trim((string) $c);
                if (preg_match('/^[−\-+]?\d{1,3}(?:[ .]?\d{3})*[,.]\d{2}$/u', $s) === 1) {
                    return true;
                }
            }
            return false;
        };

        $isExcludedFromHolderName = static function (string $text): bool {
            $t = trim($text);
            if ($t === '' || str_contains($t, '<') || str_contains($t, '>') || str_contains($t, ':')) {
                return true;
            }
            if (preg_match('/\d/', $t) === 1) {
                return true;
            }
            if (preg_match('/\b(?:kontoutdrag|period|konto|kontonummer|kontonr|saldo|datum|bokf|beskrivning|belopp|bank|aktiebolag|ab|publ|innehavare|kontohavare|kund|utdrag|sida|sid|valuta|ränta|tillgängligt|översikt|sammanfattning|transaktion|depå|isin|antal|kurs|courtage)\b/iu', $t) === 1) {
                return true;
            }
            // Typiskt personnamn: 2–4 ord med bokstäver
            $words = preg_split('/\s+/u', $t) ?: [];
            if (count($words) < 2 || count($words) > 4) {
                return true;
            }
            foreach ($words as $w) {
                if (preg_match('/^[A-ZÅÄÖÉ][a-zåäöéA-ZÅÄÖÉ\-]+$/u', $w) !== 1) {
                    return true;
                }
            }
            return false;
        };

        $looksLikeStreetAddress = static function (string $text): bool {
            $t = trim($text);
            if ($t === '' || str_contains($t, '<') || str_contains($t, ':')) {
                return false;
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $t) === 1) {
                return false;
            }
            if (preg_match('/^c\/o\s+\p{L}+/iu', $t) === 1) {
                return true;
            }
            if (preg_match('/^[A-ZÅÄÖ][a-zåäöA-ZÅÄÖ\s\-]{2,40}\s+\d{1,4}\s*[A-Za-z]?(?:\s+(?:lgh|tr|bv)\s*\d+)?$/u', $t) === 1) {
                return true;
            }
            if (preg_match('/\b\p{L}+(?:gatan|vägen|gränd|allén|torget|stigen|plan|gata|väg|backen|kullen|strand|gärdet)\s+\d+/iu', $t) === 1) {
                return true;
            }
            return false;
        };

        $headerScanLimit = min(13, $rowCount);

        // 1. Maska postnummer + ort och spåra vilka rader som träffades
        $postalRowIndices = [];
        for ($r = 0; $r < $rowCount; $r++) {
            if (!isset($rows[$r]['cells']) || !is_array($rows[$r]['cells'])) {
                continue;
            }
            if ($isDataOrDateRow($rows[$r]['cells'])) {
                continue;
            }
            foreach ($rows[$r]['cells'] as $cIdx => $val) {
                if (!is_string($val) || $val === '') {
                    continue;
                }
                $replaced = preg_replace(
                    '/(?<![A-Za-z0-9])\d{3}\s?\d{2}\s+[A-ZÅÄÖ][a-zåäöA-ZÅÄÖ\-]{1,30}(?:\s+[A-ZÅÄÖ][a-zåäöA-ZÅÄÖ\-]{1,20})?(?![A-Za-z0-9])/u',
                    '<POSTAL_CITY>',
                    $val
                ) ?? $val;
                if ($replaced !== $val) {
                    $rows[$r]['cells'][$cIdx] = $replaced;
                    if ($r < $headerScanLimit) {
                        $postalRowIndices[$r] = $cIdx;
                    }
                }
            }
        }

        // 2. Utgå från <POSTAL_CITY>-rader i brev-/utdragshuvudet och maska 1–2 rader ovanför (adress + namn)
        foreach ($postalRowIndices as $pRow => $pCol) {
            if ($pRow >= 1 && isset($rows[$pRow - 1]['cells']) && is_array($rows[$pRow - 1]['cells'])) {
                $prevCells = $rows[$pRow - 1]['cells'];
                if (!$isDataOrDateRow($prevCells)) {
                    $candIdx = isset($prevCells[$pCol]) && is_string($prevCells[$pCol]) ? $pCol : 0;
                    $prevText = trim((string) ($prevCells[$candIdx] ?? ''));
                    if ($looksLikeStreetAddress($prevText)) {
                        $rows[$pRow - 1]['cells'][$candIdx] = '<ADDRESS>';
                        // Kontrollera namnrader ovanför adressen (ev. c/o-rad + namnrad)
                        for ($up = 2; $up <= 3 && ($pRow - $up) >= 0; $up++) {
                            $upRow = $pRow - $up;
                            if (!isset($rows[$upRow]['cells']) || !is_array($rows[$upRow]['cells'])) {
                                continue;
                            }
                            $upCells = $rows[$upRow]['cells'];
                            if ($isDataOrDateRow($upCells)) {
                                break;
                            }
                            $uIdx = isset($upCells[$candIdx]) && is_string($upCells[$candIdx]) ? $candIdx : 0;
                            $uText = trim((string) ($upCells[$uIdx] ?? ''));
                            if ($looksLikeStreetAddress($uText)) {
                                $rows[$upRow]['cells'][$uIdx] = '<ADDRESS>';
                            } elseif (!$isExcludedFromHolderName($uText)) {
                                $rows[$upRow]['cells'][$uIdx] = '<HOLDER_NAME>';
                                break;
                            }
                        }
                    } elseif (!$isExcludedFromHolderName($prevText)) {
                        $rows[$pRow - 1]['cells'][$candIdx] = '<HOLDER_NAME>';
                    }
                }
            }
        }

        // 3. Fristående gatuadressrader i metahuvudet (rader 0..10)
        $addrLimit = min(11, $rowCount);
        for ($r = 0; $r < $addrLimit; $r++) {
            if (!isset($rows[$r]['cells']) || !is_array($rows[$r]['cells'])) {
                continue;
            }
            if ($isDataOrDateRow($rows[$r]['cells'])) {
                continue;
            }
            foreach ($rows[$r]['cells'] as $cIdx => $val) {
                if (is_string($val) && $looksLikeStreetAddress($val)) {
                    $rows[$r]['cells'][$cIdx] = '<ADDRESS>';
                }
            }
        }

        // 4. Maska cellen direkt under eller bredvid rubriker som Innehavare / Kontohavare / Kund
        for ($r = 0; $r < $headerScanLimit; $r++) {
            if (!isset($rows[$r]['cells']) || !is_array($rows[$r]['cells'])) {
                continue;
            }
            $cells = $rows[$r]['cells'];
            foreach ($cells as $cIdx => $val) {
                if (!is_string($val)) {
                    continue;
                }
                if (preg_match('/^(?:innehavare|kontohavare|kontoinnehavare|kund|kundnamn|kortinnehavare):?$/iu', trim($val)) !== 1) {
                    continue;
                }
                // Cell direkt under ($r + 1, samma kolumn)
                if (isset($rows[$r + 1]['cells'][$cIdx]) && is_string($rows[$r + 1]['cells'][$cIdx])) {
                    $below = trim($rows[$r + 1]['cells'][$cIdx]);
                    if ($below !== '' && !str_contains($below, '<') && !$isDataOrDateRow([$below]) && preg_match('/\d{4}-\d{2}-\d{2}/', $below) !== 1) {
                        $rows[$r + 1]['cells'][$cIdx] = '<HOLDER_NAME>';
                    }
                }
                // Cell direkt bredvid ($r, $cIdx + 1) om den inte ser ut som en annan tabellrubrik
                if (isset($rows[$r]['cells'][$cIdx + 1]) && is_string($rows[$r]['cells'][$cIdx + 1])) {
                    $right = trim($rows[$r]['cells'][$cIdx + 1]);
                    if ($right !== '' && !str_contains($right, '<') && !$isExcludedFromHolderName($right)) {
                        $rows[$r]['cells'][$cIdx + 1] = '<HOLDER_NAME>';
                    }
                }
            }
        }

        return $rows;
    }
}
