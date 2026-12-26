<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Reports;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use MinEkonomi\Services\Import\PdfTextExtractor;
use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Ren PHP 8.2+ multiformat-extraktor för kvartalsrapporter (0 vendor/-beroenden):
 *  - .pdf  -> återanvänder Min Ekonomis PdfTextExtractor (ObjStm, ToUnicode CMap, ASCII85, FlateDecode)
 *  - .docx -> ZipArchive + DOMDocument (stycken & Markdown-tabeller)
 *  - .xlsx -> ZipArchive + SimpleXMLElement (kalkylblad -> Markdown-tabeller)
 *  - .pptx -> ZipArchive + DOMDocument (slides sorterade numeriskt)
 *  - .doc / .xls / .ppt -> bästa-förmåga-extraktion + tydlig notis
 *  - .html / .htm -> rensad text med bevarade radbrytningar och tabellrader
 *  - .md / .txt -> ren UTF-8-text
 */
final class ReportTextExtractor
{
    private const MAX_OUTPUT_BYTES = 2000000;

    /**
     * @return array{text: string, warnings: list<string>, charCount: int}
     */
    public function extract(string $filePath, string $extension): array
    {
        if (!is_file($filePath)) {
            throw new RuntimeException('Kunde inte läsa uppladdad rapportfil från lagring.');
        }

        $ext = strtolower(ltrim($extension, '.'));
        $warnings = [];
        $text = '';

        try {
            $text = match ($ext) {
                'pdf'         => $this->extractPdf($filePath, $warnings),
                'docx'        => $this->extractDocx($filePath, $warnings),
                'xlsx'        => $this->extractXlsx($filePath, $warnings),
                'pptx'        => $this->extractPptx($filePath, $warnings),
                'doc', 'xls', 'ppt' => $this->extractLegacyBinary($filePath, $ext, $warnings),
                'html', 'htm' => $this->extractHtml($filePath),
                'md', 'txt'   => $this->extractPlainText($filePath),
                default       => '',
            };
        } catch (\Throwable $e) {
            $warnings[] = 'Textextraktion misslyckades delvis (' . $e->getMessage() . '); originalfilen har sparats säkert.';
            $text = '';
        }

        $text = $this->normalizeUtf8Whitespace($text);
        if (strlen($text) > self::MAX_OUTPUT_BYTES) {
            $text = substr($text, 0, self::MAX_OUTPUT_BYTES) . "\n\n[... Trunkerad vid 2 MB maxgräns ...]";
            $warnings[] = 'Extraherad text trunkerades vid 2 MB.';
        }

        return [
            'text'      => $text,
            'warnings'  => $warnings,
            'charCount' => function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text),
        ];
    }

    /**
     * @param list<string> $warnings
     */
    private function extractPdf(string $filePath, array &$warnings): string
    {
        try {
            $extractor = new PdfTextExtractor();
            $lines = $extractor->extractLines($filePath);
            $text = implode("\n", $lines);
            if (trim($text) === '') {
                $warnings[] = 'PDF-filen gav ingen direkt läsbar text (t.ex. inskannad bild-PDF). Originalfilen är sparad säkert.';
            }
            return $text;
        } catch (RuntimeException $e) {
            $warnings[] = 'PDF-text kunde inte extraheras (' . $e->getMessage() . '). Originalfilen är sparad säkert.';
            return '';
        }
    }

    private function extractHtml(string $filePath): string
    {
        $raw = @file_get_contents($filePath);
        if (!is_string($raw) || trim($raw) === '') {
            return '';
        }

        $cleaned = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $raw) ?? $raw;
        $cleaned = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/<(br|\/p|\/div|\/tr|\/li|\/h[1-6])\b[^>]*>/i', "\n", $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/<\/(td|th)\b[^>]*>/i', ' | ', $cleaned) ?? $cleaned;
        $cleaned = strip_tags($cleaned);
        $decoded = html_entity_decode($cleaned, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map(
            static fn (string $line): string => trim(preg_replace('/[ \t]+/', ' ', $line) ?? $line),
            preg_split('/\r?\n/', $decoded) ?: []
        );
        return implode("\n", array_filter($lines, static fn (string $l): bool => $l !== ''));
    }

    private function extractPlainText(string $filePath): string
    {
        $raw = @file_get_contents($filePath);
        if (!is_string($raw)) {
            return '';
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        return $raw;
    }

    /**
     * @param list<string> $warnings
     */
    private function extractDocx(string $filePath, array &$warnings): string
    {
        if (!class_exists(ZipArchive::class)) {
            $warnings[] = 'PHP ZipArchive-tillägget saknas på servern; text kunde inte extraheras ur .docx.';
            return '';
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            $warnings[] = 'Kunde inte öppna .docx-arkivet som ZIP.';
            return '';
        }

        try {
            $xml = $zip->getFromName('word/document.xml');
            if ($xml === false || trim($xml) === '') {
                $warnings[] = 'word/document.xml saknades i .docx-filen.';
                return '';
            }
        } finally {
            $zip->close();
        }

        $dom = new DOMDocument();
        $prevUseErrors = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        if (!$loaded) {
            $warnings[] = 'Kunde inte tolka XML-strukturen i .docx-filen.';
            return '';
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $bodyNodes = $xpath->query('/w:document/w:body/*');
        if ($bodyNodes === false) {
            return '';
        }

        $blocks = [];
        foreach ($bodyNodes as $node) {
            if (!($node instanceof DOMElement)) {
                continue;
            }
            if ($node->localName === 'p') {
                $paraText = $this->extractDocxParagraphText($xpath, $node);
                if ($paraText !== '') {
                    $blocks[] = $paraText;
                }
            } elseif ($node->localName === 'tbl') {
                $mdTable = $this->extractDocxTableMarkdown($xpath, $node);
                if ($mdTable !== '') {
                    $blocks[] = $mdTable;
                }
            }
        }

        return implode("\n\n", $blocks);
    }

    private function extractDocxParagraphText(DOMXPath $xpath, DOMNode $pNode): string
    {
        $parts = [];
        $nodes = $xpath->query('.//w:t | .//w:tab | .//w:br', $pNode);
        if ($nodes === false) {
            return '';
        }
        foreach ($nodes as $n) {
            if (!($n instanceof DOMElement)) {
                continue;
            }
            if ($n->localName === 'tab') {
                $parts[] = ' ';
            } elseif ($n->localName === 'br') {
                $parts[] = "\n";
            } else {
                $parts[] = $n->textContent;
            }
        }
        $line = trim(preg_replace('/[ \t]+/', ' ', implode('', $parts)) ?? '');
        if ($line === '') {
            return '';
        }

        $styleNodes = $xpath->query('./w:pPr/w:pStyle/@w:val', $pNode);
        if ($styleNodes !== false && $styleNodes->length > 0) {
            $styleVal = (string) ($styleNodes->item(0)?->nodeValue ?? '');
            if (preg_match('/^(Heading|Rubrik)\s*([1-3])/i', $styleVal, $m) === 1) {
                return str_repeat('#', (int) $m[2]) . ' ' . $line;
            }
        }

        $numPr = $xpath->query('./w:pPr/w:numPr', $pNode);
        if ($numPr !== false && $numPr->length > 0) {
            return '- ' . $line;
        }

        return $line;
    }

    private function extractDocxTableMarkdown(DOMXPath $xpath, DOMNode $tblNode): string
    {
        $trNodes = $xpath->query('./w:tr', $tblNode);
        if ($trNodes === false || $trNodes->length === 0) {
            return '';
        }

        $rows = [];
        foreach ($trNodes as $tr) {
            $tcNodes = $xpath->query('./w:tc', $tr);
            if ($tcNodes === false) {
                continue;
            }
            $cells = [];
            $hasContent = false;
            foreach ($tcNodes as $tc) {
                $pNodes = $xpath->query('.//w:p', $tc);
                $cellParts = [];
                if ($pNodes !== false) {
                    foreach ($pNodes as $p) {
                        $txt = $this->extractDocxParagraphText($xpath, $p);
                        if ($txt !== '') {
                            $cellParts[] = $txt;
                        }
                    }
                }
                $cellText = trim(str_replace(["\r", "\n", '|'], [' ', ' ', '/'], implode(' ', $cellParts)));
                if ($cellText !== '') {
                    $hasContent = true;
                }
                $cells[] = $cellText;
            }
            if ($hasContent) {
                $rows[] = $cells;
            }
        }

        return $this->rowsToMarkdownTable($rows);
    }

    /**
     * @param list<string> $warnings
     */
    private function extractXlsx(string $filePath, array &$warnings): string
    {
        if (!class_exists(ZipArchive::class)) {
            $warnings[] = 'PHP ZipArchive-tillägget saknas på servern; text kunde inte extraheras ur .xlsx.';
            return '';
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            $warnings[] = 'Kunde inte öppna .xlsx-arkivet som ZIP.';
            return '';
        }

        try {
            $sharedStrings = $this->parseXlsxSharedStrings($zip);
            $sheets = $this->resolveXlsxSheets($zip);
            if ($sheets === []) {
                $warnings[] = 'Inga kalkylblad hittades i .xlsx-filen.';
                return '';
            }

            $sections = [];
            foreach ($sheets as $sheetMeta) {
                $xmlStr = $zip->getFromName($sheetMeta['path']);
                if ($xmlStr === false || trim($xmlStr) === '') {
                    continue;
                }
                $rows = $this->parseXlsxWorksheet($xmlStr, $sharedStrings);
                if ($rows === []) {
                    continue;
                }
                $md = $this->rowsToMarkdownTable($rows);
                if ($md !== '') {
                    $sections[] = '## ' . $sheetMeta['name'] . "\n\n" . $md;
                }
            }

            return implode("\n\n", $sections);
        } finally {
            $zip->close();
        }
    }

    /**
     * @return list<string>
     */
    private function parseXlsxSharedStrings(ZipArchive $zip): array
    {
        $xmlStr = $zip->getFromName('xl/sharedStrings.xml');
        if ($xmlStr === false || trim($xmlStr) === '') {
            return [];
        }

        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlStr, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($xml === false) {
            return [];
        }

        $strings = [];
        foreach ($xml->si as $si) {
            if (isset($si->t)) {
                $strings[] = (string) $si->t;
            } else {
                $parts = [];
                foreach ($si->r as $run) {
                    $parts[] = (string) ($run->t ?? '');
                }
                $strings[] = implode('', $parts);
            }
        }

        return $strings;
    }

    /**
     * @return list<array{name: string, path: string}>
     */
    private function resolveXlsxSheets(ZipArchive $zip): array
    {
        $relsMap = [];
        $relsStr = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($relsStr !== false && trim($relsStr) !== '') {
            $prev = libxml_use_internal_errors(true);
            $relsXml = simplexml_load_string($relsStr, SimpleXMLElement::class, LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            if ($relsXml !== false) {
                foreach ($relsXml->Relationship as $rel) {
                    $id = (string) ($rel['Id'] ?? '');
                    $target = ltrim((string) ($rel['Target'] ?? ''), '/');
                    if ($id !== '' && $target !== '') {
                        $relsMap[$id] = str_starts_with($target, 'xl/') ? $target : ('xl/' . $target);
                    }
                }
            }
        }

        $sheets = [];
        $wbStr = $zip->getFromName('xl/workbook.xml');
        if ($wbStr !== false && trim($wbStr) !== '') {
            $prev = libxml_use_internal_errors(true);
            $wbXml = simplexml_load_string($wbStr, SimpleXMLElement::class, LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            if ($wbXml !== false && isset($wbXml->sheets->sheet)) {
                $idx = 1;
                foreach ($wbXml->sheets->sheet as $sh) {
                    $name = trim((string) ($sh['name'] ?? ("Blad {$idx}")));
                    $rAttrs = $sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                    $rid = $rAttrs !== null ? (string) ($rAttrs['id'] ?? '') : '';
                    $path = ($rid !== '' && isset($relsMap[$rid]))
                        ? $relsMap[$rid]
                        : "xl/worksheets/sheet{$idx}.xml";
                    $sheets[] = ['name' => $name, 'path' => $path];
                    $idx++;
                }
            }
        }

        if ($sheets === []) {
            $found = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->getNameIndex($i);
                if (is_string($entry) && preg_match('/^xl\/worksheets\/sheet(\d+)\.xml$/i', $entry, $m) === 1) {
                    $found[(int) $m[1]] = $entry;
                }
            }
            ksort($found);
            foreach ($found as $num => $path) {
                $sheets[] = ['name' => "Blad {$num}", 'path' => $path];
            }
        }

        return $sheets;
    }

    /**
     * @param list<string> $sharedStrings
     * @return list<list<string>>
     */
    private function parseXlsxWorksheet(string $xmlStr, array $sharedStrings): array
    {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlStr, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($xml === false || !isset($xml->sheetData->row)) {
            return [];
        }

        $rows = [];
        foreach ($xml->sheetData->row as $rowEl) {
            $cellsByIdx = [];
            $maxCol = -1;
            $hasContent = false;
            $seqIdx = 0;

            foreach ($rowEl->c as $cell) {
                $ref = (string) ($cell['r'] ?? '');
                $colIdx = $this->excelRefToColIndex($ref);
                if ($colIdx < 0) {
                    $colIdx = $seqIdx;
                }
                $seqIdx = $colIdx + 1;

                $type = (string) ($cell['t'] ?? '');
                $val = '';
                if ($type === 's') {
                    $val = $sharedStrings[(int) ($cell->v ?? -1)] ?? '';
                } elseif ($type === 'inlineStr') {
                    if (isset($cell->is->t)) {
                        $val = (string) $cell->is->t;
                    } elseif (isset($cell->is->r)) {
                        $parts = [];
                        foreach ($cell->is->r as $r) {
                            $parts[] = (string) ($r->t ?? '');
                        }
                        $val = implode('', $parts);
                    }
                } elseif ($type === 'b') {
                    $val = ((string) ($cell->v ?? '0')) === '1' ? 'TRUE' : 'FALSE';
                } else {
                    $val = (string) ($cell->v ?? '');
                }

                $clean = trim(str_replace(["\r", "\n", '|'], [' ', ' ', '/'], $val));
                if ($clean !== '') {
                    $hasContent = true;
                    $cellsByIdx[$colIdx] = $clean;
                    if ($colIdx > $maxCol) {
                        $maxCol = $colIdx;
                    }
                }
            }

            if (!$hasContent || $maxCol < 0) {
                continue;
            }

            $cappedMax = min($maxCol, 40);
            $rowArr = [];
            for ($c = 0; $c <= $cappedMax; $c++) {
                $rowArr[] = $cellsByIdx[$c] ?? '';
            }
            $rows[] = $rowArr;
        }

        return $rows;
    }

    private function excelRefToColIndex(string $cellRef): int
    {
        if (preg_match('/^([A-Z]+)\d+$/i', $cellRef, $m) !== 1) {
            return -1;
        }
        $letters = strtoupper($m[1]);
        $idx = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $idx = ($idx * 26) + (ord($letters[$i]) - ord('A') + 1);
        }
        return $idx - 1;
    }

    /**
     * @param list<string> $warnings
     */
    private function extractPptx(string $filePath, array &$warnings): string
    {
        if (!class_exists(ZipArchive::class)) {
            $warnings[] = 'PHP ZipArchive-tillägget saknas på servern; text kunde inte extraheras ur .pptx.';
            return '';
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            $warnings[] = 'Kunde inte öppna .pptx-arkivet som ZIP.';
            return '';
        }

        try {
            $slideEntries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (is_string($name) && preg_match('/^ppt\/slides\/slide(\d+)\.xml$/i', $name, $m) === 1) {
                    $slideEntries[(int) $m[1]] = $name;
                }
            }
            ksort($slideEntries);

            if ($slideEntries === []) {
                $warnings[] = 'Inga presentationsbilder (slides) hittades i .pptx-filen.';
                return '';
            }

            $sections = [];
            foreach ($slideEntries as $slideNum => $entryPath) {
                $xml = $zip->getFromName($entryPath);
                if ($xml === false || trim($xml) === '') {
                    continue;
                }
                $slideText = $this->parsePptxSlideXml($xml);
                if ($slideText !== '') {
                    $sections[] = "## Bild {$slideNum}\n\n" . $slideText;
                }
            }

            return implode("\n\n", $sections);
        } finally {
            $zip->close();
        }
    }

    private function parsePptxSlideXml(string $xml): string
    {
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return '';
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $xpath->registerNamespace('p', 'http://schemas.openxmlformats.org/presentationml/2006/main');

        $blocks = [];
        $shapes = $xpath->query('//p:sp');
        if ($shapes !== false) {
            foreach ($shapes as $sp) {
                $isTitle = false;
                $phTypes = $xpath->query('.//p:ph/@type', $sp);
                if ($phTypes !== false && $phTypes->length > 0) {
                    $phVal = strtolower((string) ($phTypes->item(0)?->nodeValue ?? ''));
                    $isTitle = in_array($phVal, ['title', 'ctrtitle', 'subtitle'], true);
                }

                $pNodes = $xpath->query('.//a:txBody/a:p', $sp);
                if ($pNodes === false) {
                    continue;
                }
                $lines = [];
                foreach ($pNodes as $p) {
                    $tNodes = $xpath->query('.//a:t', $p);
                    if ($tNodes === false) {
                        continue;
                    }
                    $parts = [];
                    foreach ($tNodes as $t) {
                        $parts[] = $t->textContent;
                    }
                    $line = trim(preg_replace('/[ \t]+/', ' ', implode('', $parts)) ?? '');
                    if ($line === '') {
                        continue;
                    }
                    $lines[] = ($isTitle && $lines === []) ? ('### ' . $line) : ('- ' . $line);
                }
                if ($lines !== []) {
                    $blocks[] = implode("\n", $lines);
                }
            }
        }

        $tables = $xpath->query('//a:tbl');
        if ($tables !== false) {
            foreach ($tables as $tbl) {
                $trNodes = $xpath->query('./a:tr', $tbl);
                if ($trNodes === false) {
                    continue;
                }
                $rows = [];
                foreach ($trNodes as $tr) {
                    $tcNodes = $xpath->query('./a:tc', $tr);
                    if ($tcNodes === false) {
                        continue;
                    }
                    $cells = [];
                    $hasContent = false;
                    foreach ($tcNodes as $tc) {
                        $tNodes = $xpath->query('.//a:t', $tc);
                        $parts = [];
                        if ($tNodes !== false) {
                            foreach ($tNodes as $t) {
                                $parts[] = $t->textContent;
                            }
                        }
                        $cellVal = trim(str_replace(["\r", "\n", '|'], [' ', ' ', '/'], implode(' ', $parts)));
                        if ($cellVal !== '') {
                            $hasContent = true;
                        }
                        $cells[] = $cellVal;
                    }
                    if ($hasContent) {
                        $rows[] = $cells;
                    }
                }
                $md = $this->rowsToMarkdownTable($rows);
                if ($md !== '') {
                    $blocks[] = $md;
                }
            }
        }

        return implode("\n\n", $blocks);
    }

    /**
     * @param list<string> $warnings
     */
    private function extractLegacyBinary(string $filePath, string $ext, array &$warnings): string
    {
        $bytes = @file_get_contents($filePath);
        if ($bytes === false || $bytes === '') {
            $warnings[] = "Äldre binärformat (.{$ext}): originalfilen är sparad säkert men kräver konvertering till .pdf/.docx/.xlsx/.pptx inför AI-analys.";
            return '';
        }

        $chunks = [];
        if (preg_match_all('/(?:[\x20-\x7E\xC0-\xFF]\x00){6,}/', $bytes, $utf16Matches)) {
            foreach ($utf16Matches[0] as $raw) {
                $converted = function_exists('mb_convert_encoding')
                    ? @mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE')
                    : '';
                if (is_string($converted)) {
                    $clean = trim(preg_replace('/\s+/', ' ', $converted) ?? '');
                    if (strlen($clean) >= 6 && preg_match('/[A-Za-zÅÄÖåäö0-9]{3,}/u', $clean) === 1) {
                        $chunks[] = $clean;
                    }
                }
            }
        }

        if (count($chunks) < 10 && preg_match_all('/[\x20-\x7E\xC0-\xFF]{8,}/', $bytes, $asciiMatches)) {
            foreach ($asciiMatches[0] as $raw) {
                $converted = function_exists('mb_convert_encoding')
                    ? @mb_convert_encoding($raw, 'UTF-8', 'Windows-1252')
                    : $raw;
                if (is_string($converted)) {
                    $clean = trim(preg_replace('/\s+/', ' ', $converted) ?? '');
                    if (strlen($clean) >= 8 && preg_match('/[A-Za-zÅÄÖåäö]{3,}/u', $clean) === 1) {
                        $chunks[] = $clean;
                    }
                }
            }
        }

        $uniqueChunks = array_values(array_unique($chunks));
        $warnings[] = "Äldre binärformat (.{$ext}): originalfilen är sparad säkert. För högsta precision vid AI-analys rekommenderas .pdf, .docx, .xlsx eller .pptx.";

        $header = "[Notis: Äldre binärformat (.{$ext}) — automatisk textextraktion enligt bästa förmåga]";
        if ($uniqueChunks === []) {
            return $header;
        }
        return $header . "\n\n" . implode("\n", array_slice($uniqueChunks, 0, 2000));
    }

    /**
     * @param list<list<string>> $rows
     */
    private function rowsToMarkdownTable(array $rows): string
    {
        if ($rows === []) {
            return '';
        }

        $colCount = 0;
        foreach ($rows as $r) {
            if (count($r) > $colCount) {
                $colCount = count($r);
            }
        }
        if ($colCount === 0) {
            return '';
        }

        $padRow = static function (array $r) use ($colCount): string {
            $padded = [];
            for ($i = 0; $i < $colCount; $i++) {
                $padded[] = $r[$i] ?? '';
            }
            return '| ' . implode(' | ', $padded) . ' |';
        };

        $lines = [$padRow($rows[0]), '| ' . implode(' | ', array_fill(0, $colCount, '---')) . ' |'];
        for ($i = 1; $i < count($rows); $i++) {
            $lines[] = $padRow($rows[$i]);
        }

        return implode("\n", $lines);
    }

    private function normalizeUtf8Whitespace(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $clean = str_replace(["\r\n", "\r"], "\n", $text);
        $clean = preg_replace('/\n{3,}/', "\n\n", $clean) ?? $clean;
        return trim($clean);
    }
}
