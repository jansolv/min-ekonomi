<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

/**
 * Lättviktig, ren PHP-läsare för PDF-metadata (`/Title`) — 0 vendor/-beroenden.
 *
 * Används ENBART för snabb, gratis lokal matchning mot `document_signature.title_contains`
 * i sparade dokumentmallar (`import_profiles`). Parsar aldrig innehållsströmmar.
 *
 * Stöder:
 *   - Hexsträngar: `/Title <FEFF...>` (UTF-16BE), `<FFFE...>` (UTF-16LE), Latin-1/UTF-8
 *   - Parentessträngar: `/Title (...)` med nästlade parenteser, PDF-escapes (`\\`, `\(`, `\)`, `\n`, `\r`, `\t`, oktala `\ddd`)
 *     inkl. UTF-16BE BOM (`\xFE\xFF`) och `Microsoft: Print To PDF`-utskrifter.
 */
final class PdfMetadataReader
{
    private const MAX_TITLE_LEN = 200;

    public static function readTitleFromFile(string $filePath): ?string
    {
        if (!is_file($filePath)) {
            return null;
        }
        $bytes = @file_get_contents($filePath);
        if (!is_string($bytes) || $bytes === '') {
            return null;
        }
        return self::readTitleFromBytes($bytes);
    }

    public static function readTitleFromBytes(string $rawBytes): ?string
    {
        if ($rawBytes === '' || !str_starts_with($rawBytes, '%PDF-')) {
            return null;
        }

        // Leta upp samtliga /Title-förekomster och returnera den första icke-tomma (ofta i Info-objektet)
        $offset = 0;
        $len = strlen($rawBytes);

        while (($pos = strpos($rawBytes, '/Title', $offset)) !== false) {
            $afterKey = $pos + 6;
            $offset = $afterKey;

            // Säkerställ att /Title inte är prefix till t.ex. /TitleFont
            if ($afterKey < $len) {
                $nextChar = $rawBytes[$afterKey];
                if (!in_array($nextChar, [' ', "\t", "\r", "\n", '<', '('], true)) {
                    continue;
                }
            }

            // Hoppa över blanksteg
            while ($afterKey < $len && in_array($rawBytes[$afterKey], [' ', "\t", "\r", "\n", "\x00", "\x0C"], true)) {
                $afterKey++;
            }

            if ($afterKey >= $len) {
                break;
            }

            $delim = $rawBytes[$afterKey];
            $decoded = null;

            if ($delim === '<') {
                // Hoppa över ev. dict-start <<
                if ($afterKey + 1 < $len && $rawBytes[$afterKey + 1] === '<') {
                    continue;
                }
                $endHex = strpos($rawBytes, '>', $afterKey + 1);
                if ($endHex !== false) {
                    $hexRaw = substr($rawBytes, $afterKey + 1, $endHex - $afterKey - 1);
                    $decoded = self::decodeHexPdfString($hexRaw);
                    $offset = $endHex + 1;
                }
            } elseif ($delim === '(') {
                $extracted = self::extractBalancedLiteralString($rawBytes, $afterKey);
                if ($extracted !== null) {
                    $decoded = self::decodeLiteralPdfString($extracted['raw']);
                    $offset = $extracted['next_pos'];
                }
            }

            if ($decoded !== null) {
                $cleaned = self::cleanTitle($decoded);
                if ($cleaned !== null) {
                    return $cleaned;
                }
            }
        }

        // XMP fallback: <dc:title><rdf:Alt><rdf:li ...>...</rdf:li></rdf:Alt></dc:title>
        if (preg_match('/<dc:title\b[^>]*>.*?<rdf:li\b[^>]*>(.*?)<\/rdf:li>/is', $rawBytes, $m) === 1) {
            $xmpTitle = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
            return self::cleanTitle($xmpTitle);
        }

        return null;
    }

    private static function decodeHexPdfString(string $hexRaw): ?string
    {
        $hex = preg_replace('/[^0-9A-Fa-f]/', '', $hexRaw) ?? '';
        if ($hex === '') {
            return null;
        }
        if ((strlen($hex) % 2) === 1) {
            $hex .= '0';
        }
        $bytes = @hex2bin($hex);
        if (!is_string($bytes) || $bytes === '') {
            return null;
        }
        return self::bytesToUtf8($bytes);
    }

    /**
     * @return array{raw: string, next_pos: int}|null
     */
    private static function extractBalancedLiteralString(string $src, int $startPos): ?array
    {
        $len = strlen($src);
        if ($startPos >= $len || $src[$startPos] !== '(') {
            return null;
        }

        $depth = 0;
        $escaped = false;
        $buf = '';

        for ($i = $startPos + 1; $i < $len; $i++) {
            $ch = $src[$i];

            if ($escaped) {
                $buf .= '\\' . $ch;
                $escaped = false;
                continue;
            }

            if ($ch === '\\') {
                $escaped = true;
                continue;
            }

            if ($ch === '(') {
                $depth++;
                $buf .= $ch;
                continue;
            }

            if ($ch === ')') {
                if ($depth === 0) {
                    return ['raw' => $buf, 'next_pos' => $i + 1];
                }
                $depth--;
                $buf .= $ch;
                continue;
            }

            $buf .= $ch;
        }

        return null;
    }

    private static function decodeLiteralPdfString(string $raw): ?string
    {
        $len = strlen($raw);
        $bytes = '';

        for ($i = 0; $i < $len; $i++) {
            $ch = $raw[$i];
            if ($ch !== '\\') {
                $bytes .= $ch;
                continue;
            }

            if ($i + 1 >= $len) {
                break;
            }

            $next = $raw[$i + 1];
            $i++;

            if ($next === 'n') {
                $bytes .= "\n";
            } elseif ($next === 'r') {
                $bytes .= "\r";
            } elseif ($next === 't') {
                $bytes .= "\t";
            } elseif ($next === 'b') {
                $bytes .= "\x08";
            } elseif ($next === 'f') {
                $bytes .= "\x0C";
            } elseif ($next === "\r") {
                if ($i + 1 < $len && $raw[$i + 1] === "\n") {
                    $i++;
                }
            } elseif ($next === "\n") {
                // Radfortsättning i PDF literal string
            } elseif ($next >= '0' && $next <= '7') {
                $octal = $next;
                if ($i + 1 < $len && $raw[$i + 1] >= '0' && $raw[$i + 1] <= '7') {
                    $octal .= $raw[$i + 1];
                    $i++;
                    if ($i + 1 < $len && $raw[$i + 1] >= '0' && $raw[$i + 1] <= '7') {
                        $octal .= $raw[$i + 1];
                        $i++;
                    }
                }
                $bytes .= chr((int) octdec($octal) & 0xFF);
            } else {
                $bytes .= $next;
            }
        }

        return $bytes === '' ? null : self::bytesToUtf8($bytes);
    }

    private static function bytesToUtf8(string $bytes): string
    {
        // UTF-16BE BOM (t.ex. Microsoft: Print To PDF / Chromium / Skia)
        if (str_starts_with($bytes, "\xFE\xFF")) {
            $converted = mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
            return is_string($converted) ? $converted : '';
        }

        // UTF-16LE BOM
        if (str_starts_with($bytes, "\xFF\xFE")) {
            $converted = mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
            return is_string($converted) ? $converted : '';
        }

        // UTF-8 BOM
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return substr($bytes, 3);
        }

        // Giltig UTF-8?
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }

        // Annars PDFDocEncoding/ISO-8859-1 fallback
        $converted = mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
        return is_string($converted) ? $converted : '';
    }

    private static function cleanTitle(string $title): ?string
    {
        // Ta bort null-bytes och kontrolltecken
        $cleaned = str_replace("\x00", '', $title);
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned;
        $cleaned = trim($cleaned);

        if ($cleaned === '') {
            return null;
        }

        return mb_substr($cleaned, 0, self::MAX_TITLE_LEN, 'UTF-8');
    }
}
