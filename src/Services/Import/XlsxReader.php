<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Ren PHP .xlsx/.xlsm-läsare byggd enbart på inbyggda ZipArchive + SimpleXML (0 vendor/-beroenden).
 *
 * - Stöder både Transitional OOXML och Strict OOXML namespaces.
 * - Mappar varje <c>-nod strikt via dess r-attribut (t.ex. r="E10" -> rad 10, kolumn 'E').
 * - Hanterar samtliga Excel-celltyper inkl. formelresultat:
 *     t="s" (sharedStrings inkl. rich-text <r><t>), t="str" (formelsträng i <v>),
 *     t="inlineStr" (<is><t> / <is><r><t>), t="b" (1/0), t="n"/utebliven t (cachat <v> även med <f>-nod).
 */
final class XlsxReader
{
    private const NS_MAIN_TRANSITIONAL = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NS_REL_TRANSITIONAL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_REL_STRICT = 'http://purl.oclc.org/ooxml/officeDocument/2006/relationships';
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
     * Hittar fliknamn via exakt trimmad matchning först, sedan skiftläges-/blankstegsokänslig fallback.
     */
    public function findSheetName(string $targetName): ?string
    {
        $exactTrimmed = trim($targetName);
        foreach (array_keys($this->sheetPaths) as $name) {
            if (trim($name) === $exactTrimmed) {
                return $name;
            }
        }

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
            $sheetPath = $this->sheetPaths[$sheetName];
            $xmlContent = $zip->getFromName($sheetPath);
            if ($xmlContent === false) {
                throw new RuntimeException(sprintf('Kunde inte läsa XML-data för fliken "%s" (%s).', $sheetName, $sheetPath));
            }
        } finally {
            $zip->close();
        }

        $sheetXml = $this->parseXml($xmlContent);
        $mainNs = $this->detectMainNamespace($sheetXml);

        $sheetData = $this->childNodes($sheetXml, 'sheetData', $mainNs);
        if (count($sheetData) === 0) {
            return [];
        }

        $rowNodes = $this->childNodes($sheetData[0], 'row', $mainNs);
        $rows = [];
        $fallbackRowNum = 0;

        foreach ($rowNodes as $rowNode) {
            $rowAttrs = $rowNode->attributes();
            $rowNum = (isset($rowAttrs['r']) && ctype_digit((string) $rowAttrs['r']))
                ? (int) (string) $rowAttrs['r']
                : ($fallbackRowNum + 1);
            $fallbackRowNum = $rowNum;

            $cellNodes = $this->childNodes($rowNode, 'c', $mainNs);
            $rowMap = [];
            $hasNonEmpty = false;

            foreach ($cellNodes as $cell) {
                $attrs = $cell->attributes();
                $ref = isset($attrs['r']) ? trim((string) $attrs['r']) : '';
                if ($ref === '' || preg_match('/^([A-Z]+)(\d+)$/i', $ref, $m) !== 1) {
                    continue;
                }

                $colLetter = strtoupper($m[1]);
                $cellRowNum = (int) $m[2];
                if ($cellRowNum > 0) {
                    $rowNum = $cellRowNum;
                }

                $type = isset($attrs['t']) ? (string) $attrs['t'] : '';
                $value = $this->extractCellValue($cell, $type, $mainNs);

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

            // Mappa rId => normaliserad ZIP-sökväg (hanterar både /xl/worksheets/sheet7.xml, xl/worksheets/sheet7.xml och worksheets/sheet7.xml)
            $relsXml = $this->parseXml($relsXmlStr);
            $relNs = $this->detectMainNamespace($relsXml, self::NS_PKG_REL);
            $relNodes = $this->childNodes($relsXml, 'Relationship', $relNs);

            $relMap = [];
            foreach ($relNodes as $rel) {
                $attrs = $rel->attributes();
                $id = (string) ($attrs['Id'] ?? '');
                $target = (string) ($attrs['Target'] ?? '');
                if ($id !== '' && $target !== '') {
                    $relMap[$id] = $this->resolveWorksheetZipPath($zip, $target);
                }
            }

            $wbXml = $this->parseXml($workbookXmlStr);
            $wbMainNs = $this->detectMainNamespace($wbXml);
            $sheetsContainer = $this->childNodes($wbXml, 'sheets', $wbMainNs);
            if (count($sheetsContainer) === 0) {
                throw new RuntimeException('Inga arbetsblad hittades i Excel-filen.');
            }

            $sheetNodes = $this->childNodes($sheetsContainer[0], 'sheet', $wbMainNs);
            $docNamespaces = $wbXml->getNamespaces(true);

            foreach ($sheetNodes as $sheet) {
                $attrs = $sheet->attributes();
                $name = (string) ($attrs['name'] ?? '');
                $rId = $this->extractRelationshipId($sheet, $docNamespaces);

                if ($name !== '' && $rId !== '' && isset($relMap[$rId])) {
                    $this->sheetPaths[$name] = $relMap[$rId];
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @param array<string, string> $docNamespaces
     */
    private function extractRelationshipId(SimpleXMLElement $sheet, array $docNamespaces): string
    {
        foreach ([self::NS_REL_TRANSITIONAL, self::NS_REL_STRICT] as $nsUri) {
            $relAttrs = $sheet->attributes($nsUri);
            if (isset($relAttrs['id']) && (string) $relAttrs['id'] !== '') {
                return (string) $relAttrs['id'];
            }
        }

        foreach ($docNamespaces as $nsUri) {
            if (str_contains($nsUri, 'relationships')) {
                $relAttrs = $sheet->attributes($nsUri);
                if (isset($relAttrs['id']) && (string) $relAttrs['id'] !== '') {
                    return (string) $relAttrs['id'];
                }
            }
        }

        $attrs = $sheet->attributes();
        return (string) ($attrs['id'] ?? '');
    }

    /**
     * Normaliserar Target-sökvägar (ltrim '/' samt både xl/worksheets/sheet7.xml och worksheets/sheet7.xml)
     * och verifierar direkt mot ZIP-arkivet.
     */
    private function resolveWorksheetZipPath(ZipArchive $zip, string $target): string
    {
        $normalized = ltrim(str_replace('\\', '/', trim($target)), '/');

        // Normalisera ev. ".." och "." segment
        $cleanPath = static function (string $path): string {
            $parts = explode('/', $path);
            $stack = [];
            foreach ($parts as $part) {
                if ($part === '' || $part === '.') {
                    continue;
                }
                if ($part === '..') {
                    array_pop($stack);
                    continue;
                }
                $stack[] = $part;
            }
            return implode('/', $stack);
        };

        $candidates = [];
        if (str_starts_with($normalized, 'xl/')) {
            $candidates[] = $cleanPath($normalized);
        } else {
            $candidates[] = $cleanPath('xl/' . $normalized);
            $candidates[] = $cleanPath($normalized);
        }

        foreach ($candidates as $cand) {
            if ($cand !== '' && $zip->locateName($cand) !== false) {
                return $cand;
            }
        }

        // Fall back till case-insensitive sökning i ZIP-arkivet
        foreach ($candidates as $cand) {
            if ($cand !== '' && $zip->locateName($cand, ZipArchive::FL_NOCASE) !== false) {
                $idx = $zip->locateName($cand, ZipArchive::FL_NOCASE);
                if ($idx !== false) {
                    $actual = $zip->getNameIndex($idx);
                    if (is_string($actual)) {
                        return $actual;
                    }
                }
            }
        }

        return $candidates[0] ?? $normalized;
    }

    /**
     * Parsar xl/sharedStrings.xml med strikt stöd för både vanliga <t>-noder och rich-text <r><t>-noder.
     */
    private function parseSharedStrings(string $xmlContent): void
    {
        $xml = $this->parseXml($xmlContent);
        $mainNs = $this->detectMainNamespace($xml);
        $siNodes = $this->childNodes($xml, 'si', $mainNs);

        foreach ($siNodes as $si) {
            $this->sharedStrings[] = $this->extractRichTextContainer($si, $mainNs);
        }
    }

    private function extractRichTextContainer(SimpleXMLElement $container, string $mainNs): string
    {
        $tNodes = $this->childNodes($container, 't', $mainNs);
        if (count($tNodes) > 0) {
            $parts = [];
            foreach ($tNodes as $tNode) {
                $parts[] = (string) $tNode;
            }
            return implode('', $parts);
        }

        $rNodes = $this->childNodes($container, 'r', $mainNs);
        if (count($rNodes) > 0) {
            $parts = [];
            foreach ($rNodes as $run) {
                foreach ($this->childNodes($run, 't', $mainNs) as $tNode) {
                    $parts[] = (string) $tNode;
                }
            }
            return implode('', $parts);
        }

        return '';
    }

    /**
     * Läser cellvärdet ur en <c>-nod oavsett om cellen är sharedString (s), formelsträng (str),
     * inlineStr, boolean (b) eller numeriskt/cachat formelvärde (n / utan t-attribut med syskonnoden <f>).
     */
    private function extractCellValue(SimpleXMLElement $cell, string $type, string $mainNs): string
    {
        $vNodes = $this->childNodes($cell, 'v', $mainNs);
        $vVal = count($vNodes) > 0 ? (string) $vNodes[0] : null;

        if ($type === 's') {
            $idx = $vVal !== null && is_numeric(trim($vVal)) ? (int) trim($vVal) : -1;
            return trim($this->sharedStrings[$idx] ?? '');
        }

        if ($type === 'inlineStr') {
            $isNodes = $this->childNodes($cell, 'is', $mainNs);
            return count($isNodes) > 0 ? trim($this->extractRichTextContainer($isNodes[0], $mainNs)) : '';
        }

        if ($type === 'str') {
            return $vVal !== null ? trim($vVal) : '';
        }

        if ($type === 'b') {
            return $vVal !== null && trim($vVal) === '1' ? '1' : '0';
        }

        if ($type === 'e') {
            return '';
        }

        // Utan t-attribut eller t="n" (inkl. formelceller där <f> och cachat <v> samexisterar)
        return $vVal !== null ? trim($vVal) : '';
    }

    private function detectMainNamespace(SimpleXMLElement $xml, string $default = self::NS_MAIN_TRANSITIONAL): string
    {
        $namespaces = $xml->getDocNamespaces(false);
        if (isset($namespaces['']) && $namespaces[''] !== '') {
            return $namespaces[''];
        }
        $all = $xml->getDocNamespaces(true);
        foreach ($all as $uri) {
            if (is_string($uri) && $uri !== '' && !str_contains($uri, 'relationships')) {
                return $uri;
            }
        }
        return $default;
    }

    /**
     * @return list<SimpleXMLElement>
     */
    private function childNodes(SimpleXMLElement $parent, string $localName, string $mainNs): array
    {
        $nodes = [];

        if ($mainNs !== '') {
            $nsChildren = $parent->children($mainNs)->{$localName};
            if (count($nsChildren) > 0) {
                foreach ($nsChildren as $child) {
                    $nodes[] = $child;
                }
                return $nodes;
            }
        }

        $plain = $parent->{$localName};
        if (count($plain) > 0) {
            foreach ($plain as $child) {
                $nodes[] = $child;
            }
        }

        return $nodes;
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
        $collapsed = preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', trim($name))) ?? trim($name);
        return mb_strtolower($collapsed, 'UTF-8');
    }
}
