<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Reports;

/**
 * Deterministisk inläsare för den statiska 21-terms finansiella ordlistan (config/financial_glossary.json).
 * Ren PHP 8.2+ (0 vendor/, 0 AI-tokens). Delas mellan AssetDetailService (UI) och ReportPdfGenerator (PDF 1.4).
 */
final class FinancialGlossaryLoader
{
    /** @var ?list<array{term: string, keywords: list<string>, explanation: string}> */
    private static ?array $cachedDefault = null;

    /**
     * @return list<array{term: string, keywords: list<string>, explanation: string}>
     */
    public static function load(?string $filePath = null): array
    {
        if ($filePath === null && self::$cachedDefault !== null) {
            return self::$cachedDefault;
        }

        $resolvedPath = $filePath !== null
            ? $filePath
            : dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'financial_glossary.json';

        if (!is_file($resolvedPath)) {
            return [];
        }

        $raw = @file_get_contents($resolvedPath);
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $entries = [];
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $term = trim((string) ($item['term'] ?? ''));
            $explanation = trim((string) ($item['explanation'] ?? ''));
            if ($term === '' || $explanation === '') {
                continue;
            }
            $keywords = [];
            if (isset($item['keywords']) && is_array($item['keywords'])) {
                foreach ($item['keywords'] as $kw) {
                    if (is_scalar($kw)) {
                        $kwTrimmed = trim((string) $kw);
                        if ($kwTrimmed !== '') {
                            $keywords[] = $kwTrimmed;
                        }
                    }
                }
            }
            $entries[] = [
                'term'        => $term,
                'keywords'    => $keywords,
                'explanation' => $explanation,
            ];
        }

        if ($filePath === null) {
            self::$cachedDefault = $entries;
        }

        return $entries;
    }

    public static function resetCache(): void
    {
        self::$cachedDefault = null;
    }
}
