<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use PDO;
use RuntimeException;

/**
 * Deterministisk importör för Skandiabanken (0 AI-tokens):
 * - Bankkonton (Allkonto, lönekonto, sparkonto) och Kreditkort i .xlsx och .csv
 * - Förberedd text-PDF-parser (zlib FlateDecode)
 * - Automatisk kontonummerdetektering för Blind Index-matchning.
 */
final class SkandiabankenImporter
{
    private const DEFAULT_ALIASES = [
        'bokföringsdag'   => 'booking_date',
        'bokf.dag'        => 'booking_date',
        'bokf dag'        => 'booking_date',
        'bokf. datum'     => 'booking_date',
        'bokf.datum'      => 'booking_date',
        'bokf datum'      => 'booking_date',
        'bokf. dag'       => 'booking_date',
        'bokföringsdatum' => 'booking_date',
        'datum'           => 'booking_date',
        'köpdatum'        => 'booking_date',
        'transaktionsdag' => 'booking_date',
        'valutadag'       => 'value_date',
        'beskrivning'     => 'description',
        'text'            => 'description',
        'inköpsställe'    => 'description',
        'mottagare'       => 'description',
        'belopp'          => 'amount_sek',
        'belopp (sek)'    => 'amount_sek',
        'belopp sek'      => 'amount_sek',
        'saldo'           => 'running_balance_sek',
        'valuta'          => 'currency',
    ];

    private ?PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo;
    }

    /**
     * Parsar en Skandiabanken-fil (.xlsx, .csv eller text-.pdf).
     *
     * @return array<string, mixed>
     */
    public function parseFile(string $filePath, string $originalFilename, ?int $familyId = null): array
    {
        if (!is_file($filePath)) {
            throw new RuntimeException('Den uppladdade filen kunde inte läsas.');
        }

        $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        if ($ext === '') {
            $head = @file_get_contents($filePath, false, null, 0, 5);
            if ($head !== false && str_starts_with($head, 'PK')) {
                $ext = 'xlsx';
            } elseif ($head !== false && str_starts_with($head, '%PDF')) {
                $ext = 'pdf';
            } else {
                $ext = 'csv';
            }
        }

        if ($ext === 'xlsx' || $ext === 'xlsm') {
            return $this->parseXlsx($filePath, $familyId);
        }

        if ($ext === 'pdf') {
            return $this->parseTextPdf($filePath);
        }

        if ($ext === 'csv' || $ext === 'txt') {
            return $this->parseCsv($filePath, $familyId);
        }

        throw new RuntimeException(sprintf('Filformatet ".%s" stöds inte av SkandiabankenImporter.', $ext));
    }

    /**
     * @return array<string, mixed>
     */
    private function parseXlsx(string $filePath, ?int $familyId): array
    {
        $reader = new XlsxReader($filePath);
        $sheetNames = $reader->getSheetNames();
        if ($sheetNames === []) {
            throw new RuntimeException('Excel-filen innehåller inga arbetsblad.');
        }

        $rows = [];
        foreach ($sheetNames as $name) {
            $byLetter = $reader->readSheetRowsByColumnLetter($name);
            if (count($byLetter) > count($rows)) {
                $rows = $this->convertLetterRowsToIndexed($byLetter);
            }
        }

        return $this->parseTabularRows($rows, 'SKANDIABANKEN_XLSX', $familyId, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseCsv(string $filePath, ?int $familyId): array
    {
        $parsed = BankRowNormalizer::parseCsvFile($filePath);
        return $this->parseTabularRows($parsed['rows'], 'SKANDIABANKEN_CSV', $familyId, false);
    }

    /**
     * Konverterar [rowNum => ['A' => '...', 'B' => '...']] till [rowNum => list<string>] med bevarat Excel-radnummer.
     *
     * @param array<int, array<string, string>> $byLetter
     * @return array<int, list<string>>
     */
    private function convertLetterRowsToIndexed(array $byLetter): array
    {
        $result = [];
        foreach ($byLetter as $rowNum => $rowMap) {
            $maxIdx = -1;
            $indexed = [];
            foreach ($rowMap as $colLetter => $val) {
                $idx = XlsxReader::columnLetterToIndex($colLetter);
                $indexed[$idx] = $val;
                if ($idx > $maxIdx) {
                    $maxIdx = $idx;
                }
            }
            if ($maxIdx >= 0) {
                $dense = [];
                for ($c = 0; $c <= $maxIdx; $c++) {
                    $dense[$c] = $indexed[$c] ?? '';
                }
                $result[(int) $rowNum] = $dense;
            }
        }
        return $result;
    }

    /**
     * Gemensam parser för tabulära rader (XLSX och CSV).
     *
     * @param array<int, list<string>> $rows
     * @return array<string, mixed>
     */
    private function parseTabularRows(array $rows, string $sourceType, ?int $familyId, bool $oneBasedKeys = false): array
    {
        if ($rows === []) {
            throw new RuntimeException('Filen innehåller inga rader.');
        }

        $indexedRows = [];
        if ($oneBasedKeys) {
            $indexedRows = $rows;
        } else {
            $idx = 1;
            foreach ($rows as $r) {
                $indexedRows[$idx++] = $r;
            }
        }

        $aliases = $this->loadAliases($familyId);
        $detectedAccount = null;
        $headerRowNumber = null;
        $colMap = [];
        $headerLabels = [];

        // Sök bland de första 15 raderna efter kontonummer (t.ex. rad 1) och rubrikrad (t.ex. rad 4)
        $scanned = 0;
        foreach ($indexedRows as $rowNum => $row) {
            if ($scanned >= 15) {
                break;
            }
            $scanned++;

            if ($detectedAccount === null) {
                $detectedAccount = $this->detectAccountNumberInRow($row);
            }

            $candidateMap = [];
            foreach ($row as $colIdx => $cell) {
                $norm = BankRowNormalizer::normalizeHeader((string) $cell);
                if ($norm !== '' && isset($aliases[$norm])) {
                    $canonical = $aliases[$norm];
                    if (!isset($candidateMap[$canonical])) {
                        $candidateMap[$canonical] = $colIdx;
                    }
                }
            }

            if (isset($candidateMap['booking_date'], $candidateMap['description'], $candidateMap['amount_sek'])) {
                $headerRowNumber = (int) $rowNum;
                $colMap = $candidateMap;
                $headerLabels = $row;
                break;
            }
        }

        if ($headerRowNumber === null) {
            throw new RuntimeException(
                'Kunde inte hitta Skandiabankens kolumnrubriker (förväntar t.ex. Bokf. datum/Bokföringsdag/Datum, Beskrivning/Text/Inköpsställe och Belopp).'
            );
        }

        $isCreditCard = false;
        foreach ($headerLabels as $lbl) {
            $norm = BankRowNormalizer::normalizeHeader((string) $lbl);
            if ($norm === 'inköpsställe' || $norm === 'köpdatum') {
                $isCreditCard = true;
                break;
            }
        }

        $parsedRows = [];
        $closingBalanceSek = null;
        $closingBalanceDate = null;
        foreach ($indexedRows as $rowNum => $row) {
            if ((int) $rowNum <= $headerRowNumber) {
                continue;
            }

            $assoc = $this->buildAssocRawRow($headerLabels, $row);

            $rawDate = (string) ($row[$colMap['booking_date']] ?? '');
            $rawValueDate = isset($colMap['value_date']) ? (string) ($row[$colMap['value_date']] ?? '') : '';
            $rawDesc = (string) ($row[$colMap['description']] ?? '');
            $rawAmount = (string) ($row[$colMap['amount_sek']] ?? '');
            $rawBalance = isset($colMap['running_balance_sek']) ? (string) ($row[$colMap['running_balance_sek']] ?? '') : '';

            // Hoppa över eventuella summeringsrader eller helt tomma datarader (fånga ev. slutsaldo)
            $descNorm = mb_strtolower(trim($rawDesc), 'UTF-8');
            $dateNorm = mb_strtolower(trim($rawDate), 'UTF-8');
            if (
                in_array($dateNorm, ['utgående saldo', 'slutsaldo', 'closing balance', 'ending balance'], true)
                || in_array($descNorm, ['utgående saldo', 'slutsaldo', 'closing balance', 'ending balance'], true)
            ) {
                $balRawCand = trim($rawBalance) !== '' ? $rawBalance : $rawAmount;
                $parsedClosing = trim($balRawCand) !== '' ? BankRowNormalizer::normalizeAmount($balRawCand) : null;
                if ($parsedClosing !== null) {
                    $closingBalanceSek = $parsedClosing;
                    $dCand = BankRowNormalizer::normalizeDate($rawDate);
                    if ($dCand !== null) {
                        $closingBalanceDate = $dCand;
                    }
                }
                continue;
            }
            if (
                ($rawDate === '' && ($descNorm === 'summa' || $descNorm === 'totalt' || $rawAmount === ''))
                || in_array($dateNorm, ['summa', 'totalt'], true)
            ) {
                continue;
            }

            $bookingDate = BankRowNormalizer::normalizeDate($rawDate);
            $valueDate = $rawValueDate !== '' ? BankRowNormalizer::normalizeDate($rawValueDate) : null;
            $descClean = BankRowNormalizer::cleanDescription($rawDesc);
            $amountSek = BankRowNormalizer::normalizeAmount($rawAmount);
            $balanceSek = $rawBalance !== '' ? BankRowNormalizer::normalizeAmount($rawBalance) : null;

            $errors = [];
            if ($bookingDate === null) {
                $errors[] = 'Ogiltigt eller saknat bokföringsdatum';
            }
            if ($descClean === '') {
                $errors[] = 'Saknad transaktionstext/beskrivning';
            }
            if ($amountSek === null) {
                $errors[] = 'Ogiltigt eller saknat belopp';
            }

            $parsedRows[] = [
                'row_index'           => (int) $rowNum,
                'valid'               => $errors === [],
                'booking_date'        => $bookingDate,
                'value_date'          => $valueDate,
                'description_clean'   => $descClean,
                'amount_sek'          => $amountSek,
                'running_balance_sek' => $balanceSek,
                'error_message'       => $errors !== [] ? implode('; ', $errors) : null,
                'raw_row'             => $assoc,
            ];
        }

        return [
            'source_type'             => $sourceType,
            'sub_profile'             => $isCreditCard ? 'SKANDIABANKEN_CREDIT_CARD' : 'SKANDIABANKEN_BANK',
            'institution'             => 'Skandiabanken',
            'detected_account_number' => $detectedAccount,
            'closing_balance_sek'     => $closingBalanceSek,
            'closing_balance_date'    => $closingBalanceDate,
            'rows'                    => $parsedRows,
        ];
    }

    /**
     * Text-PDF-parser byggd på delad ren PHP-extraktor (PdfTextExtractor: FlateDecode,
     * ObjStm, /ToUnicode CMap, WinAnsi & X/Y-tabellrekonstruktion).
     *
     * @return array<string, mixed>
     */
    private function parseTextPdf(string $filePath): array
    {
        $tableRows = (new PdfTextExtractor())->extractTableRows($filePath);

        $detectedAccount = null;
        $parsedRows = [];
        $closingBalanceSek = null;
        $closingBalanceDate = null;
        $lineIdx = 0;

        foreach ($tableRows as $row) {
            $lineIdx++;
            $cells = $row['cells'];
            if ($cells === []) {
                continue;
            }

            if ($detectedAccount === null) {
                $detectedAccount = $this->detectAccountNumberInRow($cells);
            }

            $joined = trim(implode(' ', $cells));

            if (preg_match('/^(?:utgående saldo|slutsaldo|closing balance|ending balance)\b.*?(\d{4}-\d{2}-\d{2})?.*?([−\-+]?\d[\d\s\x{00A0}]*[,.]\d{2})\s*(?:kr|SEK)?$/iu', $joined, $cm) === 1) {
                $parsedClosing = BankRowNormalizer::normalizeAmount($cm[2]);
                if ($parsedClosing !== null) {
                    $closingBalanceSek = $parsedClosing;
                    if (!empty($cm[1])) {
                        $closingBalanceDate = BankRowNormalizer::normalizeDate($cm[1]);
                    }
                }
                continue;
            }

            // 1. Direkt cellbaserad rad: [Datum, Beskrivning, Belopp, (Saldo)]
            $matchedRow = false;
            if (count($cells) >= 3) {
                $cDate = BankRowNormalizer::normalizeDate($cells[0]);
                $cDesc = BankRowNormalizer::cleanDescription($cells[1]);
                $cAmt = BankRowNormalizer::normalizeAmount($cells[2]);
                $cBal = isset($cells[3]) && $cells[3] !== '' ? BankRowNormalizer::normalizeAmount($cells[3]) : null;
                if ($cDate !== null && $cDesc !== '' && $cAmt !== null) {
                    $parsedRows[] = [
                        'row_index'           => $lineIdx,
                        'valid'               => true,
                        'booking_date'        => $cDate,
                        'value_date'          => null,
                        'description_clean'   => $cDesc,
                        'amount_sek'          => $cAmt,
                        'running_balance_sek' => $cBal,
                        'error_message'       => null,
                        'raw_row'             => ['pdf_line' => $joined],
                    ];
                    $matchedRow = true;
                }
            }

            // 2. Fallback: klassisk transaktionsrad i sammansatt text
            if (!$matchedRow && preg_match('/^(\d{4}-\d{2}-\d{2})\s+(.+?)\s+([−\-+]?\d[\d\s\x{00A0}]*[,.]\d{2})(?:\s+([−\-+]?\d[\d\s\x{00A0}]*[,.]\d{2}))?$/u', $joined, $m) === 1) {
                $bookingDate = BankRowNormalizer::normalizeDate($m[1]);
                $descClean = BankRowNormalizer::cleanDescription($m[2]);
                $amountSek = BankRowNormalizer::normalizeAmount($m[3]);
                $balanceSek = isset($m[4]) && $m[4] !== '' ? BankRowNormalizer::normalizeAmount($m[4]) : null;

                $parsedRows[] = [
                    'row_index'           => $lineIdx,
                    'valid'               => $bookingDate !== null && $descClean !== '' && $amountSek !== null,
                    'booking_date'        => $bookingDate,
                    'value_date'          => null,
                    'description_clean'   => $descClean,
                    'amount_sek'          => $amountSek,
                    'running_balance_sek' => $balanceSek,
                    'error_message'       => ($bookingDate !== null && $amountSek !== null) ? null : 'Kunde inte tolka PDF-rad',
                    'raw_row'             => ['pdf_line' => $joined],
                ];
            }
        }

        if ($parsedRows === []) {
            throw new RuntimeException('Kunde inte hitta några transaktionsrader i text-PDF:en.');
        }

        return [
            'source_type'             => 'PDF_TEXT',
            'sub_profile'             => 'SKANDIABANKEN_BANK',
            'institution'             => 'Skandiabanken',
            'detected_account_number' => $detectedAccount,
            'closing_balance_sek'     => $closingBalanceSek,
            'closing_balance_date'    => $closingBalanceDate,
            'rows'                    => $parsedRows,
        ];
    }

    /**
     * Försöker hitta kontonummer eller maskat kortnummer i metadata-rader
     * (t.ex. A1="Kontonummer", B1="9150-443.374-4" eller "Kontonummer: 9159-123.456-4").
     *
     * @param list<string> $row
     */
    private function detectAccountNumberInRow(array $row): ?string
    {
        $cells = array_values($row);
        $count = count($cells);

        // 1. Cellpar: kolumn A = "Kontonummer" / "Kontonr" och kolumn B = "9150-443.374-4"
        for ($idx = 0; $idx < $count - 1; $idx++) {
            $labelNorm = BankRowNormalizer::normalizeHeader(rtrim((string) $cells[$idx], ':- '));
            if (in_array($labelNorm, ['kontonummer', 'kontonr', 'konto', 'kortnummer', 'kortnr'], true)) {
                $nextVal = trim((string) $cells[$idx + 1]);
                if ($nextVal !== '' && preg_match('/[0-9][0-9\s.\-]{4,24}[0-9]/', $nextVal, $m) === 1) {
                    return trim($m[0]);
                }
            }
        }

        // 2. Enskild cell med etikett + värde (t.ex. "Kontonummer: 9159-123.456-4")
        foreach ($cells as $cell) {
            $cellStr = trim((string) $cell);
            if ($cellStr === '') {
                continue;
            }
            if (preg_match('/(?:kontonr|kontonummer|konto|kortnummer|kort)\s*[:\-]?\s*([0-9][0-9\s.\-]{5,22}[0-9])/iu', $cellStr, $m) === 1) {
                return trim($m[1]);
            }
        }

        // 3. Hoppa över rader som börjar med Period/Datum/Från/Till innan fristående mönster kollas
        foreach ($cells as $cell) {
            $trimmed = trim((string) $cell);
            if ($trimmed !== '') {
                $firstLower = mb_strtolower($trimmed, 'UTF-8');
                if (
                    str_starts_with($firstLower, 'period')
                    || str_starts_with($firstLower, 'datum')
                    || str_starts_with($firstLower, 'från')
                    || str_starts_with($firstLower, 'till')
                ) {
                    return null;
                }
                break;
            }
        }

        // 4. Svenskt clearing+kontonummer fristående i tidig metarad (undvik ISO-datum 2026-12-01)
        foreach ($cells as $cell) {
            $cellStr = trim((string) $cell);
            if ($cellStr === '' || preg_match('/^\d{4}-\d{2}-\d{2}/', $cellStr) === 1) {
                continue;
            }
            if (preg_match('/\b(\d{4}[\s\-]\d{2,4}[\s.\-]?\d{3,4}(?:[\s.\-]?\d{1,4})?)\b/', $cellStr, $m) === 1) {
                return trim($m[1]);
            }
        }

        return null;
    }

    /**
     * @return array<string, string> normalized_header => canonical_field
     */
    private function loadAliases(?int $familyId): array
    {
        $map = self::DEFAULT_ALIASES;
        if ($this->pdo === null) {
            return $map;
        }

        try {
            $sql = "SELECT source_header, canonical_field, family_id
                    FROM column_header_aliases
                    WHERE is_active = 1
                      AND source_profile IN ('SKANDIABANKEN_BANK', 'SKANDIABANKEN_CREDIT_CARD')";
            $params = [];
            if ($familyId !== null) {
                $sql .= ' AND (family_id IS NULL OR family_id = :fid)';
                $params[':fid'] = $familyId;
            } else {
                $sql .= ' AND family_id IS NULL';
            }
            $sql .= ' ORDER BY CASE WHEN family_id IS NULL THEN 0 ELSE 1 END ASC';

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $row) {
                $norm = BankRowNormalizer::normalizeHeader((string) $row['source_header']);
                if ($norm !== '') {
                    $map[$norm] = (string) $row['canonical_field'];
                }
            }
        } catch (\Throwable) {
            // Fall tillbaka på inbyggda alias om tabellen saknas i isolerade enhetstester
        }

        return $map;
    }

    /**
     * @param list<string> $headers
     * @param list<string> $row
     * @return array<string, string>
     */
    private function buildAssocRawRow(array $headers, array $row): array
    {
        $assoc = [];
        foreach ($row as $idx => $val) {
            $key = isset($headers[$idx]) && trim($headers[$idx]) !== ''
                ? trim($headers[$idx])
                : ('col_' . ($idx + 1));
            $assoc[$key] = $val;
        }
        return $assoc;
    }
}
