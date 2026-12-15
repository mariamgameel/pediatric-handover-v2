<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\Carbon;

/**
 * Strict ISO-8601 timestamp helper requiring an explicit timezone offset (Z or ±HH:MM)
 * and normalizing timestamps to UTC whole-second precision to match DATETIME columns.
 */
final class IsoTimestamp
{
    /**
     * Matches YYYY-MM-DDTHH:MM:SS(.fractional)?(Z|±HH:MM) (also accepts single space instead of T).
     * Explicitly rejects timezone-free datetimes so local/Cairo timestamps are never silently
     * misinterpreted as UTC.
     */
    private const EXPLICIT_TZ_PATTERN = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/i';

    public const TIMEZONE_ERROR_MESSAGE = 'The timestamp must be an ISO-8601 datetime with an explicit timezone offset (Z or ±HH:MM).';

    public static function hasExplicitTimezone(string $value): bool
    {
        return preg_match(self::EXPLICIT_TZ_PATTERN, trim($value)) === 1;
    }

    /**
     * Parse an ISO-8601 timestamp to UTC truncated to whole-second precision (microseconds = 0),
     * matching MySQL/MariaDB/SQLite DATETIME storage precision for reliable idempotency checks.
     */
    public static function parseToUtcSecond(string $value): Carbon
    {
        return Carbon::parse(trim($value))->utc()->startOfSecond();
    }
}
