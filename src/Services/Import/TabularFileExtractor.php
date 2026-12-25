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
     *   file_hash_sha256: ?string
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
                'cells'     => array_values(array_map(static fn ($c): string => trim((string) $c), $cells)),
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
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractTextPdf(string $filePath, string $safeFilename, ?string $fileHash): array
    {
        if (!extension_loaded('zlib')) {
            throw new RuntimeException('PHP-tillägget zlib krävs för att läsa text-PDF.');
        }

        $content = @file_get_contents($filePath);
        if ($content === false || !str_starts_with($content, '%PDF')) {
            throw new RuntimeException('Filen är inte en giltig PDF.');
        }

        $textChunks = [];
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $content, $matches)) {
            foreach ($matches[1] as $streamData) {
                $decoded = @gzuncompress($streamData);
                if ($decoded === false) {
                    $decoded = @gzinflate($streamData);
                }
                $candidate = is_string($decoded) ? $decoded : $streamData;
                if (str_contains($candidate, 'Tj') || str_contains($candidate, 'TJ')) {
                    $textChunks[] = $this->extractPdfTextOperators($candidate);
                }
            }
        }

        $fullText = trim(implode("\n", array_filter($textChunks)));
        if ($fullText === '') {
            throw new RuntimeException(
                'PDF-filen saknar maskinläsbar text (troligen en skannad bild-PDF). Använd CSV/XLSX eller AI Vision/OCR (Fas 1.5).'
            );
        }

        $lines = preg_split('/\r?\n/', $fullText) ?: [];
        $rows = [];
        $idx = 0;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            // Dela typiska kontoutdragsrader i kolumner om 2+ mellanslag eller tabb separerar fälten
            if (preg_match('/^(\d{4}-\d{2}-\d{2})\s+(.+?)\s+([−\-+]?\d[\d\s\x{00A0}]*[,.]\d{2})(?:\s+([−\-+]?\d[\d\s\x{00A0}]*[,.]\d{2}))?$/u', $trimmed, $m) === 1) {
                $cells = [$m[1], trim($m[2]), trim($m[3])];
                if (isset($m[4]) && trim($m[4]) !== '') {
                    $cells[] = trim($m[4]);
                }
            } else {
                $split = preg_split('/\t+|\s{2,}/u', $trimmed);
                $cells = is_array($split) ? array_values(array_map('trim', $split)) : [$trimmed];
            }

            $rows[] = [
                'row_index' => $idx++,
                'cells'     => $cells,
            ];
        }

        if ($rows === []) {
            throw new RuntimeException('Kunde inte extrahera några textrader ur PDF-filen.');
        }

        return [
            'file_kind'          => 'PDF_TEXT',
            'filename_clean'     => $safeFilename,
            'delimiter'          => null,
            'sheet_names'        => [],
            'active_sheet'       => null,
            'rows'               => $rows,
            'total_rows_in_file' => count($rows),
            'file_hash_sha256'   => $fileHash,
        ];
    }

    private function extractPdfTextOperators(string $stream): string
    {
        $lines = [];
        if (preg_match_all('/\(([^()]*)\)\s*Tj|\[(.*?)\]\s*TJ/s', $stream, $matches, PREG_SET_ORDER)) {
            $current = [];
            foreach ($matches as $m) {
                if ($m[1] !== '') {
                    $current[] = $this->unescapePdfString($m[1]);
                } elseif (!empty($m[2])) {
                    if (preg_match_all('/\(([^()]*)\)/', $m[2], $inner)) {
                        $current[] = implode('', array_map([$this, 'unescapePdfString'], $inner[1]));
                    }
                }
            }
            if ($current !== []) {
                $lines[] = implode(' ', $current);
            }
        }
        return implode("\n", $lines);
    }

    private function unescapePdfString(string $str): string
    {
        return str_replace(['\\(', '\\)', '\\\\', '\\n', '\\r', '\\t'], ['(', ')', '\\', "\n", "\r", "\t"], $str);
    }
}
