<?php

declare(strict_types=1);

namespace MinEkonomi\Core;

use InvalidArgumentException;
use RuntimeException;

/**
 * Deterministisk decimalmatematik med PHP bcmath (Zero AI Math).
 * All ekonomi-, budget-, saldo-, split-, skuld- och GAV-beräkning ska gå via denna klass.
 */
final class DecimalMath
{
    public const DEFAULT_SCALE = 2;
    public const CALC_SCALE = 6;

    /**
     * Normaliserar ett tal (inkl. svensk formatering med mellanslag/komma/äkta minustecken)
     * till en validerad decimalsträng för bcmath.
     */
    public static function normalize(string|int|float $value, ?int $scale = null): string
    {
        self::assertBcmathAvailable();

        if (is_int($value)) {
            $str = (string) $value;
        } elseif (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException('Ogiltigt flyttal (NaN/INF).');
            }
            $str = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
            if ($str === '' || $str === '-0') {
                $str = '0';
            }
        } else {
            // Ersätt äkta minustecken (U+2212), ta bort mellanslag och hårda mellanslag (U+00A0, U+202F)
            $str = str_replace(["\u{2212}", "\u{00A0}", "\u{202F}", ' '], ['-', '', '', ''], trim($value));
            // Om strängen innehåller både punkt och komma, tolka sista som decimaltecken
            if (str_contains($str, ',') && str_contains($str, '.')) {
                if (strrpos($str, ',') > strrpos($str, '.')) {
                    $str = str_replace('.', '', $str);
                    $str = str_replace(',', '.', $str);
                } else {
                    $str = str_replace(',', '', $str);
                }
            } elseif (str_contains($str, ',')) {
                $str = str_replace(',', '.', $str);
            }
        }

        if ($str === '' || !preg_match('/^[+-]?\d+(?:\.\d+)?$/', $str)) {
            throw new InvalidArgumentException('Ogiltigt numeriskt värde för DecimalMath.');
        }

        // Ta bort eventuellt inledande '+'
        if (str_starts_with($str, '+')) {
            $str = substr($str, 1);
        }

        if ($scale !== null) {
            return self::round($str, $scale);
        }

        return $str;
    }

    public static function add(string|int|float $a, string|int|float $b, int $scale = self::DEFAULT_SCALE): string
    {
        $left = self::normalize($a);
        $right = self::normalize($b);
        return self::round(bcadd($left, $right, $scale + 4), $scale);
    }

    public static function sub(string|int|float $a, string|int|float $b, int $scale = self::DEFAULT_SCALE): string
    {
        $left = self::normalize($a);
        $right = self::normalize($b);
        return self::round(bcsub($left, $right, $scale + 4), $scale);
    }

    public static function mul(string|int|float $a, string|int|float $b, int $scale = self::DEFAULT_SCALE): string
    {
        $left = self::normalize($a);
        $right = self::normalize($b);
        return self::round(bcmul($left, $right, $scale + 6), $scale);
    }

    public static function div(string|int|float $a, string|int|float $b, int $scale = self::CALC_SCALE): string
    {
        $left = self::normalize($a);
        $right = self::normalize($b);
        if (bccomp($right, '0', $scale + 6) === 0) {
            throw new InvalidArgumentException('Division med noll i DecimalMath.');
        }
        return self::round(bcdiv($left, $right, $scale + 6), $scale);
    }

    /**
     * Avrundar korrekt (half-away-from-zero) istället för bcmaths standardtrunkering.
     */
    public static function round(string|int|float $value, int $scale = self::DEFAULT_SCALE): string
    {
        if ($scale < 0) {
            throw new InvalidArgumentException('Skala måste vara >= 0.');
        }

        $num = self::normalize($value);
        $isNegative = str_starts_with($num, '-');
        $half = '0.' . str_repeat('0', $scale) . '5';

        if ($isNegative) {
            $rounded = bcsub($num, $half, $scale);
        } else {
            $rounded = bcadd($num, $half, $scale);
        }

        // Normalisera "-0.00" till "0.00"
        if (bccomp($rounded, '0', $scale) === 0) {
            return bcadd('0', '0', $scale);
        }

        return $rounded;
    }

    public static function compare(string|int|float $a, string|int|float $b, int $scale = self::CALC_SCALE): int
    {
        return bccomp(self::normalize($a), self::normalize($b), $scale);
    }

    public static function isZero(string|int|float $value, int $scale = self::CALC_SCALE): bool
    {
        return self::compare($value, '0', $scale) === 0;
    }

    public static function abs(string|int|float $value, int $scale = self::DEFAULT_SCALE): string
    {
        $num = self::normalize($value, $scale);
        return str_starts_with($num, '-') ? substr($num, 1) : $num;
    }

    public static function negate(string|int|float $value, int $scale = self::DEFAULT_SCALE): string
    {
        $num = self::normalize($value, $scale);
        if (bccomp($num, '0', $scale) === 0) {
            return bcadd('0', '0', $scale);
        }
        return str_starts_with($num, '-') ? substr($num, 1) : '-' . $num;
    }

    /**
     * @param iterable<string|int|float> $values
     */
    public static function sum(iterable $values, int $scale = self::DEFAULT_SCALE): string
    {
        $total = '0';
        $workScale = $scale + 4;

        foreach ($values as $v) {
            $total = bcadd($total, self::normalize($v), $workScale);
        }

        return self::round($total, $scale);
    }

    /**
     * Beräknar procentandel (part / whole * 100). Returnerar null om whole är 0.
     */
    public static function percent(string|int|float $part, string|int|float $whole, int $scale = 1): ?string
    {
        $w = self::normalize($whole);
        if (bccomp($w, '0', self::CALC_SCALE) === 0) {
            return null;
        }
        $ratio = bcdiv(self::normalize($part), $w, $scale + 6);
        return self::round(bcmul($ratio, '100', $scale + 4), $scale);
    }

    /**
     * Svensk valutaformatering med hårt mellanslag som tusentalsavgränsare och äkta minustecken (−).
     */
    public static function formatSek(string|int|float $value, int $decimals = 0): string
    {
        $rounded = self::round($value, $decimals);
        $isNegative = str_starts_with($rounded, '-');
        $unsigned = $isNegative ? substr($rounded, 1) : $rounded;

        $parts = explode('.', $unsigned, 2);
        $intPart = $parts[0];
        $decPart = $parts[1] ?? '';

        $formattedInt = preg_replace('/\B(?=(\d{3})+(?!\d))/', "\u{00A0}", $intPart) ?? $intPart;
        $sign = $isNegative ? "\u{2212}" : '';

        if ($decimals > 0) {
            return sprintf('%s%s,%s kr', $sign, $formattedInt, str_pad($decPart, $decimals, '0'));
        }

        return sprintf('%s%s kr', $sign, $formattedInt);
    }

    private static function assertBcmathAvailable(): void
    {
        if (!extension_loaded('bcmath')) {
            throw new RuntimeException('PHP-tillägget bcmath krävs för deterministisk decimalmatematik.');
        }
    }
}
