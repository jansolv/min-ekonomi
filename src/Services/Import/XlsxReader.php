<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Ren PHP .xlsx/.xlsm-läsare byggd enbart på inbyggda ZipArchive + SimpleXML (0 vendor/-beroenden).
 */
final class XlsxReader
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** @var array<string, string> Fliknamn => intern ZIP-sökväg */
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
     * Läser samtliga rader i en namngiven flik som 0-indexerade kolumnarrayer.
     *
     * @return list<array<int, string>>
     */
    public function readSheetRows(string $sheetName): array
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
        $sheetXml->registerXPathNamespace('m', self::NS_MAIN);

        $rows = [];
        $sheetData = $sheetXml->children(self::NS_MAIN)->sheetData ?? $sheetXml->sheetData;
        if (!$sheetData) {
            return [];
        }

        $rowNodes = $sheetData->children(self::NS_MAIN)->row;
        if (count($rowNodes) === 0) {
            $rowNodes = $sheetData->row;
        }

        foreach ($rowNodes as $rowNode) {
            $rowValues = [];
            $maxCol = -1;
            $autoCol = 0;

            $cellNodes = $rowNode->children(self::NS_MAIN)->c;
            if (count($cellNodes) === 0) {
                $cellNodes = $rowNode->c;
            }

            foreach ($cellNodes as $cell) {
                $attrs = $cell->attributes();
                $ref = isset($attrs['r']) ? (string) $attrs['r'] : '';
                $colIdx = $ref !== '' ? self::columnReferenceToIndex($ref) : $autoCol;
                $autoCol = $colIdx + 1;

                $type = isset($attrs['t']) ? (string) $attrs['t'] : '';
                $value = $this->extractCellValue($cell, $type);

                $rowValues[$colIdx] = $value;
                if ($colIdx > $maxCol) {
                    $maxCol = $colIdx;
                }
            }

            if ($maxCol >= 0) {
                $normalized = [];
                $hasNonEmpty = false;
                for ($c = 0; $c <= $maxCol; $c++) {
                    $val = $rowValues[$c] ?? '';
                    if ($val !== '') {
                        $hasNonEmpty = true;
                    }
                    $normalized[$c] = $val;
                }
                if ($hasNonEmpty) {
                    $rows[] = $normalized;
                }
            }
        }

        return $rows;
    }

    public static function columnReferenceToIndex(string $cellRef): int
    {
        if (preg_match('/^([A-Z]+)/i', $cellRef, $m) !== 1) {
            return 0;
        }
        $letters = strtoupper($m[1]);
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
                throw new RuntimeException('Excel-filen saknar workbook.xml eller relationer.');
            }

            // Ladda sharedStrings om de finns
            $sharedXmlStr = $zip->getFromName('xl/sharedStrings.xml');
            if ($sharedXmlStr !== false) {
                $this->parseSharedStrings($sharedXmlStr);
            }

            // Mappa rId => target-sökväg
            $relsXml = $this->parseXml($relsXmlStr);
            $relMap = [];
            $relNodes = $relsXml->children(self::NS_PKG_REL)->Relationship;
            if (count($relNodes) === 0) {
                $relNodes = $relsXml->Relationship;
            }
            foreach ($relNodes as $rel) {
                $attrs = $rel->attributes();
                $id = (string) ($attrs['Id'] ?? '');
                $target = ltrim((string) ($attrs['Target'] ?? ''), '/');
                if ($id !== '' && $target !== '') {
                    if (!str_starts_with($target, 'xl/')) {
                        $target = 'xl/' . $target;
                    }
                    $relMap[$id] = $target;
                }
            }

            $wbXml = $this->parseXml($workbookXmlStr);
            $sheetsContainer = $wbXml->children(self::NS_MAIN)->sheets ?? $wbXml->sheets;
            if (!$sheetsContainer) {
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

    private function parseSharedStrings(string $xmlContent): void
    {
        $xml = $this->parseXml($xmlContent);
        $siNodes = $xml->children(self::NS_MAIN)->si;
        if (count($siNodes) === 0) {
            $siNodes = $xml->si;
        }

        foreach ($siNodes as $si) {
            $children = $si->children(self::NS_MAIN);
            if (isset($children->t)) {
                $this->sharedStrings[] = (string) $children->t;
            } elseif (isset($children->r)) {
                $parts = [];
                foreach ($children->r as $run) {
                    $runMain = $run->children(self::NS_MAIN);
                    $parts[] = (string) ($runMain->t ?? $run->t ?? '');
                }
                $this->sharedStrings[] = implode('', $parts);
            } elseif (isset($si->t)) {
                $this->sharedStrings[] = (string) $si->t;
            } else {
                $this->sharedStrings[] = '';
            }
        }
    }

    private function extractCellValue(SimpleXMLElement $cell, string $type): string
    {
        $main = $cell->children(self::NS_MAIN);
        $vNode = isset($main->v) ? $main->v : ($cell->v ?? null);

        if ($type === 's') {
            $idx = $vNode !== null ? (int) (string) $vNode : -1;
            return trim($this->sharedStrings[$idx] ?? '');
        }

        if ($type === 'inlineStr') {
            $isNode = isset($main->is) ? $main->is : ($cell->is ?? null);
            if ($isNode !== null) {
                $isMain = $isNode->children(self::NS_MAIN);
                if (isset($isMain->t)) {
                    return trim((string) $isMain->t);
                }
                if (isset($isMain->r)) {
                    $parts = [];
                    foreach ($isMain->r as $run) {
                        $rMain = $run->children(self::NS_MAIN);
                        $parts[] = (string) ($rMain->t ?? $run->t ?? '');
                    }
                    return trim(implode('', $parts));
                }
                return trim((string) ($isNode->t ?? ''));
            }
            return '';
        }

        if ($type === 'b') {
            return ((string) $vNode) === '1' ? 'TRUE' : 'FALSE';
        }

        return $vNode !== null ? trim((string) $vNode) : '';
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
