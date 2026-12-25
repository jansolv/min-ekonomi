<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use InvalidArgumentException;
use MinEkonomi\Core\DecimalMath;

/**
 * Delad deterministisk normalisering av CSV-rader, teckenkodning, svenska datum och belopp
 * för bankimport (0 vendor/-beroenden).
 */
final class BankRowNormalizer
{
    /**
     * Läser en text-/CSV-fil, konverterar UTF-8/Windows-1252/ISO-8859-1 till ren UTF-8
     * och delar upp i rader med auto-detekterad avgränsare (semikolon, komma eller tabb).
     *
     * @return array{delimiter: string, rows: list<list<string>>}
     */
    public static function parseCsvFile(string $filePath): array
    {
        $raw = @file_get_contents($filePath);
        if ($raw === false) {
            throw new InvalidArgumentException('Kunde inte läsa CSV-filen.');
        }

        // Ta bort UTF-8 BOM om den finns
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        } elseif (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'UTF-16');
            if (is_string($converted)) {
                $raw = $converted;
            }
        } elseif (!mb_check_encoding($raw, 'UTF-8')) {
            // Svenska bankexporter (Skandiabanken, SHB, Swedbank m.fl.) använder ofta Windows-1252 / ISO-8859-1
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1252,ISO-8859-1');
            if (is_string($converted)) {
                $raw = $converted;
            }
        }

        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $lines = explode("\n", $raw);

        $delimiter = self::detectDelimiter($lines);
        $rows = [];

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $parsed = str_getcsv($line, $delimiter, '"', '\\');
            $cleaned = array_map(static fn (?string $cell): string => trim((string) ($cell ?? '')), $parsed);
            // Hoppa över helt tomma rader
            $hasContent = false;
            foreach ($cleaned as $c) {
                if ($c !== '') {
                    $hasContent = true;
                    break;
                }
            }
            if ($hasContent) {
                $rows[] = $cleaned;
            }
        }

        return [
            'delimiter' => $delimiter,
            'rows'      => $rows,
        ];
    }

    /**
     * Detekterar vanligaste CSV-avgränsaren (; , \t) baserat på de första 15 raderna.
     *
     * @param list<string> $lines
     */
    public static function detectDelimiter(array $lines): string
    {
        $candidates = [';', ',', "\t"];
        $scores = [';' => 0, ',' => 0, "\t" => 0];
        $checked = 0;

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            foreach ($candidates as $delim) {
                $scores[$delim] += substr_count($line, $delim);
            }
            $checked++;
            if ($checked >= 15) {
                break;
            }
        }

        arsort($scores);
        $best = array_key_first($scores);
        return ($best !== null && $scores[$best] > 0) ? $best : ';';
    }

    /**
     * Normaliserar datum från ISO (2026-12-04), kompakt (20261204), svenskt (04-12-2026 / 04.12.2026 / 04/12/2026)
     * eller Excel-serienummer (t.ex. 46360) till YYYY-MM-DD.
     */
    public static function normalizeDate(string $raw): ?string
    {
        $val = trim($raw);
        if ($val === '') {
            return null;
        }

        // ISO: YYYY-MM-DD (ev. med tidstämpel efteråt)
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:\s.*)?$/', $val, $m) === 1) {
            return self::validateDate((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        // YYYY/MM/DD
        if (preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $val, $m) === 1) {
            return self::validateDate((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        // Kompakt YYYYMMDD
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $val, $m) === 1) {
            return self::validateDate((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        // Svenskt/europeiskt DD-MM-YYYY, DD.MM.YYYY eller DD/MM/YYYY
        if (preg_match('/^(\d{1,2})[.\-\/](\d{1,2})[.\-\/](\d{4})$/', $val, $m) === 1) {
            return self::validateDate((int) $m[3], (int) $m[2], (int) $m[1]);
        }

        // Excel-datumserienummer (ca 1990–2100)
        if (preg_match('/^\d{5}(?:\.\d+)?$/', $val) === 1) {
            $serial = (int) floor((float) $val);
            if ($serial >= 30000 && $serial <= 75000) {
                $unix = ($serial - 25569) * 86400;
                return gmdate('Y-m-d', $unix);
            }
        }

        return null;
    }

    /**
     * Normaliserar svenskt/internationellt belopp (t.ex. "−1 234,50 kr", "-1234.50", "1.234,50")
     * till en validerad DecimalMath-sträng med 2 decimaler. Returnerar null vid oläsbart värde.
     */
    public static function normalizeAmount(string $raw): ?string
    {
        $val = trim($raw);
        if ($val === '') {
            return null;
        }

        // Normalisera tankstreck (en-dash) till ASCII-minustecken och ta bort valutasuffix
        $val = str_replace("\u{2013}", '-', $val);
        $val = preg_replace('/\s*(?:SEK|kr)\s*$/iu', '', $val) ?? $val;
        $val = trim($val);
        if ($val === '') {
            return null;
        }

        if (preg_match('/^[+-]?\d+(?:\.\d+)?[eE][+-]?\d+$/', $val) === 1) {
            $val = sprintf('%.10F', (float) $val);
        }

        try {
            return DecimalMath::normalize($val, 2);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Normaliserar beskrivningstext (kollapsar upprepade mellanslag och trimmar).
     */
    public static function cleanDescription(string $raw): string
    {
        $normalized = str_replace(["\u{00A0}", "\u{202F}", "\r", "\n", "\t"], ' ', $raw);
        $collapsed = preg_replace('/\s+/u', ' ', trim($normalized)) ?? trim($normalized);
        return mb_substr($collapsed, 0, 255);
    }

    /**
     * Normaliserar kolumnrubrik för jämförelse mot column_header_aliases.
     */
    public static function normalizeHeader(string $header): string
    {
        $clean = str_replace(["\u{00A0}", "\u{202F}"], ' ', trim($header));
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;
        return mb_strtolower($clean, 'UTF-8');
    }

    /**
     * Mappar vanliga svenska/engelska bankrubriker (inkl. punkt-/mellanslagsvarianter som
     * "Bokf.datum", "Bokf. datum", "Bokföringsdatum" och "Bokföringsdag") till kanoniska nycklar.
     */
    public static function canonicalizeHeaderAlias(string $header): ?string
    {
        $norm = self::normalizeHeader($header);
        if ($norm === '') {
            return null;
        }
        $compact = preg_replace('/[\s.:_\-]+/u', '', $norm) ?? $norm;

        return match ($compact) {
            'bokfdatum', 'bokfdag', 'bokforingsdatum', 'bokföringsdatum',
            'bokforingsdag', 'bokföringsdag', 'datum', 'transaktionsdag',
            'transaktionsdatum', 'kopdatum', 'köpdatum', 'date', 'bookingdate' => 'booking_date',

            'valutadag', 'valutadatum', 'reskontradatum', 'valuedate' => 'value_date',

            'beskrivning', 'text', 'inkopsstalle', 'inköpsställe',
            'mottagare', 'rubrik', 'referens', 'meddelande', 'description' => 'description',

            'belopp', 'beloppsek', 'summa', 'amount', 'amountsek' => 'amount',

            'saldo', 'balans', 'runningbalance', 'runningbalancesek', 'balance' => 'running_balance_sek',

            default => null,
        };
    }

    private static function validateDate(int $year, int $month, int $day): ?string
    {
        if ($year < 1990 || $year > 2100 || !checkdate($month, $day, $year)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
