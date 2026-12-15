<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Ren PHP .xlsx/.xlsm-läsare byggd enbart på inbyggda ZipArchive + SimpleXML (0 vendor/-beroenden).
 *
 * Mappar varje <c>-nod strikt via dess r-attribut (t.ex. r="E10" -> rad 10, kolumn 'E')
 * så att utelämnade tomma celler i Excel-XML aldrig förskjuter kolumner.
 */
final class XlsxReader
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** @var array<string, string> Fliknamn => normaliserad intern ZIP-sökväg */
    private array $sheetPaths = [];

    /** @var list<string> */
    private array $sharedStrings = [];

    private string $filePath;

    public function __construct(string $filePath)
    {
        if (!extension_loaded('zip') || !extension_loaded('simplexml')) {
            throw new RuntimeException('PHP-tilläggen zip och simplexml krävs för Excel-import.');
        }

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException('Excel-filen kan inte läsas.');
        }

        $this->filePath = $filePath;
        $this->loadWorkbookMetadata();
    }

    /**
     * @return list<string>
     */
    public function getSheetNames(): array
    {
        return array_keys($this->sheetPaths);
    }

    /**
     * Hittar fliknamn skiftläges- och blankstegsokänsligt (t.ex. "Hjälp data" / "Inmatning budget").
     */
    public function findSheetName(string $targetName): ?string
    {
        $needle = $this->normalizeSheetName($targetName);
        foreach (array_keys($this->sheetPaths) as $name) {
            if ($this->normalizeSheetName($name) === $needle) {
                return $name;
            }
        }
        return null;
    }

    /**
     * Läser samtliga rader i en flik mappade på exakt Excel-radnummer (1-baserat)
     * och exakt kolumnbokstav ('A', 'B', ..., 'E', 'F', ..., 'P', 'AA') från varje <c r="..."> attribut.
     *
     * @return array<int, array<string, string>> [rowNumber => ['A' => '...', 'E' => '...']]
     */
    public function readSheetRowsByColumnLetter(string $sheetName): array
    {
        if (!isset($this->sheetPaths[$sheetName])) {
            throw new RuntimeException(sprintf('Fliken "%s" hittades inte i Excel-filen.', $sheetName));
        }

        $zip = new ZipArchive();
        if ($zip->open($this->filePath) !== true) {
            throw new RuntimeException('Kunde inte öppna Excel-filen som ZIP-arkiv.');
        }

        try {
            $xmlContent = $zip->getFromName($this->sheetPaths[$sheetName]);
            if ($xmlContent === false) {
                throw new RuntimeException(sprintf('Kunde inte läsa XML-data för fliken "%s".', $sheetName));
            }
        } finally {
            $zip->close();
        }

        $sheetXml = $this->parseXml($xmlContent);
        $sheetData = $sheetXml->children(self::NS_MAIN)->sheetData;
        if (count($sheetData) === 0) {
            $sheetData = $sheetXml->sheetData;
        }
        if (count($sheetData) === 0) {
            return [];
        }

        $rowNodes = $sheetData->children(self::NS_MAIN)->row;
        if (count($rowNodes) === 0) {
            $rowNodes = $sheetData->row;
        }

        $rows = [];
        $fallbackRowNum = 0;

        foreach ($rowNodes as $rowNode) {
            $rowAttrs = $rowNode->attributes();
            $rowNum = (isset($rowAttrs['r']) && ctype_digit((string) $rowAttrs['r']))
                ? (int) (string) $rowAttrs['r']
                : ($fallbackRowNum + 1);
            $fallbackRowNum = $rowNum;

            $cellNodes = $rowNode->children(self::NS_MAIN)->c;
            if (count($cellNodes) === 0) {
                $cellNodes = $rowNode->c;
            }

            $rowMap = [];
            $hasNonEmpty = false;

            foreach ($cellNodes as $cell) {
                $attrs = $cell->attributes();
                $ref = isset($attrs['r']) ? trim((string) $attrs['r']) : '';
                if ($ref === '' || preg_match('/^([A-Z]+)(\d+)$/i', $ref, $m) !== 1) {
                    // Strikt: utan giltigt cell-r-attribut (t.ex. "E10") kan vi inte lita på kolumnpositionen
                    continue;
                }

                $colLetter = strtoupper($m[1]);
                $cellRowNum = (int) $m[2];
                if ($cellRowNum > 0) {
                    $rowNum = $cellRowNum;
                }

                $type = isset($attrs['t']) ? (string) $attrs['t'] : '';
                $value = $this->extractCellValue($cell, $type);

                if ($value !== '') {
                    $hasNonEmpty = true;
                }
                $rowMap[$colLetter] = $value;
            }

            if ($hasNonEmpty) {
                $rows[$rowNum] = $rowMap;
            }
        }

        ksort($rows);
        return $rows;
    }

    /**
     * Bakåtkompatibel läsare som returnerar 0-indexerade kolumnarrayer baserat på strikta kolumnbokstäver.
     *
     * @return list<array<int, string>>
     */
    public function readSheetRows(string $sheetName): array
    {
        $byLetter = $this->readSheetRowsByColumnLetter($sheetName);
        $result = [];

        foreach ($byLetter as $rowMap) {
            $maxIdx = -1;
            $indexed = [];
            foreach ($rowMap as $colLetter => $val) {
                $idx = self::columnLetterToIndex($colLetter);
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
                $result[] = $dense;
            }
        }

        return $result;
    }

    public static function columnLetterToIndex(string $columnLetter): int
    {
        $letters = strtoupper(trim($columnLetter));
        if (preg_match('/^([A-Z]+)/', $letters, $m) !== 1) {
            return 0;
        }
        $letters = $m[1];
        $index = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - ord('A') + 1);
        }
        return $index - 1;
    }

    public static function indexToColumnLetter(int $index): string
    {
        $n = $index + 1;
        $letters = '';
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letters = chr(ord('A') + $rem) . $letters;
            $n = intdiv($n - 1, 26);
        }
        return $letters;
    }

    private function loadWorkbookMetadata(): void
    {
        $zip = new ZipArchive();
        if ($zip->open($this->filePath) !== true) {
            throw new RuntimeException('Ogiltig Excel-fil (kunde inte öppna ZIP-strukturen).');
        }

        try {
            $workbookXmlStr = $zip->getFromName('xl/workbook.xml');
            $relsXmlStr = $zip->getFromName('xl/_rels/workbook.xml.rels');

            if ($workbookXmlStr === false || $relsXmlStr === false) {
                throw new RuntimeException('Excel-filen saknar workbook.xml eller workbook.xml.rels.');
            }

            // Ladda sharedStrings.xml om den finns (inkl. rich-text <r><t>-noder)
            $sharedXmlStr = $zip->getFromName('xl/sharedStrings.xml');
            if ($sharedXmlStr !== false) {
                $this->parseSharedStrings($sharedXmlStr);
            }

            // Mappa rId => normaliserad ZIP-sökväg oavsett om Target är relativ eller absolut
            $relsXml = $this->parseXml($relsXmlStr);
            $relMap = [];
            $relNodes = $relsXml->children(self::NS_PKG_REL)->Relationship;
            if (count($relNodes) === 0) {
                $relNodes = $relsXml->Relationship;
            }
            foreach ($relNodes as $rel) {
                $attrs = $rel->attributes();
                $id = (string) ($attrs['Id'] ?? '');
                $target = (string) ($attrs['Target'] ?? '');
                if ($id !== '' && $target !== '') {
                    $relMap[$id] = $this->resolveZipTarget('xl', $target);
                }
            }

            $wbXml = $this->parseXml($workbookXmlStr);
            $sheetsContainer = $wbXml->children(self::NS_MAIN)->sheets;
            if (count($sheetsContainer) === 0) {
                $sheetsContainer = $wbXml->sheets;
            }
            if (count($sheetsContainer) === 0) {
                throw new RuntimeException('Inga arbetsblad hittades i Excel-filen.');
            }

            $sheetNodes = $sheetsContainer->children(self::NS_MAIN)->sheet;
            if (count($sheetNodes) === 0) {
                $sheetNodes = $sheetsContainer->sheet;
            }

            foreach ($sheetNodes as $sheet) {
                $attrs = $sheet->attributes();
                $relAttrs = $sheet->attributes(self::NS_REL);
                $name = (string) ($attrs['name'] ?? '');
                $rId = (string) ($relAttrs['id'] ?? $attrs['id'] ?? '');

                if ($name !== '' && $rId !== '' && isset($relMap[$rId])) {
                    $this->sheetPaths[$name] = $relMap[$rId];
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Parsar xl/sharedStrings.xml med strikt stöd för både vanliga <t>-noder och rich-text <r><t>-noder.
     */
    private function parseSharedStrings(string $xmlContent): void
    {
        $xml = $this->parseXml($xmlContent);
        $siNodes = $xml->children(self::NS_MAIN)->si;
        if (count($siNodes) === 0) {
            $siNodes = $xml->si;
        }

        foreach ($siNodes as $si) {
            $this->sharedStrings[] = $this->extractRichTextContainer($si);
        }
    }

    private function extractRichTextContainer(SimpleXMLElement $container): string
    {
        $main = $container->children(self::NS_MAIN);

        // Vanlig enkel sträng: <si><t>Text</t></si> eller <is><t>Text</t></is>
        if (count($main->t) > 0) {
            $parts = [];
            foreach ($main->t as $tNode) {
                $parts[] = (string) $tNode;
            }
            return implode('', $parts);
        }

        // Rich-text-runs: <si><r><rPr>...</rPr><t>Del 1</t></r><r><t>Del 2</t></r></si>
        if (count($main->r) > 0) {
            $parts = [];
            foreach ($main->r as $run) {
                $runMain = $run->children(self::NS_MAIN);
                if (count($runMain->t) > 0) {
                    foreach ($runMain->t as $tNode) {
                        $parts[] = (string) $tNode;
                    }
                } elseif (count($run->t) > 0) {
                    foreach ($run->t as $tNode) {
                        $parts[] = (string) $tNode;
                    }
                }
            }
            return implode('', $parts);
        }

        // Fallback utan namespace
        if (count($container->t) > 0) {
            $parts = [];
            foreach ($container->t as $tNode) {
                $parts[] = (string) $tNode;
            }
            return implode('', $parts);
        }

        if (count($container->r) > 0) {
            $parts = [];
            foreach ($container->r as $run) {
                foreach ($run->t as $tNode) {
                    $parts[] = (string) $tNode;
                }
            }
            return implode('', $parts);
        }

        return '';
    }

    private function extractCellValue(SimpleXMLElement $cell, string $type): string
    {
        $main = $cell->children(self::NS_MAIN);
        $vNode = count($main->v) > 0 ? $main->v : (count($cell->v) > 0 ? $cell->v : null);

        if ($type === 's') {
            $idx = $vNode !== null ? (int) (string) $vNode : -1;
            return trim($this->sharedStrings[$idx] ?? '');
        }

        if ($type === 'inlineStr') {
            $isNode = count($main->is) > 0 ? $main->is : (count($cell->is) > 0 ? $cell->is : null);
            return $isNode !== null ? trim($this->extractRichTextContainer($isNode)) : '';
        }

        if ($type === 'str') {
            return $vNode !== null ? trim((string) $vNode) : '';
        }

        if ($type === 'b') {
            return ((string) $vNode) === '1' ? 'TRUE' : 'FALSE';
        }

        if ($type === 'e') {
            // Formel-felvärden som #N/A eller #REF! ignoreras som tomma
            return '';
        }

        return $vNode !== null ? trim((string) $vNode) : '';
    }

    private function resolveZipTarget(string $baseDir, string $target): string
    {
        $normalized = str_replace('\\', '/', trim($target));
        if (str_starts_with($normalized, '/')) {
            return ltrim($normalized, '/');
        }

        $segments = explode('/', trim($baseDir, '/') . '/' . $normalized);
        $resolved = [];
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($resolved);
                continue;
            }
            $resolved[] = $seg;
        }

        return implode('/', $resolved);
    }

    private function parseXml(string $xmlContent): SimpleXMLElement
    {
        $prev = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($xmlContent, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
            if ($xml === false) {
                throw new RuntimeException('Kunde inte tolka XML i Excel-filen.');
            }
            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    private function normalizeSheetName(string $name): string
    {
        $lower = mb_strtolower(trim($name), 'UTF-8');
        return preg_replace('/\s+/u', ' ', $lower) ?? $lower;
    }
}
