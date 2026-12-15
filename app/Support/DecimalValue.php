<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Exact string-based decimal validation and formatting for DECIMAL(8,2) clinical observations.
 * Avoids lossy floating-point conversions and never silently rounds clinician-entered values.
 */
final class DecimalValue
{
    private const PATTERN = '/^-?(?:0|[1-9]\d{0,5})(?:\.\d{1,2})?$/';

    /**
     * Convert a scalar input to a trimmed canonical string without scientific notation,
     * returning null if the input cannot be reliably represented as DECIMAL(8,2).
     */
    public static function toCanonicalInputString(mixed $raw): ?string
    {
        if (is_bool($raw) || $raw === null) {
            return null;
        }

        if (is_int($raw)) {
            $str = (string) $raw;

            return preg_match(self::PATTERN, $str) === 1 ? $str : null;
        }

        if (is_float($raw)) {
            if (! is_finite($raw)) {
                return null;
            }

            // Use PHP's exact decimal string representation (respecting serialize_precision / precision)
            $str = (string) $raw;

            // Reject scientific notation (e.g. 1.0E-5 or 1.0E+12) or >2 decimal places
            if (stripos($str, 'e') !== false) {
                return null;
            }

            return preg_match(self::PATTERN, $str) === 1 ? $str : null;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return null;
            }

            // Allow leading zeros only if single '0' before decimal point; normalize optional leading '+'
            if (str_starts_with($trimmed, '+')) {
                $trimmed = substr($trimmed, 1);
            }

            return preg_match(self::PATTERN, $trimmed) === 1 ? $trimmed : null;
        }

        return null;
    }

    /**
     * Format a validated decimal input to exact DECIMAL(8,2) string representation (e.g. "37.4" -> "37.40")
     * purely via string padding, with zero floating-point rounding.
     */
    public static function formatTwoDecimals(mixed $raw): string
    {
        $canonical = self::toCanonicalInputString($raw);
        if ($canonical === null) {
            throw new InvalidArgumentException('Value is not a valid DECIMAL(8,2) representation.');
        }

        $negative = str_starts_with($canonical, '-');
        $unsigned = $negative ? substr($canonical, 1) : $canonical;

        if (! str_contains($unsigned, '.')) {
            return ($negative ? '-' : '') . $unsigned . '.00';
        }

        [$intPart, $fracPart] = explode('.', $unsigned, 2);
        $paddedFrac = str_pad($fracPart, 2, '0', STR_PAD_RIGHT);

        return ($negative ? '-' : '') . $intPart . '.' . $paddedFrac;
    }

    /**
     * Convert a validated DECIMAL(8,2) value to exact integer hundredths for lossless range comparison.
     */
    public static function toHundredths(mixed $raw): int
    {
        $formatted = self::formatTwoDecimals($raw);
        $negative = str_starts_with($formatted, '-');
        $unsigned = $negative ? substr($formatted, 1) : $formatted;
        [$intPart, $fracPart] = explode('.', $unsigned, 2);

        $scaled = ((int) $intPart * 100) + (int) $fracPart;

        return $negative ? -$scaled : $scaled;
    }
}
