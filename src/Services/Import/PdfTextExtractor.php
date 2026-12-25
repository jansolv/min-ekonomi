<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use RuntimeException;

/**
 * Ren PHP-extraktor för digitala text-PDF:er (0 vendor/-beroenden, kräver enbart zlib).
 *
 * Stöder moderna svenska bank-PDF:er (t.ex. Skandiabanken kontoutdrag & kreditkortsfakturor):
 * - Filter: /FlateDecode (både /Filter /FlateDecode och array [/FlateDecode]),
 *   /ASCII85Decode + /FlateDecode, /ASCIIHexDecode samt kortnamn (/Fl, /A85, /AHx)
 * - Prediktorer: PNG (/Predictor >= 10, None/Sub/Up/Average/Paeth) och TIFF Predictor 2
 * - PDF 1.5+ komprimerade objektströmmar (/Type /ObjStm)
 * - /ToUnicode CMap (begincodespacerange, beginbfchar, beginbfrange inkl. array-form) -> UTF-8
 * - /Encoding (/WinAnsiEncoding + /Differences) samt oktala escapes (\345, \344, \366)
 * - Textoperatorer: BT/ET, Tf, q/Q/cm, Tm, Td, TD, T*, TL, Tj, TJ, ' och "
 * - X/Y-koordinatrekonstruktion för tabellrader och kolumner (Y-tolerans ±2.0 pt)
 * - Bakåtkompatibel fallback för minimala PDF:er utan /Type /Page-objekt.
 */
final class PdfTextExtractor
{
    private const NO_TEXT_ERROR = 'PDF-filen saknar maskinläsbar text (troligen en skannad bild-PDF). Använd CSV/XLSX eller AI Vision/OCR (Fas 1.5).';

    /** @var array<int, string> WinAnsi 0x80–0x9F till Unicode-kodpunkter */
    private const WIN_ANSI_EXT = [
        0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E,
        0x85 => 0x2026, 0x86 => 0x2020, 0x87 => 0x2021, 0x88 => 0x02C6,
        0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152,
        0x8E => 0x017D, 0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201C,
        0x94 => 0x201D, 0x95 => 0x2022, 0x96 => 0x2013, 0x97 => 0x2014,
        0x98 => 0x02DC, 0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A,
        0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178,
    ];

    /** @var array<string, int> Vanliga Adobe-glyphnamn för /Differences (svenska/ekonomi) */
    private const GLYPH_NAME_MAP = [
        'space' => 0x20, 'exclam' => 0x21, 'quotedbl' => 0x22, 'numbersign' => 0x23,
        'dollar' => 0x24, 'percent' => 0x25, 'ampersand' => 0x26, 'quotesingle' => 0x27,
        'parenleft' => 0x28, 'parenright' => 0x29, 'asterisk' => 0x2A, 'plus' => 0x2B,
        'comma' => 0x2C, 'hyphen' => 0x2D, 'minus' => 0x2212, 'period' => 0x2E,
        'slash' => 0x2F, 'colon' => 0x3A, 'semicolon' => 0x3B, 'less' => 0x3C,
        'equal' => 0x3D, 'greater' => 0x3E, 'question' => 0x3F, 'at' => 0x40,
        'endash' => 0x2013, 'emdash' => 0x2014, 'Euro' => 0x20AC, 'sterling' => 0x00A3,
        'currency' => 0x00A4, 'section' => 0x00A7, 'degree' => 0x00B0,
        'Agrave' => 0x00C0, 'Aacute' => 0x00C1, 'Acircumflex' => 0x00C2, 'Atilde' => 0x00C3,
        'Adieresis' => 0x00C4, 'Aring' => 0x00C5, 'AE' => 0x00C6, 'Ccedilla' => 0x00C7,
        'Egrave' => 0x00C8, 'Eacute' => 0x00C9, 'Edieresis' => 0x00CB, 'Ograve' => 0x00D2,
        'Oacute' => 0x00D3, 'Odieresis' => 0x00D6, 'Oslash' => 0x00D8, 'Udieresis' => 0x00DC,
        'agrave' => 0x00E0, 'aacute' => 0x00E1, 'acircumflex' => 0x00E2, 'atilde' => 0x00E3,
        'adieresis' => 0x00E4, 'aring' => 0x00E5, 'ae' => 0x00E6, 'ccedilla' => 0x00E7,
        'egrave' => 0x00E8, 'eacute' => 0x00E9, 'edieresis' => 0x00EB, 'ograve' => 0x00F2,
        'oacute' => 0x00F3, 'odieresis' => 0x00F6, 'oslash' => 0x00F8, 'udieresis' => 0x00FC,
        'nbspace' => 0x00A0, 'nonbreakingspace' => 0x00A0, 'germandbls' => 0x00DF,
    ];

    /** @var array<int, array{dict: string, raw_stream: ?string, body: string}> */
    private array $objects = [];

    /** @var array<int, array{cmap: array<string, string>, code_lens: list<int>, is_two_byte: bool, diff_map: array<int, string>}> */
    private array $fontCache = [];

    /** @var array<string, string> Global CMap-fallback sammanslagen över alla /ToUnicode-objekt */
    private array $globalCmap = [];

    /** @var list<int> */
    private array $globalCodeLens = [];

    /**
     * Extraherar strukturerat dokument med tabellrader, separerade sidfotsrader och sidantal.
     * Sammanfogar radbrutna beskrivningar per sida och filtrerar bort upprepade sidrubriker,
     * sidnummer, sidfötter och avslutande lagtext.
     *
     * @return array{
     *   rows: list<array{row_index: int, cells: list<string>}>,
     *   footer_lines: list<string>,
     *   page_count: int
     * }
     */
    public function extractStructuredDocument(string $filePath): array
    {
        $parsed = $this->parsePdfStructured($filePath);
        $rawTableRows = $parsed['rows'];
        if ($rawTableRows === []) {
            throw new RuntimeException(self::NO_TEXT_ERROR);
        }

        $result = [];
        $idx = 0;
        foreach ($rawTableRows as $cells) {
            $cleaned = array_values(array_filter(
                array_map(static fn (string $c): string => trim(preg_replace('/[ \x{00A0}]+/u', ' ', $c) ?? $c), $cells),
                static fn (string $c): bool => $c !== ''
            ));
            if ($cleaned === []) {
                continue;
            }

            // Bakåtkompatibel regex-uppdelning när en rad består av en enda sammansatt cell
            if (count($cleaned) === 1) {
                $single = $cleaned[0];
                if (preg_match('/^(\d{4}-\d{2}-\d{2})\s+(.+?)\s+([−\-+]?\d[\d\s\x{00A0}]*[,.]\d{2})(?:\s+([−\-+]?\d[\d\s\x{00A0}]*[,.]\d{2}))?$/u', $single, $m) === 1) {
                    $splitCells = [$m[1], trim($m[2]), trim($m[3])];
                    if (isset($m[4]) && trim($m[4]) !== '') {
                        $splitCells[] = trim($m[4]);
                    }
                    $cleaned = $splitCells;
                } elseif (preg_match('/\t|\s{2,}/u', $single) === 1) {
                    $parts = preg_split('/\t+|\s{2,}/u', $single);
                    if (is_array($parts)) {
                        $cleaned = array_values(array_filter(array_map('trim', $parts), static fn (string $p): bool => $p !== ''));
                    }
                }
            }

            if ($cleaned !== []) {
                $result[] = [
                    'row_index' => $idx++,
                    'cells'     => $cleaned,
                ];
            }
        }

        if ($result === []) {
            throw new RuntimeException(self::NO_TEXT_ERROR);
        }

        return [
            'rows'         => $result,
            'footer_lines' => $parsed['footer_lines'],
            'page_count'   => $parsed['page_count'],
        ];
    }

    /**
     * Extraherar strukturerade tabellrader med 0-baserat row_index.
     *
     * @return list<array{row_index: int, cells: list<string>}>
     */
    public function extractTableRows(string $filePath): array
    {
        return $this->extractStructuredDocument($filePath)['rows'];
    }

    /**
     * Extraherar textrader (kolumner sammanfogade med mellanslag) för radbaserade parsrar.
     *
     * @return list<string>
     */
    public function extractLines(string $filePath): array
    {
        $tableRows = $this->extractTableRows($filePath);
        $lines = [];
        foreach ($tableRows as $row) {
            $line = trim(implode('  ', $row['cells']));
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    /**
     * @return array{rows: list<list<string>>, footer_lines: list<string>, page_count: int}
     */
    private function parsePdfStructured(string $filePath): array
    {
        if (!extension_loaded('zlib')) {
            throw new RuntimeException('PHP-tillägget zlib krävs för att läsa text-PDF.');
        }

        $content = @file_get_contents($filePath);
        if ($content === false || !is_string($content)) {
            throw new RuntimeException('PDF-filen kunde inte läsas.');
        }

        $headerSlice = substr($content, 0, 1024);
        if (!str_contains($headerSlice, '%PDF')) {
            throw new RuntimeException('Filen är inte en giltig PDF.');
        }

        $this->objects = [];
        $this->fontCache = [];
        $this->globalCmap = [];
        $this->globalCodeLens = [];

        $this->parseIndirectObjects($content);
        $this->unpackObjectStreams();
        $this->buildGlobalCmapFallback();

        $pages = $this->collectPageObjects();
        /** @var list<list<array{page: int, y: float, cells: list<array{text: string, x: float, x_end: float}>}>> $positionedPages */
        $positionedPages = [];

        if ($pages !== []) {
            $pageIdx = 0;
            foreach ($pages as $pageObjNum) {
                $page = $this->objects[$pageObjNum] ?? null;
                if ($page === null) {
                    continue;
                }
                $resourcesDict = $this->resolveInheritedResources($pageObjNum);
                $fontMap = $this->buildFontMap($resourcesDict);
                $xObjects = $this->buildXObjectMap($resourcesDict);

                $contentStreams = $this->collectPageContentStreams($page['dict']);
                $fragments = [];
                foreach ($contentStreams as $streamBytes) {
                    $this->extractFragmentsFromStream(
                        $streamBytes,
                        $fontMap,
                        $xObjects,
                        $fragments,
                        [1.0, 0.0, 0.0, 1.0, 0.0, 0.0],
                        0
                    );
                }

                $posRows = $this->reconstructPositionedRows($fragments, $pageIdx);
                if ($posRows !== []) {
                    $positionedPages[] = $posRows;
                    $pageIdx++;
                }
            }
        }

        // Fallback för minimala PDF:er utan /Type /Page-objekt (t.ex. enobjekts test-PDF:er)
        if ($positionedPages === []) {
            $fallbackFontMap = $this->buildAllFontsMap();
            $fallbackFragments = [];
            foreach ($this->objects as $obj) {
                if ($obj['raw_stream'] === null) {
                    continue;
                }
                $type = $this->getDictName($obj['dict'], 'Type');
                $subtype = $this->getDictName($obj['dict'], 'Subtype');
                if ($type === 'ObjStm' || $type === 'XRef' || $subtype === 'Image' || $subtype === 'XML') {
                    continue;
                }
                if (str_contains($obj['dict'], '/Length1') || str_contains($obj['dict'], '/Length2')) {
                    continue;
                }
                $decoded = $this->decodeStream($obj['dict'], $obj['raw_stream']);
                if ($decoded === null || $decoded === '') {
                    continue;
                }
                if (str_contains($decoded, 'begincmap') || str_contains($decoded, 'beginbfchar') || str_contains($decoded, 'beginbfrange')) {
                    continue;
                }
                if ($this->streamHasTextOperators($decoded)) {
                    $this->extractFragmentsFromStream(
                        $decoded,
                        $fallbackFontMap,
                        [],
                        $fallbackFragments,
                        [1.0, 0.0, 0.0, 1.0, 0.0, 0.0],
                        0
                    );
                }
            }

            // Yttersta fallback om inga objekt kunde tolkas via `N G obj`
            if ($fallbackFragments === [] && preg_match_all('/stream(?:\r\n|\n|\r)(.*?)(?:\r\n|\n|\r)?endstream/s', $content, $matches)) {
                foreach ($matches[1] as $raw) {
                    $decoded = $this->inflateBytes($raw) ?? $raw;
                    if ($this->streamHasTextOperators($decoded)) {
                        $this->extractFragmentsFromStream(
                            $decoded,
                            $fallbackFontMap,
                            [],
                            $fallbackFragments,
                            [1.0, 0.0, 0.0, 1.0, 0.0, 0.0],
                            0
                        );
                    }
                }
            }

            $posRows = $this->reconstructPositionedRows($fallbackFragments, 0);
            if ($posRows !== []) {
                $positionedPages[] = $posRows;
            }
        }

        if ($positionedPages === []) {
            return [
                'rows'         => [],
                'footer_lines' => [],
                'page_count'   => 0,
            ];
        }

        $pageCount = count($positionedPages);

        // 1. Extrahera sidfotsrader & detektera upprepade sidfötter över flera sidor
        $footerLines = [];
        $footerSeen = [];
        $bottomLineCounts = [];

        foreach ($positionedPages as $pIdx => $pRows) {
            $rowCount = count($pRows);
            $tailStart = max(0, $rowCount - 5);
            for ($ri = $tailStart; $ri < $rowCount; $ri++) {
                $row = $pRows[$ri];
                $joined = trim(implode(' ', array_map(static fn (array $c): string => $c['text'], $row['cells'])));
                if ($joined === '' || $this->isPageNumberLine($joined)) {
                    continue;
                }
                $normKey = mb_strtolower(preg_replace('/\s+/u', ' ', $joined) ?? $joined, 'UTF-8');
                $bottomLineCounts[$normKey][$pIdx] = true;

                if ($pIdx === 0 && ($row['y'] <= 120.0 || $ri >= $tailStart)) {
                    if ($this->hasInstitutionFooterMarker($joined) && !isset($footerSeen[$normKey]) && count($footerLines) < 8) {
                        $footerSeen[$normKey] = true;
                        $footerLines[] = $joined;
                    }
                }
            }
        }

        $repeatedFooters = [];
        foreach ($bottomLineCounts as $normKey => $pageSet) {
            if (count($pageSet) >= 2) {
                $repeatedFooters[$normKey] = true;
            }
        }

        // 2. Hitta huvudsaklig transaktionsrubrikrad (för filtrering av upprepade rubriker på sida 2+)
        $primaryHeaderTexts = $this->detectPrimaryTransactionHeader($positionedPages);

        // 3. Filtrera sidnummer/sidfötter/upprepade rubriker och slå ihop radbrutna beskrivningar per sida
        /** @var list<array{page: int, y: float, is_tx: bool, cells: list<array{text: string, x: float, x_end: float}>}> $combinedRows */
        $combinedRows = [];

        foreach ($positionedPages as $pIdx => $pRows) {
            $lastTxIdx = null;
            $lastMergedY = null;
            $headerSeenOnThisPage = false;

            foreach ($pRows as $row) {
                $cellTexts = array_map(static fn (array $c): string => $c['text'], $row['cells']);
                $joined = trim(implode(' ', $cellTexts));
                if ($joined === '') {
                    continue;
                }

                $normJoined = mb_strtolower(preg_replace('/\s+/u', ' ', $joined) ?? $joined, 'UTF-8');

                // Filtrera sidnummer (t.ex. "Sid 1(2)", "Sida 1 av 2")
                if ($this->isPageNumberLine($joined)) {
                    continue;
                }

                // Filtrera upprepade sidfötter över flera sidor
                if (isset($repeatedFooters[$normJoined]) && !$this->rowLooksLikeTransaction($cellTexts)) {
                    if (!isset($footerSeen[$normJoined]) && count($footerLines) < 8) {
                        $footerSeen[$normJoined] = true;
                        $footerLines[] = $joined;
                    }
                    continue;
                }

                // Filtrera bolags-/sidfotsrader i nedre marginalen utan datum/belopp
                if ($row['y'] <= 90.0 && $this->hasInstitutionFooterMarker($joined) && !$this->rowLooksLikeTransaction($cellTexts)) {
                    if (!isset($footerSeen[$normJoined]) && count($footerLines) < 8) {
                        $footerSeen[$normJoined] = true;
                        $footerLines[] = $joined;
                    }
                    continue;
                }

                // Filtrera upprepade transaktionsrubrikrader på sida 2+
                if ($primaryHeaderTexts !== [] && $this->matchesHeaderRow($cellTexts, $primaryHeaderTexts)) {
                    if ($pIdx > 0 || $headerSeenOnThisPage) {
                        $lastTxIdx = null;
                        $lastMergedY = null;
                        continue;
                    }
                    $headerSeenOnThisPage = true;
                }

                $isTx = $this->rowLooksLikeTransaction($cellTexts);

                // Sammanfoga radbruten beskrivning direkt under föregående transaktionsrad (samma sida)
                if (
                    !$isTx
                    && $lastTxIdx !== null
                    && $lastMergedY !== null
                    && abs($lastMergedY - $row['y']) <= 18.0
                    && mb_strlen($joined, 'UTF-8') <= 80
                    && !$this->hasRowDate($cellTexts)
                    && !$this->hasRowAmount($cellTexts)
                    && !$this->hasInstitutionFooterMarker($joined)
                ) {
                    $prevRow = $combinedRows[$lastTxIdx];
                    if (isset($prevRow['cells'][0], $prevRow['cells'][1])) {
                        $dateColX = $prevRow['cells'][0]['x'];
                        $descColX = $prevRow['cells'][1]['x'];
                        $currX = $row['cells'][0]['x'];
                        if ($currX > ($dateColX + 20.0) && abs($currX - $descColX) <= 10.0) {
                            $combinedRows[$lastTxIdx]['cells'][1]['text'] = trim($prevRow['cells'][1]['text'] . ' ' . $joined);
                            $lastMergedY = $row['y'];
                            continue;
                        }
                    }
                }

                $combinedRows[] = [
                    'page'  => $row['page'],
                    'y'     => $row['y'],
                    'is_tx' => $isTx,
                    'cells' => $row['cells'],
                ];
                if ($isTx) {
                    $lastTxIdx = count($combinedRows) - 1;
                    $lastMergedY = $row['y'];
                } else {
                    $lastTxIdx = null;
                    $lastMergedY = null;
                }
            }
        }

        // 4. Hitta sista transaktionsraden och filtrera bort avslutande lagtext/fotnoter/bolagsrader därefter
        $finalTxPos = -1;
        foreach ($combinedRows as $i => $r) {
            if ($r['is_tx']) {
                $finalTxPos = $i;
            }
        }

        $finalRows = [];
        $inLegalBlock = false;
        foreach ($combinedRows as $i => $r) {
            $texts = array_map(static fn (array $c): string => $c['text'], $r['cells']);
            $joined = trim(implode(' ', $texts));
            $normJoined = mb_strtolower(preg_replace('/\s+/u', ' ', $joined) ?? $joined, 'UTF-8');

            if ($finalTxPos >= 0 && $i > $finalTxPos) {
                if (!$r['is_tx'] && !$this->hasRowDate($texts) && !$this->hasRowAmount($texts)) {
                    if ($this->hasInstitutionFooterMarker($joined)) {
                        if (!isset($footerSeen[$normJoined]) && count($footerLines) < 8) {
                            $footerSeen[$normJoined] = true;
                            $footerLines[] = $joined;
                        }
                        continue;
                    }
                    if (mb_strlen($joined, 'UTF-8') > 80 || $this->looksLikeLegalDisclaimer($joined)) {
                        $inLegalBlock = true;
                        continue;
                    }
                    if ($inLegalBlock) {
                        continue;
                    }
                }
            }

            $finalRows[] = $texts;
        }

        return [
            'rows'         => $finalRows,
            'footer_lines' => $footerLines,
            'page_count'   => $pageCount,
        ];
    }

    private function parseIndirectObjects(string $content): void
    {
        $len = strlen($content);
        $offset = 0;

        while (preg_match('/(\d+)\s+\d+\s+obj\b/s', $content, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $objNum = (int) $m[1][0];
            $bodyStart = (int) $m[0][1] + strlen($m[0][0]);

            // Hoppa över whitespace
            $pos = $bodyStart;
            while ($pos < $len && ctype_space($content[$pos])) {
                $pos++;
            }

            $dict = '';
            $rawStream = null;
            $body = '';

            if ($pos + 1 < $len && $content[$pos] === '<' && $content[$pos + 1] === '<') {
                $dictEnd = $this->findBalancedDictEnd($content, $pos);
                if ($dictEnd !== null) {
                    $dict = substr($content, $pos, $dictEnd - $pos);
                    $afterDict = $dictEnd;
                    while ($afterDict < $len && ctype_space($content[$afterDict])) {
                        $afterDict++;
                    }

                    if (substr($content, $afterDict, 6) === 'stream') {
                        $sPos = $afterDict + 6;
                        if (substr($content, $sPos, 2) === "\r\n") {
                            $sPos += 2;
                        } elseif ($sPos < $len && ($content[$sPos] === "\n" || $content[$sPos] === "\r")) {
                            $sPos += 1;
                        }

                        $rawStream = $this->readStreamBytes($content, $sPos, $dict, $endStreamPos);
                        $offset = $endStreamPos;

                        $endObjPos = strpos($content, 'endobj', $offset);
                        if ($endObjPos !== false && $endObjPos - $offset < 32) {
                            $offset = $endObjPos + 6;
                        }
                    } else {
                        $endObjPos = strpos($content, 'endobj', $afterDict);
                        if ($endObjPos !== false) {
                            $body = substr($content, $pos, $endObjPos - $pos);
                            $offset = $endObjPos + 6;
                        } else {
                            $offset = $afterDict;
                        }
                    }
                } else {
                    $offset = $pos + 2;
                    continue;
                }
            } else {
                $endObjPos = strpos($content, 'endobj', $pos);
                if ($endObjPos !== false) {
                    $body = trim(substr($content, $pos, $endObjPos - $pos));
                    $offset = $endObjPos + 6;
                } else {
                    break;
                }
            }

            $this->objects[$objNum] = [
                'dict'       => $dict,
                'raw_stream' => $rawStream,
                'body'       => $body,
            ];
        }
    }

    private function readStreamBytes(string $content, int $sPos, string $dict, ?int &$afterEndStream): string
    {
        $len = strlen($content);

        // Prova bokstavligt /Length <int> först om den landar exakt före endstream
        if (preg_match('/\/Length\s+(\d+)(?!\s+\d+\s+R)/', $dict, $lm) === 1) {
            $declaredLen = (int) $lm[1];
            if ($declaredLen >= 0 && $sPos + $declaredLen <= $len) {
                $checkPos = $sPos + $declaredLen;
                $probe = substr($content, $checkPos, 16);
                if (preg_match('/^(?:\r\n|\n|\r)?endstream/', $probe, $pm) === 1) {
                    $afterEndStream = $checkPos + strlen($pm[0]);
                    return substr($content, $sPos, $declaredLen);
                }
            }
        }

        $endPos = strpos($content, 'endstream', $sPos);
        if ($endPos === false) {
            $afterEndStream = $len;
            return substr($content, $sPos);
        }

        $raw = substr($content, $sPos, $endPos - $sPos);
        // Trimma exakt en avslutande radbrytning före endstream
        if (str_ends_with($raw, "\r\n")) {
            $raw = substr($raw, 0, -2);
        } elseif (str_ends_with($raw, "\n") || str_ends_with($raw, "\r")) {
            $raw = substr($raw, 0, -1);
        }

        $afterEndStream = $endPos + 9;
        return $raw;
    }

    /**
     * Packar upp PDF 1.5+ komprimerade objektströmmar (/Type /ObjStm) så att
     * inbäddade font-dictionaries och /ToUnicode-referenser blir tillgängliga.
     */
    private function unpackObjectStreams(): void
    {
        $objStmKeys = [];
        foreach ($this->objects as $objNum => $obj) {
            if ($obj['raw_stream'] !== null && $this->getDictName($obj['dict'], 'Type') === 'ObjStm') {
                $objStmKeys[] = $objNum;
            }
        }

        foreach ($objStmKeys as $stmNum) {
            $obj = $this->objects[$stmNum];
            if ($obj['raw_stream'] === null) {
                continue;
            }
            $n = $this->getDictInt($obj['dict'], 'N');
            $first = $this->getDictInt($obj['dict'], 'First');
            if ($n === null || $first === null || $n <= 0 || $first < 0) {
                continue;
            }

            $decoded = $this->decodeStream($obj['dict'], $obj['raw_stream']);
            if ($decoded === null || strlen($decoded) < $first) {
                continue;
            }

            $header = trim(substr($decoded, 0, $first));
            $pairs = preg_split('/\s+/', $header) ?: [];
            $entries = [];
            for ($i = 0; $i + 1 < count($pairs) && count($entries) < $n; $i += 2) {
                if (ctype_digit($pairs[$i]) && ctype_digit($pairs[$i + 1])) {
                    $entries[] = [(int) $pairs[$i], (int) $pairs[$i + 1]];
                }
            }

            $bodyData = substr($decoded, $first);
            $bodyLen = strlen($bodyData);
            $entryCount = count($entries);

            for ($i = 0; $i < $entryCount; $i++) {
                [$embeddedObjNum, $relOffset] = $entries[$i];
                $nextOffset = ($i + 1 < $entryCount) ? $entries[$i + 1][1] : $bodyLen;
                if ($relOffset < 0 || $nextOffset <= $relOffset || $relOffset >= $bodyLen) {
                    continue;
                }
                $slice = trim(substr($bodyData, $relOffset, $nextOffset - $relOffset));
                $dict = '';
                if (str_starts_with($slice, '<<')) {
                    $end = $this->findBalancedDictEnd($slice, 0);
                    if ($end !== null) {
                        $dict = substr($slice, 0, $end);
                    }
                }
                if (!isset($this->objects[$embeddedObjNum])) {
                    $this->objects[$embeddedObjNum] = [
                        'dict'       => $dict,
                        'raw_stream' => null,
                        'body'       => $slice,
                    ];
                }
            }
        }
    }

    private function buildGlobalCmapFallback(): void
    {
        $map = [];
        $lens = [];

        foreach ($this->objects as $obj) {
            if ($obj['raw_stream'] === null) {
                continue;
            }
            $decoded = $this->decodeStream($obj['dict'], $obj['raw_stream']);
            if ($decoded === null || (!str_contains($decoded, 'beginbfchar') && !str_contains($decoded, 'beginbfrange'))) {
                continue;
            }
            $parsed = $this->parseToUnicodeCmap($decoded);
            foreach ($parsed['cmap'] as $k => $v) {
                if (!isset($map[$k])) {
                    $map[$k] = $v;
                }
            }
            foreach ($parsed['code_lens'] as $cl) {
                $lens[$cl] = $cl;
            }
        }

        rsort($lens);
        $this->globalCmap = $map;
        $this->globalCodeLens = array_values($lens);
    }

    /**
     * @return list<int>
     */
    private function collectPageObjects(): array
    {
        $pages = [];
        foreach ($this->objects as $objNum => $obj) {
            if ($this->getDictName($obj['dict'], 'Type') === 'Page') {
                $pages[] = $objNum;
            }
        }
        return $pages;
    }

    private function resolveInheritedResources(int $pageObjNum): string
    {
        $visited = [];
        $current = $pageObjNum;
        while ($current > 0 && isset($this->objects[$current]) && !isset($visited[$current])) {
            $visited[$current] = true;
            $dict = $this->objects[$current]['dict'];
            $res = $this->extractDictEntry($dict, 'Resources');
            if ($res !== null && $res !== '') {
                $resolved = $this->dereferenceDictOrBody($res);
                if ($resolved !== '') {
                    return $resolved;
                }
            }
            if (preg_match('/\/Parent\s+(\d+)\s+\d+\s+R/', $dict, $pm) === 1) {
                $current = (int) $pm[1];
            } else {
                break;
            }
        }
        return '';
    }

    /**
     * @return array<string, int> Fontresursnamn (t.ex. "F1") => objNum
     */
    private function buildFontMap(string $resourcesDict): array
    {
        $map = [];
        if ($resourcesDict === '') {
            return $this->buildAllFontsMap();
        }
        $fontEntry = $this->extractDictEntry($resourcesDict, 'Font');
        if ($fontEntry === null) {
            return $map;
        }
        $fontDict = $this->dereferenceDictOrBody($fontEntry);
        if (preg_match_all('/\/([^\s\/<>\[\]()]+)\s+(\d+)\s+\d+\s+R/', $fontDict, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $map[$m[1]] = (int) $m[2];
            }
        }
        return $map;
    }

    /**
     * @return array<string, int>
     */
    private function buildAllFontsMap(): array
    {
        $map = [];
        foreach ($this->objects as $objNum => $obj) {
            if ($this->getDictName($obj['dict'], 'Type') === 'Font') {
                $map['__obj_' . $objNum] = $objNum;
            }
        }
        return $map;
    }

    /**
     * @return array<string, int> XObject-namn => objNum
     */
    private function buildXObjectMap(string $resourcesDict): array
    {
        $map = [];
        if ($resourcesDict === '') {
            return $map;
        }
        $xoEntry = $this->extractDictEntry($resourcesDict, 'XObject');
        if ($xoEntry === null) {
            return $map;
        }
        $xoDict = $this->dereferenceDictOrBody($xoEntry);
        if (preg_match_all('/\/([^\s\/<>\[\]()]+)\s+(\d+)\s+\d+\s+R/', $xoDict, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $map[$m[1]] = (int) $m[2];
            }
        }
        return $map;
    }

    /**
     * @return list<string>
     */
    private function collectPageContentStreams(string $pageDict): array
    {
        $contentsEntry = $this->extractDictEntry($pageDict, 'Contents');
        if ($contentsEntry === null) {
            return [];
        }

        $refs = [];
        if (preg_match('/^(\d+)\s+\d+\s+R$/', trim($contentsEntry), $rm) === 1) {
            $objNum = (int) $rm[1];
            $obj = $this->objects[$objNum] ?? null;
            if ($obj !== null) {
                if ($obj['raw_stream'] !== null) {
                    $refs[] = $objNum;
                } elseif (preg_match_all('/(\d+)\s+\d+\s+R/', $obj['body'], $am)) {
                    foreach ($am[1] as $n) {
                        $refs[] = (int) $n;
                    }
                }
            }
        } elseif (preg_match_all('/(\d+)\s+\d+\s+R/', $contentsEntry, $am)) {
            foreach ($am[1] as $n) {
                $refs[] = (int) $n;
            }
        }

        $streams = [];
        foreach ($refs as $objNum) {
            $obj = $this->objects[$objNum] ?? null;
            if ($obj === null || $obj['raw_stream'] === null) {
                continue;
            }
            $decoded = $this->decodeStream($obj['dict'], $obj['raw_stream']);
            if ($decoded !== null && $decoded !== '') {
                $streams[] = $decoded;
            }
        }
        return $streams;
    }

    /**
     * Avkodar en PDF-ström utifrån /Filter och /DecodeParms.
     */
    private function decodeStream(string $dict, string $rawStream): ?string
    {
        $filters = $this->extractFilters($dict);
        $data = $rawStream;

        if ($filters === []) {
            // Prova ändå om strömmen råkar vara zlib-komprimerad utan explicit /Filter
            if (strlen($data) >= 2 && ord($data[0]) === 0x78) {
                $inflated = $this->inflateBytes($data);
                if ($inflated !== null) {
                    return $inflated;
                }
            }
            return $data;
        }

        foreach ($filters as $filter) {
            $fNorm = strtolower($filter);
            if ($fNorm === 'ascii85decode' || $fNorm === 'a85') {
                $decoded = $this->decodeAscii85($data);
                if ($decoded === null) {
                    return null;
                }
                $data = $decoded;
            } elseif ($fNorm === 'asciihexdecode' || $fNorm === 'ahx') {
                $decoded = $this->decodeAsciiHex($data);
                if ($decoded === null) {
                    return null;
                }
                $data = $decoded;
            } elseif ($fNorm === 'flatedecode' || $fNorm === 'fl') {
                $decoded = $this->inflateBytes($data);
                if ($decoded === null) {
                    return null;
                }
                $data = $decoded;
                $data = $this->applyDecodeParmsPredictor($dict, $data);
            } else {
                // Okänt filter (t.ex. DCTDecode/JPXDecode bildström) — hoppa över
                return null;
            }
        }

        return $data;
    }

    /**
     * @return list<string>
     */
    private function extractFilters(string $dict): array
    {
        $entry = $this->extractDictEntry($dict, 'Filter');
        if ($entry === null) {
            return [];
        }
        $filters = [];
        if (preg_match_all('/\/([A-Za-z0-9]+)/', $entry, $m)) {
            foreach ($m[1] as $f) {
                $filters[] = $f;
            }
        }
        return $filters;
    }

    private function inflateBytes(string $data): ?string
    {
        $attempts = [
            $data,
            rtrim($data, "\r\n"),
        ];

        foreach ($attempts as $bytes) {
            if ($bytes === '') {
                continue;
            }
            $res = @gzuncompress($bytes);
            if (is_string($res)) {
                return $res;
            }
            $res = @gzinflate($bytes);
            if (is_string($res)) {
                return $res;
            }
            if (strlen($bytes) > 2) {
                $res = @gzinflate(substr($bytes, 2));
                if (is_string($res)) {
                    return $res;
                }
            }
        }

        return null;
    }

    private function decodeAscii85(string $input): ?string
    {
        $clean = preg_replace('/\s+/', '', $input) ?? '';
        $clean = preg_replace('/^<~/', '', $clean) ?? $clean;
        $endPos = strpos($clean, '~>');
        if ($endPos !== false) {
            $clean = substr($clean, 0, $endPos);
        }

        $out = '';
        $len = strlen($clean);
        $group = [];

        for ($i = 0; $i < $len; $i++) {
            $ch = $clean[$i];
            if ($ch === 'z' && $group === []) {
                $out .= "\0\0\0\0";
                continue;
            }
            $val = ord($ch) - 33;
            if ($val < 0 || $val > 84) {
                continue;
            }
            $group[] = $val;
            if (count($group) === 5) {
                $acc = 0;
                foreach ($group as $g) {
                    $acc = $acc * 85 + $g;
                }
                $out .= pack('N', $acc);
                $group = [];
            }
        }

        $rem = count($group);
        if ($rem > 1) {
            for ($i = $rem; $i < 5; $i++) {
                $group[] = 84;
            }
            $acc = 0;
            foreach ($group as $g) {
                $acc = $acc * 85 + $g;
            }
            $out .= substr(pack('N', $acc), 0, $rem - 1);
        }

        return $out;
    }

    private function decodeAsciiHex(string $input): ?string
    {
        $endPos = strpos($input, '>');
        if ($endPos !== false) {
            $input = substr($input, 0, $endPos);
        }
        $hex = preg_replace('/[^0-9A-Fa-f]/', '', $input) ?? '';
        if (strlen($hex) % 2 === 1) {
            $hex .= '0';
        }
        $bin = @hex2bin($hex);
        return is_string($bin) ? $bin : null;
    }

    private function applyDecodeParmsPredictor(string $dict, string $data): string
    {
        $parmsEntry = $this->extractDictEntry($dict, 'DecodeParms');
        if ($parmsEntry === null) {
            return $data;
        }
        $parms = $this->dereferenceDictOrBody($parmsEntry);
        $predictor = $this->getDictInt($parms, 'Predictor') ?? 1;
        if ($predictor < 2) {
            return $data;
        }

        $columns = max(1, $this->getDictInt($parms, 'Columns') ?? 1);
        $colors = max(1, $this->getDictInt($parms, 'Colors') ?? 1);
        $bpc = max(1, $this->getDictInt($parms, 'BitsPerComponent') ?? 8);
        $bpp = max(1, (int) ceil(($colors * $bpc) / 8));
        $rowLen = (int) ceil(($columns * $colors * $bpc) / 8);

        if ($predictor === 2 && $bpc === 8) {
            $out = '';
            $totalLen = strlen($data);
            for ($offset = 0; $offset + $rowLen <= $totalLen; $offset += $rowLen) {
                $row = substr($data, $offset, $rowLen);
                for ($i = $bpp; $i < $rowLen; $i++) {
                    $row[$i] = chr((ord($row[$i]) + ord($row[$i - $bpp])) & 0xFF);
                }
                $out .= $row;
            }
            return $out !== '' ? $out : $data;
        }

        if ($predictor >= 10) {
            $stride = $rowLen + 1;
            $totalLen = strlen($data);
            if ($stride <= 1 || $totalLen < $stride) {
                return $data;
            }

            $out = '';
            $prevRow = str_repeat("\0", $rowLen);

            for ($offset = 0; $offset + $stride <= $totalLen; $offset += $stride) {
                $filterType = ord($data[$offset]);
                $curr = substr($data, $offset + 1, $rowLen);
                $decodedRow = '';

                for ($i = 0; $i < $rowLen; $i++) {
                    $rawByte = ord($curr[$i]);
                    $left = $i >= $bpp ? ord($decodedRow[$i - $bpp]) : 0;
                    $up = ord($prevRow[$i]);
                    $upLeft = $i >= $bpp ? ord($prevRow[$i - $bpp]) : 0;

                    $val = match ($filterType) {
                        0       => $rawByte,
                        1       => ($rawByte + $left) & 0xFF,
                        2       => ($rawByte + $up) & 0xFF,
                        3       => ($rawByte + (($left + $up) >> 1)) & 0xFF,
                        4       => ($rawByte + $this->paethPredictor($left, $up, $upLeft)) & 0xFF,
                        default => $rawByte,
                    };
                    $decodedRow .= chr($val);
                }

                $out .= $decodedRow;
                $prevRow = $decodedRow;
            }

            return $out !== '' ? $out : $data;
        }

        return $data;
    }

    private function paethPredictor(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);
        if ($pa <= $pb && $pa <= $pc) {
            return $a;
        }
        return $pb <= $pc ? $b : $c;
    }

    /**
     * Hämtar och cache:ar font-avkodningsinfo (/ToUnicode CMap och /Encoding /Differences).
     *
     * @return array{cmap: array<string, string>, code_lens: list<int>, is_two_byte: bool, diff_map: array<int, string>}
     */
    private function getFontInfo(int $fontObjNum): array
    {
        if (isset($this->fontCache[$fontObjNum])) {
            return $this->fontCache[$fontObjNum];
        }

        $info = [
            'cmap'        => [],
            'code_lens'   => [],
            'is_two_byte' => false,
            'diff_map'    => [],
        ];

        $fontObj = $this->objects[$fontObjNum] ?? null;
        if ($fontObj === null) {
            return $this->fontCache[$fontObjNum] = $info;
        }

        $dict = $fontObj['dict'];
        $encodingName = $this->getDictName($dict, 'Encoding');
        $subtype = $this->getDictName($dict, 'Subtype');
        if ($subtype === 'Type0' || str_starts_with($encodingName, 'Identity')) {
            $info['is_two_byte'] = true;
        }

        // Parsa /ToUnicode CMap om angiven
        if (preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R/', $dict, $tm) === 1) {
            $tuObj = $this->objects[(int) $tm[1]] ?? null;
            if ($tuObj !== null && $tuObj['raw_stream'] !== null) {
                $tuStream = $this->decodeStream($tuObj['dict'], $tuObj['raw_stream']);
                if ($tuStream !== null && $tuStream !== '') {
                    $parsed = $this->parseToUnicodeCmap($tuStream);
                    $info['cmap'] = $parsed['cmap'];
                    $info['code_lens'] = $parsed['code_lens'];
                    if (in_array(2, $parsed['code_lens'], true)) {
                        $info['is_two_byte'] = true;
                    }
                }
            }
        }

        // Parsa /Encoding << /Differences [...] >>
        $encEntry = $this->extractDictEntry($dict, 'Encoding');
        if ($encEntry !== null) {
            $encDict = $this->dereferenceDictOrBody($encEntry);
            if ($encDict !== '' && preg_match('/\/Differences\s*\[(.*?)\]/s', $encDict, $dm) === 1) {
                $info['diff_map'] = $this->parseEncodingDifferences($dm[1]);
            }
        }

        return $this->fontCache[$fontObjNum] = $info;
    }

    /**
     * Parsar /ToUnicode CMap-ström (codespacerange, beginbfchar, beginbfrange inkl. array-form).
     *
     * @return array{cmap: array<string, string>, code_lens: list<int>}
     */
    private function parseToUnicodeCmap(string $cmapStream): array
    {
        $cmap = [];
        $lens = [];

        if (preg_match_all('/begincodespacerange(.*?)endcodespacerange/s', $cmapStream, $csBlocks)) {
            foreach ($csBlocks[1] as $block) {
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $pairs, PREG_SET_ORDER)) {
                    foreach ($pairs as $p) {
                        $byteLen = (int) (strlen($p[1]) / 2);
                        if ($byteLen >= 1 && $byteLen <= 4) {
                            $lens[$byteLen] = $byteLen;
                        }
                    }
                }
            }
        }

        // beginbfchar ... endbfchar: <src> <dst>
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmapStream, $charBlocks)) {
            foreach ($charBlocks[1] as $block) {
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $pairs, PREG_SET_ORDER)) {
                    foreach ($pairs as $p) {
                        $srcHex = strtoupper($p[1]);
                        if (strlen($srcHex) % 2 === 1) {
                            $srcHex = '0' . $srcHex;
                        }
                        $utf8 = $this->hexUtf16BeToUtf8($p[2]);
                        if ($utf8 !== '') {
                            $cmap[$srcHex] = $utf8;
                            $byteLen = (int) (strlen($srcHex) / 2);
                            $lens[$byteLen] = $byteLen;
                        }
                    }
                }
            }
        }

        // beginbfrange ... endbfrange:
        //   Form A: <start> <end> <dstStart>
        //   Form B: <start> <end> [<dst1> <dst2> ...]
        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmapStream, $rangeBlocks)) {
            foreach ($rangeBlocks[1] as $block) {
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(?:\[(.*?)\]|<([0-9A-Fa-f]+)>)/s', $block, $ranges, PREG_SET_ORDER)) {
                    foreach ($ranges as $r) {
                        $startHex = strtoupper($r[1]);
                        $endHex = strtoupper($r[2]);
                        $hexLen = max(strlen($startHex), strlen($endHex));
                        if ($hexLen % 2 === 1) {
                            $hexLen++;
                        }
                        $byteLen = (int) ($hexLen / 2);
                        $lens[$byteLen] = $byteLen;

                        $startCode = hexdec($startHex);
                        $endCode = hexdec($endHex);
                        if ($endCode < $startCode || ($endCode - $startCode) > 65536) {
                            continue;
                        }

                        if (isset($r[4]) && $r[4] !== '') {
                            $dstBin = @hex2bin(strlen($r[4]) % 2 === 1 ? '0' . $r[4] : $r[4]);
                            if (!is_string($dstBin) || $dstBin === '') {
                                continue;
                            }
                            $count = (int) ($endCode - $startCode);
                            for ($offset = 0; $offset <= $count; $offset++) {
                                $srcKey = strtoupper(str_pad(dechex((int) ($startCode + $offset)), $hexLen, '0', STR_PAD_LEFT));
                                $dstEntry = $this->incrementLastUtf16CodeUnit($dstBin, $offset);
                                $utf8 = $this->binaryUtf16BeToUtf8($dstEntry);
                                if ($utf8 !== '') {
                                    $cmap[$srcKey] = $utf8;
                                }
                            }
                        } elseif (isset($r[3]) && $r[3] !== '') {
                            if (preg_match_all('/<([0-9A-Fa-f]+)>/', $r[3], $dstList)) {
                                foreach ($dstList[1] as $idx => $dstHex) {
                                    $code = (int) $startCode + $idx;
                                    if ($code > $endCode) {
                                        break;
                                    }
                                    $srcKey = strtoupper(str_pad(dechex($code), $hexLen, '0', STR_PAD_LEFT));
                                    $utf8 = $this->hexUtf16BeToUtf8($dstHex);
                                    if ($utf8 !== '') {
                                        $cmap[$srcKey] = $utf8;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        rsort($lens);
        return [
            'cmap'      => $cmap,
            'code_lens' => array_values($lens),
        ];
    }

    private function incrementLastUtf16CodeUnit(string $utf16Be, int $delta): string
    {
        if ($delta === 0) {
            return $utf16Be;
        }
        $len = strlen($utf16Be);
        if ($len >= 2) {
            $prefix = substr($utf16Be, 0, $len - 2);
            $lastUnit = unpack('n', substr($utf16Be, $len - 2, 2));
            if (is_array($lastUnit) && isset($lastUnit[1])) {
                return $prefix . pack('n', ($lastUnit[1] + $delta) & 0xFFFF);
            }
        }
        $val = ord($utf16Be[0]) + $delta;
        return chr($val & 0xFF);
    }

    private function hexUtf16BeToUtf8(string $hex): string
    {
        $clean = preg_replace('/[^0-9A-Fa-f]/', '', $hex) ?? '';
        if ($clean === '') {
            return '';
        }
        if (strlen($clean) % 2 === 1) {
            $clean = '0' . $clean;
        }
        $bin = @hex2bin($clean);
        if (!is_string($bin) || $bin === '') {
            return '';
        }
        return $this->binaryUtf16BeToUtf8($bin);
    }

    private function binaryUtf16BeToUtf8(string $bin): string
    {
        $len = strlen($bin);
        if ($len === 1) {
            return $this->winAnsiByteToUtf8(ord($bin[0]));
        }
        if ($len % 2 === 1) {
            $bin = "\0" . $bin;
        }
        $converted = @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
        if (!is_string($converted)) {
            return '';
        }
        // Ta bort NUL-tecken som kan uppstå i trasiga cmap-poster
        return str_replace("\0", '', $converted);
    }

    /**
     * @return array<int, string>
     */
    private function parseEncodingDifferences(string $diffBody): array
    {
        $map = [];
        $code = 0;
        if (preg_match_all('/(\d+)|\/([A-Za-z0-9._]+)/', $diffBody, $tokens, PREG_SET_ORDER)) {
            foreach ($tokens as $tok) {
                if ($tok[1] !== '') {
                    $code = (int) $tok[1];
                } elseif (isset($tok[2]) && $tok[2] !== '') {
                    $name = $tok[2];
                    if (isset(self::GLYPH_NAME_MAP[$name])) {
                        $map[$code] = mb_chr(self::GLYPH_NAME_MAP[$name], 'UTF-8');
                    } elseif (strlen($name) === 1) {
                        $map[$code] = $name;
                    } elseif (preg_match('/^uni([0-9A-Fa-f]{4})$/i', $name, $um) === 1) {
                        $map[$code] = mb_chr((int) hexdec($um[1]), 'UTF-8');
                    }
                    $code++;
                }
            }
        }
        return $map;
    }

    /**
     * Tolkar PDF content stream och samlar textfragment med X/Y-koordinater.
     *
     * @param array<string, int> $fontMap
     * @param array<string, int> $xObjects
     * @param list<array{x: float, y: float, x_end: float, size: float, text: string}> $fragments
     * @param list<float> $ctm [a, b, c, d, e, f]
     */
    private function extractFragmentsFromStream(
        string $stream,
        array $fontMap,
        array $xObjects,
        array &$fragments,
        array $ctm,
        int $depth
    ): void {
        if ($depth > 5) {
            return;
        }

        $tokens = $this->tokenizeContentStream($stream);
        $operands = [];
        $graphicsStack = [];

        $inText = false;
        $tm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $tlm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $leading = 0.0;
        $fontSize = 10.0;
        $activeFontObjNum = null;

        foreach ($tokens as $tok) {
            if ($tok['type'] !== 'op') {
                $operands[] = $tok;
                continue;
            }

            $op = (string) $tok['value'];

            switch ($op) {
                case 'q':
                    $graphicsStack[] = [$ctm, $tm, $tlm, $leading, $fontSize, $activeFontObjNum];
                    break;

                case 'Q':
                    if ($graphicsStack !== []) {
                        [$ctm, $tm, $tlm, $leading, $fontSize, $activeFontObjNum] = array_pop($graphicsStack);
                    }
                    break;

                case 'cm':
                    if (count($operands) >= 6) {
                        $m = $this->extractFloats($operands, 6);
                        $ctm = $this->multiplyMatrices($m, $ctm);
                    }
                    break;

                case 'BT':
                    $inText = true;
                    $tm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
                    $tlm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
                    break;

                case 'ET':
                    $inText = false;
                    break;

                case 'Tf':
                    if (count($operands) >= 2) {
                        $fontTok = $operands[count($operands) - 2];
                        $sizeTok = $operands[count($operands) - 1];
                        if ($fontTok['type'] === 'name') {
                            $fName = (string) $fontTok['value'];
                            $activeFontObjNum = $fontMap[$fName] ?? null;
                        }
                        if ($sizeTok['type'] === 'num') {
                            $sz = abs((float) $sizeTok['value']);
                            if ($sz > 0.1) {
                                $fontSize = $sz;
                            }
                        }
                    }
                    break;

                case 'TL':
                    if ($operands !== [] && $operands[count($operands) - 1]['type'] === 'num') {
                        $leading = (float) $operands[count($operands) - 1]['value'];
                    }
                    break;

                case 'Tm':
                    if (count($operands) >= 6) {
                        $m = $this->extractFloats($operands, 6);
                        $tm = $m;
                        $tlm = $m;
                    }
                    break;

                case 'Td':
                    if (count($operands) >= 2) {
                        [$tx, $ty] = $this->extractFloats($operands, 2);
                        $tlm = $this->multiplyMatrices([1.0, 0.0, 0.0, 1.0, $tx, $ty], $tlm);
                        $tm = $tlm;
                    }
                    break;

                case 'TD':
                    if (count($operands) >= 2) {
                        [$tx, $ty] = $this->extractFloats($operands, 2);
                        $leading = -$ty;
                        $tlm = $this->multiplyMatrices([1.0, 0.0, 0.0, 1.0, $tx, $ty], $tlm);
                        $tm = $tlm;
                    }
                    break;

                case 'T*':
                    $tlm = $this->multiplyMatrices([1.0, 0.0, 0.0, 1.0, 0.0, -$leading], $tlm);
                    $tm = $tlm;
                    break;

                case 'Tj':
                case "'":
                case '"':
                    if ($op === "'") {
                        $tlm = $this->multiplyMatrices([1.0, 0.0, 0.0, 1.0, 0.0, -$leading], $tlm);
                        $tm = $tlm;
                    } elseif ($op === '"') {
                        $tlm = $this->multiplyMatrices([1.0, 0.0, 0.0, 1.0, 0.0, -$leading], $tlm);
                        $tm = $tlm;
                    }
                    if ($operands !== []) {
                        $strTok = $operands[count($operands) - 1];
                        if ($strTok['type'] === 'str' || $strTok['type'] === 'hex') {
                            $text = $this->decodeTextToken($strTok, $activeFontObjNum);
                            $this->emitTextFragment($fragments, $text, $tm, $ctm, $fontSize, $inText);
                            $tm[4] += $this->estimateTextWidth($text, $fontSize);
                        }
                    }
                    break;

                case 'TJ':
                    if ($operands !== [] && $operands[count($operands) - 1]['type'] === 'array') {
                        $arr = $operands[count($operands) - 1]['value'];
                        if (is_array($arr)) {
                            $this->processTjArray($arr, $activeFontObjNum, $fragments, $tm, $ctm, $fontSize, $inText);
                        }
                    }
                    break;

                case 'Do':
                    if ($operands !== [] && $operands[count($operands) - 1]['type'] === 'name') {
                        $xName = (string) $operands[count($operands) - 1]['value'];
                        if (isset($xObjects[$xName])) {
                            $xoObj = $this->objects[$xObjects[$xName]] ?? null;
                            if ($xoObj !== null && $xoObj['raw_stream'] !== null && $this->getDictName($xoObj['dict'], 'Subtype') === 'Form') {
                                $xoStream = $this->decodeStream($xoObj['dict'], $xoObj['raw_stream']);
                                if ($xoStream !== null && $xoStream !== '') {
                                    $xoResEntry = $this->extractDictEntry($xoObj['dict'], 'Resources');
                                    $xoResDict = $xoResEntry !== null ? $this->dereferenceDictOrBody($xoResEntry) : '';
                                    $xoFonts = $xoResDict !== '' ? array_merge($fontMap, $this->buildFontMap($xoResDict)) : $fontMap;
                                    $xoSubObjects = $xoResDict !== '' ? $this->buildXObjectMap($xoResDict) : [];

                                    $xoCtm = $ctm;
                                    if (preg_match('/\/Matrix\s*\[([^\]]+)\]/', $xoObj['dict'], $mm) === 1) {
                                        $nums = preg_split('/\s+/', trim($mm[1])) ?: [];
                                        if (count($nums) >= 6) {
                                            $xoCtm = $this->multiplyMatrices(array_map('floatval', array_slice($nums, 0, 6)), $ctm);
                                        }
                                    }

                                    $this->extractFragmentsFromStream($xoStream, $xoFonts, $xoSubObjects, $fragments, $xoCtm, $depth + 1);
                                }
                            }
                        }
                    }
                    break;
            }

            $operands = [];
        }
    }

    /**
     * @param list<array{type: string, value: mixed}> $arr
     * @param list<array{x: float, y: float, x_end: float, size: float, text: string}> $fragments
     * @param list<float> $tm
     * @param list<float> $ctm
     */
    private function processTjArray(
        array $arr,
        ?int $fontObjNum,
        array &$fragments,
        array &$tm,
        array $ctm,
        float $fontSize,
        bool $inText
    ): void {
        $buffer = '';
        $startTm = $tm;
        $cursorX = 0.0;

        $flush = function () use (&$buffer, &$startTm, &$cursorX, &$fragments, &$tm, $ctm, $fontSize, $inText): void {
            if ($buffer !== '') {
                $this->emitTextFragment($fragments, $buffer, $startTm, $ctm, $fontSize, $inText);
                $buffer = '';
            }
            $startTm = $tm;
            $startTm[4] += $cursorX;
        };

        foreach ($arr as $item) {
            if ($item['type'] === 'str' || $item['type'] === 'hex') {
                $decoded = $this->decodeTextToken($item, $fontObjNum);
                if ($decoded !== '') {
                    $buffer .= $decoded;
                    $cursorX += $this->estimateTextWidth($decoded, $fontSize);
                }
            } elseif ($item['type'] === 'num') {
                $adj = (float) $item['value'];
                if ($adj <= -700.0) {
                    // Stort horisontellt hopp -> ny tabellkolumn / nytt X-fragment
                    $flush();
                    $cursorX += (-$adj / 1000.0) * $fontSize;
                    $startTm = $tm;
                    $startTm[4] += $cursorX;
                } elseif ($adj <= -120.0) {
                    // Normalt ordmellanrum
                    if ($buffer !== '' && !str_ends_with($buffer, ' ')) {
                        $buffer .= ' ';
                        $cursorX += $fontSize * 0.25;
                    }
                    $cursorX += (-$adj / 1000.0) * $fontSize * 0.5;
                }
            }
        }

        if ($buffer !== '') {
            $this->emitTextFragment($fragments, $buffer, $startTm, $ctm, $fontSize, $inText);
        }
        $tm[4] += $cursorX;
    }

    /**
     * @param list<array{x: float, y: float, x_end: float, size: float, text: string}> $fragments
     * @param list<float> $tm
     * @param list<float> $ctm
     */
    private function emitTextFragment(
        array &$fragments,
        string $text,
        array $tm,
        array $ctm,
        float $fontSize,
        bool $inText
    ): void {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? $text;
        if (trim($cleaned) === '') {
            return;
        }

        $combined = $this->multiplyMatrices($tm, $ctm);
        $x = $combined[4];
        $y = $combined[5];
        $effSize = max(1.0, abs($fontSize * hypot($combined[0], $combined[1])));
        if (!$inText && $effSize < 1.0) {
            $effSize = 10.0;
        }

        $fragments[] = [
            'x'     => $x,
            'y'     => $y,
            'x_end' => $x + $this->estimateTextWidth($cleaned, $effSize),
            'size'  => $effSize,
            'text'  => $cleaned,
        ];
    }

    /**
     * @param array{type: string, value: mixed} $token
     */
    private function decodeTextToken(array $token, ?int $fontObjNum): string
    {
        $fontInfo = $fontObjNum !== null ? $this->getFontInfo($fontObjNum) : null;

        if ($token['type'] === 'hex') {
            $hex = strtoupper((string) $token['value']);
            if (strlen($hex) % 2 === 1) {
                $hex .= '0';
            }
            if ($hex === '') {
                return '';
            }

            if ($fontInfo !== null && $fontInfo['cmap'] !== []) {
                return $this->decodeHexWithCmap($hex, $fontInfo['cmap'], $fontInfo['code_lens'], $fontInfo['diff_map']);
            }

            if ($this->globalCmap !== []) {
                return $this->decodeHexWithCmap($hex, $this->globalCmap, $this->globalCodeLens, []);
            }

            $bin = @hex2bin($hex);
            if (!is_string($bin) || $bin === '') {
                return '';
            }
            if (($fontInfo !== null && $fontInfo['is_two_byte']) || str_starts_with($bin, "\xFE\xFF")) {
                if (str_starts_with($bin, "\xFE\xFF")) {
                    $bin = substr($bin, 2);
                }
                return $this->binaryUtf16BeToUtf8($bin);
            }
            return $this->decodeWinAnsiBytes($bin, $fontInfo['diff_map'] ?? []);
        }

        // Literal PDF-sträng (...) -> redan avescaperad till råa bytes
        $rawBytes = (string) $token['value'];
        if ($rawBytes === '') {
            return '';
        }

        if ($fontInfo !== null && $fontInfo['cmap'] !== []) {
            $hex = strtoupper(bin2hex($rawBytes));
            $decoded = $this->decodeHexWithCmap($hex, $fontInfo['cmap'], $fontInfo['code_lens'], $fontInfo['diff_map']);
            if ($decoded !== '') {
                return $decoded;
            }
        }

        if (str_starts_with($rawBytes, "\xFE\xFF")) {
            return $this->binaryUtf16BeToUtf8(substr($rawBytes, 2));
        }

        if (mb_check_encoding($rawBytes, 'UTF-8') && preg_match('/[\xC0-\xF7][\x80-\xBF]/', $rawBytes) === 1) {
            return $rawBytes;
        }

        return $this->decodeWinAnsiBytes($rawBytes, $fontInfo['diff_map'] ?? []);
    }

    /**
     * @param array<string, string> $cmap
     * @param list<int> $codeLens
     * @param array<int, string> $diffMap
     */
    private function decodeHexWithCmap(string $hex, array $cmap, array $codeLens, array $diffMap): string
    {
        $totalBytes = (int) (strlen($hex) / 2);
        $lens = $codeLens !== [] ? $codeLens : [2, 1];
        $out = '';
        $pos = 0;

        while ($pos < $totalBytes) {
            $matched = false;
            foreach ($lens as $bLen) {
                if ($pos + $bLen > $totalBytes) {
                    continue;
                }
                $key = substr($hex, $pos * 2, $bLen * 2);
                if (isset($cmap[$key])) {
                    $out .= $cmap[$key];
                    $pos += $bLen;
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $byteHex = substr($hex, $pos * 2, 2);
                $byteVal = (int) hexdec($byteHex);
                if ($pos + 2 <= $totalBytes && in_array(2, $lens, true)) {
                    $two = substr($hex, $pos * 2, 4);
                    $u = (int) hexdec($two);
                    if ($u >= 0x20 && $u <= 0x7E) {
                        $out .= chr($u);
                    }
                    $pos += 2;
                } else {
                    $out .= $diffMap[$byteVal] ?? $this->winAnsiByteToUtf8($byteVal);
                    $pos += 1;
                }
            }
        }

        return $out;
    }

    /**
     * @param array<int, string> $diffMap
     */
    private function decodeWinAnsiBytes(string $bytes, array $diffMap): string
    {
        $out = '';
        $len = strlen($bytes);
        for ($i = 0; $i < $len; $i++) {
            $b = ord($bytes[$i]);
            $out .= $diffMap[$b] ?? $this->winAnsiByteToUtf8($b);
        }
        return $out;
    }

    private function winAnsiByteToUtf8(int $byte): string
    {
        if ($byte < 0x80) {
            return chr($byte);
        }
        if (isset(self::WIN_ANSI_EXT[$byte])) {
            return mb_chr(self::WIN_ANSI_EXT[$byte], 'UTF-8');
        }
        return mb_chr($byte, 'UTF-8');
    }

    /**
     * Grupperar textfragment per visuell Y-rad (±2.0 pt), sorterar på X och behåller
     * cellernas start-/slut-X-koordinater för sammanfogning av radbrutna beskrivningar.
     *
     * @param list<array{x: float, y: float, x_end: float, size: float, text: string}> $fragments
     * @return list<array{page: int, y: float, cells: list<array{text: string, x: float, x_end: float}>}>
     */
    private function reconstructPositionedRows(array $fragments, int $pageIndex): array
    {
        if ($fragments === []) {
            return [];
        }

        // Sortera uppifrån och ned (fallande Y), sedan vänster till höger (stigande X)
        usort($fragments, static function (array $a, array $b): int {
            if (abs($a['y'] - $b['y']) > 2.0) {
                return $b['y'] <=> $a['y'];
            }
            return $a['x'] <=> $b['x'];
        });

        /** @var list<array{y: float, items: list<array{x: float, y: float, x_end: float, size: float, text: string}>}> $lines */
        $lines = [];
        foreach ($fragments as $frag) {
            $placed = false;
            foreach ($lines as &$line) {
                if (abs($frag['y'] - $line['y']) <= 2.0) {
                    $line['items'][] = $frag;
                    $placed = true;
                    break;
                }
            }
            unset($line);
            if (!$placed) {
                $lines[] = [
                    'y'     => $frag['y'],
                    'items' => [$frag],
                ];
            }
        }

        $rows = [];
        foreach ($lines as $line) {
            $items = $line['items'];
            usort($items, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);

            $cells = [];
            $currentText = '';
            $currentStartX = 0.0;
            $prevEndX = null;
            $prevSize = 10.0;

            foreach ($items as $item) {
                $text = $item['text'];
                $colGapThreshold = max(12.0, max($prevSize, $item['size']) * 1.3);
                $spaceGapThreshold = max(1.5, min($prevSize, $item['size']) * 0.18);

                if ($prevEndX === null) {
                    $currentText = $text;
                    $currentStartX = $item['x'];
                } else {
                    $gap = $item['x'] - $prevEndX;
                    if ($gap >= $colGapThreshold) {
                        if (trim($currentText) !== '') {
                            $cells[] = [
                                'text'  => trim($currentText),
                                'x'     => $currentStartX,
                                'x_end' => $prevEndX,
                            ];
                        }
                        $currentText = $text;
                        $currentStartX = $item['x'];
                    } elseif ($gap >= $spaceGapThreshold && !str_ends_with($currentText, ' ') && !str_starts_with($text, ' ')) {
                        $currentText .= ' ' . $text;
                    } else {
                        $currentText .= $text;
                    }
                }

                $prevEndX = max($prevEndX ?? $item['x_end'], $item['x_end']);
                $prevSize = $item['size'];
            }

            if (trim($currentText) !== '') {
                $cells[] = [
                    'text'  => trim($currentText),
                    'x'     => $currentStartX,
                    'x_end' => $prevEndX ?? $currentStartX,
                ];
            }

            if ($cells !== []) {
                $rows[] = [
                    'page'  => $pageIndex,
                    'y'     => $line['y'],
                    'cells' => $cells,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param list<list<array{page: int, y: float, cells: list<array{text: string, x: float, x_end: float}>}>> $positionedPages
     * @return list<string>
     */
    private function detectPrimaryTransactionHeader(array $positionedPages): array
    {
        $best = [];
        $bestScore = 0;
        $firstPage = $positionedPages[0] ?? [];

        foreach ($firstPage as $row) {
            $texts = array_map(static fn (array $c): string => $c['text'], $row['cells']);
            if (count($texts) < 2) {
                continue;
            }
            $matchedAliases = [];
            foreach ($texts as $t) {
                $alias = BankRowNormalizer::canonicalizeHeaderAlias($t);
                if ($alias !== null) {
                    $matchedAliases[$alias] = true;
                }
            }
            $score = count($matchedAliases);
            if ($score >= 2 && isset($matchedAliases['booking_date']) && $score > $bestScore) {
                $bestScore = $score;
                $best = $texts;
            }
        }

        return $best;
    }

    /**
     * @param list<string> $cells
     * @param list<string> $targetHeader
     */
    private function matchesHeaderRow(array $cells, array $targetHeader): bool
    {
        $normA = array_values(array_filter(array_map(static fn (string $c): string => preg_replace('/[\s.:]+/u', '', mb_strtolower(trim($c), 'UTF-8')) ?? '', $cells)));
        $normB = array_values(array_filter(array_map(static fn (string $c): string => preg_replace('/[\s.:]+/u', '', mb_strtolower(trim($c), 'UTF-8')) ?? '', $targetHeader)));
        if ($normA === [] || $normB === []) {
            return false;
        }
        if ($normA === $normB) {
            return true;
        }
        if (count($normA) >= 3 && count($normB) >= 3) {
            $inter = count(array_intersect($normA, $normB));
            $union = count(array_unique(array_merge($normA, $normB)));
            return $union > 0 && ($inter / $union) >= 0.8;
        }
        return false;
    }

    /**
     * @param list<string> $cells
     */
    private function rowLooksLikeTransaction(array $cells): bool
    {
        if (count($cells) < 2) {
            return false;
        }
        if (BankRowNormalizer::normalizeDate($cells[0]) === null) {
            return false;
        }
        for ($i = 1; $i < count($cells); $i++) {
            if ($this->cellLooksLikeAmount($cells[$i])) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<string> $cells
     */
    private function hasRowDate(array $cells): bool
    {
        if ($cells === []) {
            return false;
        }
        return BankRowNormalizer::normalizeDate($cells[0]) !== null;
    }

    /**
     * @param list<string> $cells
     */
    private function hasRowAmount(array $cells): bool
    {
        foreach ($cells as $c) {
            if ($this->cellLooksLikeAmount($c)) {
                return true;
            }
        }
        return false;
    }

    private function cellLooksLikeAmount(string $cell): bool
    {
        $trimmed = trim(str_replace(["\u{00A0}", "\u{202F}", "\u{2013}", "\u{2212}"], [' ', ' ', '-', '-'], $cell));
        if ($trimmed === '') {
            return false;
        }
        return preg_match('/^[+\-]?\d{1,3}(?:[ .]?\d{3})*[,.]\d{2}(?:\s*(?:SEK|kr))?$/iu', $trimmed) === 1
            || preg_match('/^[+\-]?\d+[,.]\d{2}(?:\s*(?:SEK|kr))?$/iu', $trimmed) === 1;
    }

    private function isPageNumberLine(string $text): bool
    {
        return preg_match('/^(?:sid(?:a)?|page)\s*\d+\s*(?:\(\d+\)|(?:av|of|\/)\s*\d+)$/iu', trim($text)) === 1;
    }

    private function hasInstitutionFooterMarker(string $text): bool
    {
        return preg_match('/\b(?:org\.?\s*nr|säte\s*:|aktiebolag|bankaktiebolag|postadress|besöksadress|telefon|www\.|swift|bic\s*:|sparbank|\(publ\))\b/iu', $text) === 1;
    }

    private function looksLikeLegalDisclaimer(string $text): bool
    {
        return preg_match('/\b(?:insättningsgaranti|riksgälden|finansinspektionen|kontovillkor|reklamation|allmänna villkor)\b/iu', $text) === 1;
    }

    /**
     * Tokeniserar en PDF content stream till strängar, hex-strängar, tal, namn, arrayer och operatorer.
     *
     * @return list<array{type: string, value: mixed}>
     */
    private function tokenizeContentStream(string $stream): array
    {
        $tokens = [];
        $len = strlen($stream);
        $i = 0;

        while ($i < $len) {
            $ch = $stream[$i];

            if (ctype_space($ch)) {
                $i++;
                continue;
            }

            // Kommentar
            if ($ch === '%') {
                while ($i < $len && $stream[$i] !== "\n" && $stream[$i] !== "\r") {
                    $i++;
                }
                continue;
            }

            // Array [...]
            if ($ch === '[') {
                $i++;
                $arr = [];
                while ($i < $len && $stream[$i] !== ']') {
                    $subTok = $this->readNextToken($stream, $i, $len);
                    if ($subTok === null) {
                        break;
                    }
                    $arr[] = $subTok;
                }
                if ($i < $len && $stream[$i] === ']') {
                    $i++;
                }
                $tokens[] = ['type' => 'array', 'value' => $arr];
                continue;
            }

            // Inline dictionary <<...>> (hoppa över i content stream)
            if ($ch === '<' && $i + 1 < $len && $stream[$i + 1] === '<') {
                $end = $this->findBalancedDictEnd($stream, $i);
                $i = $end !== null ? $end : ($i + 2);
                continue;
            }

            $tok = $this->readNextToken($stream, $i, $len);
            if ($tok === null) {
                break;
            }
            $tokens[] = $tok;
        }

        return $tokens;
    }

    /**
     * @return array{type: string, value: mixed}|null
     */
    private function readNextToken(string $stream, int &$i, int $len): ?array
    {
        while ($i < $len && ctype_space($stream[$i])) {
            $i++;
        }
        if ($i >= $len) {
            return null;
        }

        $ch = $stream[$i];

        if ($ch === ']') {
            return null;
        }

        // Literal-sträng (...)
        if ($ch === '(') {
            $i++;
            $depth = 1;
            $out = '';
            while ($i < $len && $depth > 0) {
                $c = $stream[$i++];
                if ($c === '\\' && $i < $len) {
                    $next = $stream[$i++];
                    if ($next === 'n') {
                        $out .= "\n";
                    } elseif ($next === 'r') {
                        $out .= "\r";
                    } elseif ($next === 't') {
                        $out .= "\t";
                    } elseif ($next === 'b') {
                        $out .= "\x08";
                    } elseif ($next === 'f') {
                        $out .= "\x0C";
                    } elseif ($next === '(' || $next === ')' || $next === '\\') {
                        $out .= $next;
                    } elseif ($next === "\r") {
                        if ($i < $len && $stream[$i] === "\n") {
                            $i++;
                        }
                    } elseif ($next === "\n") {
                        // Radfortsättning
                    } elseif ($next >= '0' && $next <= '7') {
                        $oct = $next;
                        for ($k = 0; $k < 2 && $i < $len && $stream[$i] >= '0' && $stream[$i] <= '7'; $k++) {
                            $oct .= $stream[$i++];
                        }
                        $out .= chr(octdec($oct) & 0xFF);
                    } else {
                        $out .= $next;
                    }
                } elseif ($c === '(') {
                    $depth++;
                    $out .= $c;
                } elseif ($c === ')') {
                    $depth--;
                    if ($depth > 0) {
                        $out .= $c;
                    }
                } else {
                    $out .= $c;
                }
            }
            return ['type' => 'str', 'value' => $out];
        }

        // Hex-sträng <...>
        if ($ch === '<') {
            $i++;
            $hex = '';
            while ($i < $len && $stream[$i] !== '>') {
                if (!ctype_space($stream[$i])) {
                    $hex .= $stream[$i];
                }
                $i++;
            }
            if ($i < $len && $stream[$i] === '>') {
                $i++;
            }
            return ['type' => 'hex', 'value' => $hex];
        }

        // Namn /Foo
        if ($ch === '/') {
            $i++;
            $start = $i;
            while ($i < $len && !ctype_space($stream[$i]) && !str_contains('()<>[]{}/%', $stream[$i])) {
                $i++;
            }
            return ['type' => 'name', 'value' => substr($stream, $start, $i - $start)];
        }

        // Tal eller operator
        $start = $i;
        while ($i < $len && !ctype_space($stream[$i]) && !str_contains('()<>[]{}/%', $stream[$i])) {
            $i++;
        }
        $word = substr($stream, $start, $i - $start);
        if ($word === '') {
            $i++;
            return ['type' => 'op', 'value' => ''];
        }

        if (is_numeric($word)) {
            return ['type' => 'num', 'value' => (float) $word];
        }

        return ['type' => 'op', 'value' => $word];
    }

    /**
     * @param list<array{type: string, value: mixed}> $operands
     * @return list<float>
     */
    private function extractFloats(array $operands, int $count): array
    {
        $slice = array_slice($operands, -$count);
        return array_map(static fn (array $t): float => $t['type'] === 'num' ? (float) $t['value'] : 0.0, $slice);
    }

    /**
     * @param list<float> $m1
     * @param list<float> $m2
     * @return list<float>
     */
    private function multiplyMatrices(array $m1, array $m2): array
    {
        return [
            $m1[0] * $m2[0] + $m1[1] * $m2[2],
            $m1[0] * $m2[1] + $m1[1] * $m2[3],
            $m1[2] * $m2[0] + $m1[3] * $m2[2],
            $m1[2] * $m2[1] + $m1[3] * $m2[3],
            $m1[4] * $m2[0] + $m1[5] * $m2[2] + $m2[4],
            $m1[4] * $m2[1] + $m1[5] * $m2[3] + $m2[5],
        ];
    }

    private function estimateTextWidth(string $text, float $fontSize): float
    {
        $charCount = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        return $charCount * $fontSize * 0.50;
    }

    private function streamHasTextOperators(string $stream): bool
    {
        return str_contains($stream, 'Tj')
            || str_contains($stream, 'TJ')
            || preg_match('/[\)\>]\s*[\'"]/', $stream) === 1;
    }

    private function findBalancedDictEnd(string $content, int $startPos): ?int
    {
        $len = strlen($content);
        if ($startPos + 1 >= $len || $content[$startPos] !== '<' || $content[$startPos + 1] !== '<') {
            return null;
        }
        $depth = 1;
        $i = $startPos + 2;
        while ($i < $len && $depth > 0) {
            $c = $content[$i];
            if ($c === '(') {
                $i++;
                $pDepth = 1;
                while ($i < $len && $pDepth > 0) {
                    if ($content[$i] === '\\') {
                        $i += 2;
                        continue;
                    }
                    if ($content[$i] === '(') {
                        $pDepth++;
                    } elseif ($content[$i] === ')') {
                        $pDepth--;
                    }
                    $i++;
                }
                continue;
            }
            if ($c === '<' && $i + 1 < $len && $content[$i + 1] === '<') {
                $depth++;
                $i += 2;
                continue;
            }
            if ($c === '>' && $i + 1 < $len && $content[$i + 1] === '>') {
                $depth--;
                $i += 2;
                continue;
            }
            $i++;
        }
        return $depth === 0 ? $i : null;
    }

    private function extractDictEntry(string $dict, string $key): ?string
    {
        if ($dict === '') {
            return null;
        }
        if (preg_match('/\/' . preg_quote($key, '/') . '(?![A-Za-z0-9])\s*/', $dict, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $pos = (int) $m[0][1] + strlen($m[0][0]);
        $len = strlen($dict);
        if ($pos >= $len) {
            return null;
        }

        if ($pos + 1 < $len && $dict[$pos] === '<' && $dict[$pos + 1] === '<') {
            $end = $this->findBalancedDictEnd($dict, $pos);
            return $end !== null ? substr($dict, $pos, $end - $pos) : null;
        }

        if ($dict[$pos] === '[') {
            $depth = 1;
            $i = $pos + 1;
            while ($i < $len && $depth > 0) {
                if ($dict[$i] === '[') {
                    $depth++;
                } elseif ($dict[$i] === ']') {
                    $depth--;
                }
                $i++;
            }
            return substr($dict, $pos, $i - $pos);
        }

        if (preg_match('/^(\d+\s+\d+\s+R)/', substr($dict, $pos), $rm) === 1) {
            return $rm[1];
        }

        if ($dict[$pos] === '/') {
            if (preg_match('/^\/([^\s\/<>\[\]()]+)/', substr($dict, $pos), $nm) === 1) {
                return '/' . $nm[1];
            }
        }

        if (preg_match('/^([^\s\/<>\[\]()]+)/', substr($dict, $pos), $vm) === 1) {
            return $vm[1];
        }

        return null;
    }

    private function dereferenceDictOrBody(string $entry): string
    {
        $trimmed = trim($entry);
        if (preg_match('/^(\d+)\s+\d+\s+R$/', $trimmed, $rm) === 1) {
            $obj = $this->objects[(int) $rm[1]] ?? null;
            if ($obj !== null) {
                return $obj['dict'] !== '' ? $obj['dict'] : $obj['body'];
            }
            return '';
        }
        return $trimmed;
    }

    private function getDictName(string $dict, string $key): string
    {
        $entry = $this->extractDictEntry($dict, $key);
        if ($entry === null) {
            return '';
        }
        return ltrim(trim($entry), '/');
    }

    private function getDictInt(string $dict, string $key): ?int
    {
        $entry = $this->extractDictEntry($dict, $key);
        if ($entry === null) {
            return null;
        }
        $trimmed = trim($entry);
        return preg_match('/^-?\d+$/', $trimmed) === 1 ? (int) $trimmed : null;
    }
}
