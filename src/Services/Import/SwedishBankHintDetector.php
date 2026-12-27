<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use MinEkonomi\Core\PiiScrubber;

/**
 * Ren lokal PHP-detektering av svensk bank/nätmäklare, snapshot-datum och domänledtrådar
 * FÖRE PII-skrubbning. Inga råa kontonummer eller personnamn returneras eller skickas till AI.
 */
final class SwedishBankHintDetector
{
    /**
     * Svenska clearingnummerintervall => banknamn.
     *
     * @var list<array{min: int, max: int, bank: string}>
     */
    private const CLEARING_RANGES = [
        ['min' => 9550, 'max' => 9569, 'bank' => 'Avanza'],
        ['min' => 9100, 'max' => 9109, 'bank' => 'Nordnet'],
        ['min' => 9250, 'max' => 9259, 'bank' => 'SBAB'],
        ['min' => 1100, 'max' => 1199, 'bank' => 'Nordea'],
        ['min' => 3000, 'max' => 3399, 'bank' => 'Nordea'],
        ['min' => 4000, 'max' => 4999, 'bank' => 'Nordea'],
        ['min' => 5000, 'max' => 5999, 'bank' => 'SEB'],
        ['min' => 6000, 'max' => 6999, 'bank' => 'Handelsbanken'],
        ['min' => 7000, 'max' => 8999, 'bank' => 'Swedbank'],
        ['min' => 3400, 'max' => 3409, 'bank' => 'Länsförsäkringar'],
        ['min' => 9020, 'max' => 9029, 'bank' => 'Länsförsäkringar'],
        ['min' => 9150, 'max' => 9159, 'bank' => 'Skandia'],
        ['min' => 9270, 'max' => 9279, 'bank' => 'ICA Banken'],
        ['min' => 9170, 'max' => 9179, 'bank' => 'Ikano Bank'],
        ['min' => 9230, 'max' => 9239, 'bank' => 'Resurs Bank'],
    ];

    /**
     * Nyckelord i sanerat filnamn => banknamn.
     *
     * @var array<string, string>
     */
    private const FILENAME_BANK_KEYWORDS = [
        'avanza'           => 'Avanza',
        'nordnet'          => 'Nordnet',
        'nordea'           => 'Nordea',
        'handelsbanken'    => 'Handelsbanken',
        'shb'              => 'Handelsbanken',
        'swedbank'         => 'Swedbank',
        'skandiabanken'    => 'Skandia',
        'skandia'          => 'Skandia',
        'sbab'             => 'SBAB',
        'lansforsakringar' => 'Länsförsäkringar',
        'länsförsäkringar' => 'Länsförsäkringar',
        'icabanken'        => 'ICA Banken',
        'ikano'            => 'Ikano Bank',
        'resurs'           => 'Resurs Bank',
        'seb'              => 'SEB',
    ];

    /**
     * Analyserar de första raderna och filnamnet lokalt i PHP (0 PII skickas vidare).
     * Prioritet för `detected_bank_hint`: clearing_number > filename > headers.
     *
     * @param list<array{row_index: int, cells: list<string>}> $rows
     * @return array{
     *   detected_bank_hint: ?string,
     *   detection_source: ?string,
     *   sanitized_filename: string,
     *   detected_snapshot_date: ?string,
     *   filename_domain_hint: ?string
     * }
     */
    public static function detect(array $rows, string $originalFilename = ''): array
    {
        $base = basename(str_replace('\\', '/', trim($originalFilename)));
        if ($base === '' || $base === '.' || $base === '..') {
            $base = 'import.csv';
        }
        $sanitizedFilename = mb_substr(PiiScrubber::scrubString($base), 0, 160);
        $snapshotDate = self::extractDateFromFilename($base);
        $filenameDomainHint = self::detectDomainFromFilename($base);

        // 1. Högsta prioritet: svenska clearingnummer i de första 25 raderna
        $clearingCounts = [];
        $scanLimit = min(25, count($rows));
        for ($i = 0; $i < $scanLimit; $i++) {
            $cells = $rows[$i]['cells'] ?? [];
            foreach ($cells as $cell) {
                $bank = self::detectBankFromClearingNumber((string) $cell);
                if ($bank !== null) {
                    $clearingCounts[$bank] = ($clearingCounts[$bank] ?? 0) + 1;
                }
            }
        }
        if ($clearingCounts !== []) {
            arsort($clearingCounts);
            $topBank = (string) array_key_first($clearingCounts);
            return [
                'detected_bank_hint'     => $topBank,
                'detection_source'       => 'clearing_number',
                'sanitized_filename'     => $sanitizedFilename,
                'detected_snapshot_date' => $snapshotDate,
                'filename_domain_hint'   => $filenameDomainHint,
            ];
        }

        // 2. Andra prioritet: banknyckelord i filnamnet
        $filenameBank = self::detectBankFromFilename($sanitizedFilename);
        if ($filenameBank !== null) {
            return [
                'detected_bank_hint'     => $filenameBank,
                'detection_source'       => 'filename',
                'sanitized_filename'     => $sanitizedFilename,
                'detected_snapshot_date' => $snapshotDate,
                'filename_domain_hint'   => $filenameDomainHint,
            ];
        }

        // 3. Tredje prioritet: välkända bank-/mäklarspecifika rubrikmönster
        $headerBank = self::detectBankFromHeaders($rows);
        return [
            'detected_bank_hint'     => $headerBank,
            'detection_source'       => $headerBank !== null ? 'headers' : null,
            'sanitized_filename'     => $sanitizedFilename,
            'detected_snapshot_date' => $snapshotDate,
            'filename_domain_hint'   => $filenameDomainHint,
        ];
    }

    /**
     * Mappar ett rått svenskt clearing+kontonummer (t.ex. "9551-4878491", "9553 6328575")
     * till banknamn. Returnerar null för ISO-datum, personnummer, ISIN och rena decimaltal.
     */
    public static function detectBankFromClearingNumber(string $raw): ?string
    {
        $parsed = self::extractSwedishClearingAndAccount($raw);
        if ($parsed === null) {
            return null;
        }
        return self::mapClearingToBank((int) $parsed['clearing']);
    }

    /**
     * Extraherar clearingnummer och kontonummersiffror ur ett numeriskt svenskt kontonummer
     * vars första 4 siffror ligger inom ett känt svenskt clearingintervall.
     *
     * @return array{clearing: string, account_digits: string, full_digits: string}|null
     */
    public static function extractSwedishClearingAndAccount(string $raw): ?array
    {
        $trimmed = trim(BankRowNormalizer::stripBom($raw));
        if ($trimmed === '') {
            return null;
        }

        // Hoppa över ISO-datum (YYYY-MM-DD...)
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $trimmed) === 1) {
            return null;
        }

        // Hoppa över svenska personnummer/org.nr (YYMMDD-XXXX / YYYYMMDD-XXXX)
        if (preg_match('/^(?:19|20)?\d{6}[\-+]\d{4}$/', $trimmed) === 1) {
            return null;
        }

        // Hoppa över strängar med bokstäver (t.ex. ISIN "SE0001790791" eller kontonamn)
        if (preg_match('/\p{L}/u', $trimmed) === 1) {
            return null;
        }

        // Format med tydlig separator efter 4- eller 5-siffrigt clearingnummer (t.ex. 9551-4878491, 9159-123.456-4, 8327-9,904...)
        if (preg_match('/^(\d{4})(?:-\d)?[\s\-_,](\d[\d\s.\-]{4,16})$/', $trimmed, $m) === 1) {
            $clearing = $m[1];
            $acctDigits = preg_replace('/\D+/', '', $m[2]) ?? '';
            if (strlen($acctDigits) >= 5 && self::mapClearingToBank((int) $clearing) !== null) {
                return [
                    'clearing'       => $clearing,
                    'account_digits' => $acctDigits,
                    'full_digits'    => $clearing . $acctDigits,
                ];
            }
            return null;
        }

        // Sammanhängande 10–15 siffror utan komma/punkt (t.ex. "95536328575")
        if (preg_match('/^\d{10,15}$/', $trimmed) === 1) {
            $clearing = substr($trimmed, 0, 4);
            $acctDigits = substr($trimmed, 4);
            if (strlen($acctDigits) >= 6 && self::mapClearingToBank((int) $clearing) !== null) {
                return [
                    'clearing'       => $clearing,
                    'account_digits' => $acctDigits,
                    'full_digits'    => $trimmed,
                ];
            }
        }

        return null;
    }

    /**
     * Extraherar datum (YYYY-MM-DD) ur ett filnamn, t.ex. "2026-12-27_positioner.csv".
     */
    public static function extractDateFromFilename(string $filename): ?string
    {
        $base = basename(str_replace('\\', '/', trim($filename)));
        if ($base === '') {
            return null;
        }

        if (preg_match('/(?<!\d)(\d{4}-\d{2}-\d{2})(?!\d)/', $base, $m) === 1) {
            return BankRowNormalizer::normalizeDate($m[1]);
        }

        if (preg_match('/(?<!\d)(\d{4})(\d{2})(\d{2})(?!\d)/', $base, $m) === 1) {
            return BankRowNormalizer::normalizeDate($m[1] . '-' . $m[2] . '-' . $m[3]);
        }

        return null;
    }

    /**
     * Kontrollerar om ett 4-siffrigt clearingnummer tillhör en känd svensk bank/nätmäklare.
     */
    public static function mapClearingToBank(int $clearing): ?string
    {
        foreach (self::CLEARING_RANGES as $range) {
            if ($clearing >= $range['min'] && $clearing <= $range['max']) {
                return $range['bank'];
            }
        }
        return null;
    }

    /**
     * @param list<array{row_index: int, cells: list<string>}> $rows
     */
    private static function detectBankFromHeaders(array $rows): ?string
    {
        $limit = min(10, count($rows));
        for ($i = 0; $i < $limit; $i++) {
            $cells = $rows[$i]['cells'] ?? [];
            $set = [];
            foreach ($cells as $c) {
                $norm = BankRowNormalizer::normalizeHeader((string) $c);
                if ($norm !== '') {
                    $set[$norm] = true;
                }
            }
            if (self::headersLookLikeAvanza($set)) {
                return 'Avanza';
            }
        }
        return null;
    }

    /**
     * Känner igen både Avanzas transaktions-CSV och 12-kolumners positions-CSV.
     *
     * @param array<string, bool> $normalizedHeaderSet
     */
    public static function headersLookLikeAvanza(array $normalizedHeaderSet): bool
    {
        $isAvanzaTx = isset(
            $normalizedHeaderSet['värdepapper/beskrivning'],
            $normalizedHeaderSet['typ av transaktion'],
            $normalizedHeaderSet['courtage']
        );
        if ($isAvanzaTx) {
            return true;
        }

        return isset(
            $normalizedHeaderSet['kontonummer'],
            $normalizedHeaderSet['volym'],
            $normalizedHeaderSet['marknadsvärde'],
            $normalizedHeaderSet['gav (sek)'],
            $normalizedHeaderSet['isin']
        );
    }

    private static function detectBankFromFilename(string $sanitizedFilename): ?string
    {
        $lower = mb_strtolower($sanitizedFilename, 'UTF-8');
        $stem = pathinfo($lower, PATHINFO_FILENAME);
        foreach (self::FILENAME_BANK_KEYWORDS as $kw => $bank) {
            // Använd ordgräns-liknande kontroll för korta koder som "seb", "shb", "ica"
            if (mb_strlen($kw, 'UTF-8') <= 3) {
                if (preg_match('/(?:^|[^a-zåäö0-9])' . preg_quote($kw, '/') . '(?:$|[^a-zåäö0-9])/iu', $stem) === 1) {
                    return $bank;
                }
            } elseif (str_contains($stem, $kw)) {
                return $bank;
            }
        }
        return null;
    }

    private static function detectDomainFromFilename(string $filename): ?string
    {
        $lower = mb_strtolower(pathinfo($filename, PATHINFO_FILENAME), 'UTF-8');
        if (preg_match('/(positioner|positions|innehav|holdings)/iu', $lower) === 1) {
            return 'INVESTMENT_POSITIONS';
        }
        if (preg_match('/(transaktioner|transactions|affärer|affarer)/iu', $lower) === 1) {
            return 'INVESTMENT_TRANSACTIONS';
        }
        return null;
    }
}
