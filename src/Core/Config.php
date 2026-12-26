<?php

declare(strict_types=1);

namespace MinEkonomi\Core;

use RuntimeException;

/**
 * Läser och tillhandahåller konfigurationsvärden från config/.env.php med punktnotation.
 */
final class Config
{
    /** @var array<string, mixed> */
    private static array $data = [];

    private static bool $loaded = false;

    public static function load(string $filePath): void
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException('Konfigurationsfilen saknas eller kan inte läsas: ' . basename($filePath));
        }

        $loaded = require $filePath;
        if (!is_array($loaded)) {
            throw new RuntimeException('Konfigurationsfilen måste returnera en PHP-array.');
        }

        self::$data = $loaded;
        self::$loaded = true;
    }

    /**
     * Laddar konfiguration direkt från array (används bl.a. i CLI-tester).
     *
     * @param array<string, mixed> $data
     */
    public static function loadArray(array $data): void
    {
        self::$data = $data;
        self::$loaded = true;
    }

    public static function isLoaded(): bool
    {
        return self::$loaded;
    }

    public static function reset(): void
    {
        self::$data = [];
        self::$loaded = false;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if ($key === '') {
            return $default;
        }

        $segments = explode('.', $key);
        $current = self::$data;

        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }
            $current = $current[$segment];
        }

        return $current;
    }

    public static function require(string $key): mixed
    {
        $sentinel = new \stdClass();
        $value = self::get($key, $sentinel);

        if ($value === $sentinel || $value === null || $value === '') {
            throw new RuntimeException(sprintf('Obligatorisk konfigurationsnyckel saknas: %s', $key));
        }

        return $value;
    }

    public static function isDebug(): bool
    {
        return (bool) self::get('app.debug', false);
    }

    public static function env(): string
    {
        return (string) self::get('app.env', 'production');
    }

    /**
     * Returnerar absolut sökväg under applikationens /storage-katalog (utan trailing slash om tom subPath).
     */
    public static function storagePath(string $subPath = ''): string
    {
        $base = rtrim((string) self::get('storage.base_path', dirname(__DIR__, 2) . '/storage'), '/\\');
        $clean = ltrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, trim($subPath)), DIRECTORY_SEPARATOR);
        return $clean === '' ? $base : $base . DIRECTORY_SEPARATOR . $clean;
    }
}
