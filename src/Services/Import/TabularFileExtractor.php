<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use MinEkonomi\Core\PiiScrubber;
use RuntimeException;

/**
 * Enhetlig filavkodare i ren PHP (0 vendor/-beroenden) för Fas 1.4.5:
 * - CSV / TXT (auto-strippar UTF-8 BOM, konverterar UTF-16 / Windows-1252 / ISO-8859-1 -> UTF-8,
 *   auto-detekterar avgränsare ; / , / \t)
 * - XLSX / XLSM (via befintlig XlsxReader)
 * - Text-PDF (via inbyggd zlib FlateDecode)
 *
 * Returnerar ett enhetligt råtabellobjekt med 0-baserat `row_index`.
 */
final class TabularFileExtractor
{
    /**
     * @return array{
     *   file_kind: string,
     *   filename_clean: string,
     *   delimiter: ?string,
     *   sheet_names: list<string>,
     *   active_sheet: ?string,
     *   rows: list<array{row_index: int, cells: list<string>}>,
     *   total_rows_in_file: int,
     *   file_hash_sha256: ?string,
     *   footer_lines: list<string>,
     *   page_count: int
     * }
     */
    public function extract(string $filePath, string $originalFilename): array
    {
        if (!is_file($filePath)) {
            throw new RuntimeException('Den uppladdade filen kunde inte läsas.');
        }

        $safeFilename = mb_substr(PiiScrubber::scrubString(basename($originalFilename)), 0, 255);
        $fileHash = hash_file('sha256', $filePath) ?: null;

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
            return $this->extractXlsx($filePath, $safeFilename, $fileHash);
        }

        if ($ext === 'pdf') {
            return $this->extractTextPdf($filePath, $safeFilename, $fileHash);
        }

        if ($ext === 'csv' || $ext === 'txt') {
            return $this->extractCsv($filePath, $safeFilename, $fileHash);
        }

        throw new RuntimeException(sprintf('Filformatet ".%s" stöds inte. Använd .csv, .xlsx, .xlsm eller text-.pdf.', $ext));
    }

    /**
     * @return array<string, mixed>
     */
    private function extractCsv(string $filePath, string $safeFilename, ?string $fileHash): array
    {
        $parsed = BankRowNormalizer::parseCsvFile($filePath);
        $rawRows = $parsed['rows'] ?? [];
        if ($rawRows === []) {
            throw new RuntimeException('CSV-filen innehåller inga läsbara rader.');
        }

        $rows = [];
        $idx = 0;
        foreach ($rawRows as $cells) {
            $rows[] = [
                'row_index' => $idx++,
                'cells'     => array_values(array_map(static fn ($c): string => trim(BankRowNormalizer::stripBom((string) $c)), $cells)),
            ];
        }

        return [
            'file_kind'          => 'CSV',
            'filename_clean'     => $safeFilename,
            'delimiter'          => (string) ($parsed['delimiter'] ?? ';'),
            'sheet_names'        => [],
            'active_sheet'       => null,
            'rows'               => $rows,
            'total_rows_in_file' => count($rows),
            'file_hash_sha256'   => $fileHash,
            'footer_lines'       => [],
            'page_count'         => 1,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractXlsx(string $filePath, string $safeFilename, ?string $fileHash): array
    {
        $reader = new XlsxReader($filePath);
        $sheetNames = $reader->getSheetNames();
        if ($sheetNames === []) {
            throw new RuntimeException('Excel-filen innehåller inga arbetsblad.');
        }

        $bestSheet = $sheetNames[0];
        $bestByLetter = [];

        foreach ($sheetNames as $name) {
            $byLetter = $reader->readSheetRowsByColumnLetter($name);
            if (count($byLetter) > count($bestByLetter)) {
                $bestByLetter = $byLetter;
                $bestSheet = $name;
            }
        }

        if ($bestByLetter === []) {
            throw new RuntimeException('Excel-filen innehåller inga läsbara rader.');
        }

        $rows = [];
        $idx = 0;
        foreach ($bestByLetter as $rowMap) {
            $maxCol = -1;
            $indexed = [];
            foreach ($rowMap as $colLetter => $val) {
                $cIdx = XlsxReader::columnLetterToIndex((string) $colLetter);
                $indexed[$cIdx] = trim((string) $val);
                if ($cIdx > $maxCol) {
                    $maxCol = $cIdx;
                }
            }
            if ($maxCol < 0) {
                continue;
            }
            $dense = [];
            $hasContent = false;
            for ($c = 0; $c <= $maxCol; $c++) {
                $cellVal = $indexed[$c] ?? '';
                if ($cellVal !== '') {
                    $hasContent = true;
                }
                $dense[] = $cellVal;
            }
            if ($hasContent) {
                $rows[] = [
                    'row_index' => $idx++,
                    'cells'     => $dense,
                ];
            }
        }

        if ($rows === []) {
            throw new RuntimeException('Excel-filen innehåller inga ifyllda rader.');
        }

        return [
            'file_kind'          => 'XLSX',
            'filename_clean'     => $safeFilename,
            'delimiter'          => null,
            'sheet_names'        => $sheetNames,
            'active_sheet'       => $bestSheet,
            'rows'               => $rows,
            'total_rows_in_file' => count($rows),
            'file_hash_sha256'   => $fileHash,
            'footer_lines'       => [],
            'page_count'         => 1,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractTextPdf(string $filePath, string $safeFilename, ?string $fileHash): array
    {
        $doc = (new PdfTextExtractor())->extractStructuredDocument($filePath);

        return [
            'file_kind'          => 'PDF_TEXT',
            'filename_clean'     => $safeFilename,
            'delimiter'          => null,
            'sheet_names'        => [],
            'active_sheet'       => null,
            'rows'               => $doc['rows'],
            'total_rows_in_file' => count($doc['rows']),
            'file_hash_sha256'   => $fileHash,
            'footer_lines'       => $doc['footer_lines'],
            'page_count'         => $doc['page_count'],
        ];
    }
}
