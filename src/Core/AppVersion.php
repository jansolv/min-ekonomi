<?php

declare(strict_types=1);

namespace MinEkonomi\Core;

/**
 * Läser applikationens aktuella SemVer-versionsnummer från filen VERSION i projektroten
 * (Single Source of Truth) med säker fallback till '0.0.0-dev'.
 */
final class AppVersion
{
    public const FALLBACK = '0.0.0-dev';

    private static ?string $cached = null;

    public static function current(?string $versionFilePath = null): string
    {
        if ($versionFilePath === null && self::$cached !== null) {
            return self::$cached;
        }

        $path = $versionFilePath ?? (dirname(__DIR__, 2) . '/VERSION');
        $resolved = self::FALLBACK;

        if (is_file($path) && is_readable($path)) {
            $raw = @file_get_contents($path);
            if ($raw !== false) {
                $trimmed = trim($raw);
                if ($trimmed !== '' && preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?$/', $trimmed) === 1) {
                    $resolved = $trimmed;
                }
            }
        }

        if ($versionFilePath === null) {
            self::$cached = $resolved;
        }

        return $resolved;
    }

    public static function reset(): void
    {
        self::$cached = null;
    }
}
