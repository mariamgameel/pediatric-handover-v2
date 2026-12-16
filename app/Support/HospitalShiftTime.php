<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Daylight-saving-safe wall-clock and preset time resolver for doctor shifts
 * evaluated in `config('hospital.timezone')` and stored as UTC whole seconds.
 *
 * DST resolution rules in the hospital timezone:
 * 1. Nonexistent local time (spring-forward gap, e.g. 00:00-00:59 in Africa/Cairo):
 *    Snaps forward to the exact DST transition instant (the first valid local instant
 *    after the gap, e.g. 01:00+03:00). This keeps back-to-back evening (16:00-00:00)
 *    and night (00:00-08:00) shifts contiguous with zero gap and zero overlap.
 * 2. Ambiguous local time (fall-back repeated hour, e.g. 23:00-23:59 in Africa/Cairo or
 *    00:00-00:59 in midnight-fallback zones):
 *    Resolves deterministically to the first (earlier / DST) occurrence by default.
 *    When resolving an `ends_at` wall-clock time where the first occurrence would be
 *    <= `starts_at`, falls back to the second (later / standard) occurrence if valid.
 * 3. Explicit ISO-8601 offsets (Z or ±HH:MM):
 *    Always honored verbatim and converted to UTC whole-second precision.
 */
final class HospitalShiftTime
{
    private const LOCAL_DATETIME_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/';

    private const DATE_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})$/';

    public static function timezoneName(): string
    {
        return (string) config('hospital.timezone', 'Africa/Cairo');
    }

    public static function timezone(): DateTimeZone
    {
        return new DateTimeZone(self::timezoneName());
    }

    public static function isLocalDateTime(string $value): bool
    {
        return preg_match(self::LOCAL_DATETIME_PATTERN, trim($value)) === 1;
    }

    public static function isIsoDate(string $value): bool
    {
        return preg_match(self::DATE_PATTERN, trim($value)) === 1;
    }

    /**
     * Resolve a preset shift (`morning`, `evening`, `night`) on a hospital calendar date (`YYYY-MM-DD`)
     * to UTC `[starts_at, ends_at]`.
     *
     * @return array{starts_at: Carbon, ends_at: Carbon, dst_note: ?string}
     */
    public static function resolvePresetForDate(string $date, string $presetType, ?string $timezone = null): array
    {
        /** @var array<string, array{start: string, end: string}> $presets */
        $presets = config('hospital.shift_presets', []);
        if (! isset($presets[$presetType])) {
            throw new InvalidArgumentException("Unknown shift preset [{$presetType}].");
        }

        $tzName = $timezone ?? self::timezoneName();
        $preset = $presets[$presetType];
        $startHm = $preset['start'];
        $endHm = $preset['end'];

        $endDate = $endHm <= $startHm
            ? CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC')->addDay()->format('Y-m-d')
            : $date;

        $startRes = self::resolveLocalDateTime("{$date}T{$startHm}:00", $tzName, false);
        $endRes = self::resolveLocalDateTime("{$endDate}T{$endHm}:00", $tzName, false);

        if ($endRes['utc']->lessThanOrEqualTo($startRes['utc'])) {
            $endRes = self::resolveLocalDateTime("{$endDate}T{$endHm}:00", $tzName, true);
        }

        $notes = array_values(array_filter([$startRes['dst_note'], $endRes['dst_note']]));

        return [
            'starts_at' => $startRes['utc'],
            'ends_at' => $endRes['utc'],
            'dst_note' => $notes !== [] ? implode('; ', $notes) : null,
        ];
    }

    /**
     * Resolve a pair of wall-clock local datetimes (`YYYY-MM-DDTHH:MM(:SS)?`) in the hospital timezone
     * to UTC `[starts_at, ends_at]`.
     *
     * @return array{starts_at: Carbon, ends_at: Carbon, dst_note: ?string}
     */
    public static function resolveLocalRange(string $localStart, string $localEnd, ?string $timezone = null): array
    {
        $tzName = $timezone ?? self::timezoneName();

        $startRes = self::resolveLocalDateTime($localStart, $tzName, false);
        $endRes = self::resolveLocalDateTime($localEnd, $tzName, false);

        // If end wall-clock time is ambiguous and the first occurrence is <= starts_at,
        // select the second (standard-time) occurrence when it yields ends_at > starts_at.
        if ($endRes['utc']->lessThanOrEqualTo($startRes['utc']) && $endRes['ambiguous']) {
            $laterEnd = self::resolveLocalDateTime($localEnd, $tzName, true);
            if ($laterEnd['utc']->greaterThan($startRes['utc'])) {
                $endRes = $laterEnd;
            }
        }

        $notes = array_values(array_filter([$startRes['dst_note'], $endRes['dst_note']]));

        return [
            'starts_at' => $startRes['utc'],
            'ends_at' => $endRes['utc'],
            'dst_note' => $notes !== [] ? implode('; ', $notes) : null,
        ];
    }

    /**
     * Deterministically resolve a single wall-clock local datetime (`YYYY-MM-DDTHH:MM(:SS)?`)
     * in the given IANA timezone into a UTC Carbon instance.
     *
     * @return array{utc: Carbon, nonexistent: bool, ambiguous: bool, dst_note: ?string}
     */
    public static function resolveLocalDateTime(
        string $localDateTime,
        ?string $timezone = null,
        bool $preferLaterOnAmbiguous = false,
    ): array {
        $trimmed = trim($localDateTime);
        if (preg_match(self::LOCAL_DATETIME_PATTERN, $trimmed, $m) !== 1) {
            throw new InvalidArgumentException("Invalid local datetime format: [{$localDateTime}].");
        }

        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        $hour = (int) $m[4];
        $minute = (int) $m[5];
        $second = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0;

        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            throw new InvalidArgumentException("Invalid calendar date or time: [{$localDateTime}].");
        }

        $tzName = $timezone ?? self::timezoneName();
        $tz = new DateTimeZone($tzName);

        // Pretend wall-clock is UTC to compute a clean search window (+/- 36 hours) for DST transitions.
        $wallAsUtcTs = gmmktime($hour, $minute, $second, $month, $day, $year);
        if ($wallAsUtcTs === false) {
            throw new InvalidArgumentException("Unable to evaluate local datetime: [{$localDateTime}].");
        }

        $windowStart = $wallAsUtcTs - 129600;
        $windowEnd = $wallAsUtcTs + 129600;
        $transitions = $tz->getTransitions($windowStart, $windowEnd);

        if (! is_array($transitions) || $transitions === []) {
            $fallback = CarbonImmutable::create($year, $month, $day, $hour, $minute, $second, $tz);

            return [
                'utc' => Carbon::createFromTimestampUTC($fallback->getTimestamp()),
                'nonexistent' => false,
                'ambiguous' => false,
                'dst_note' => null,
            ];
        }

        // Collect all valid UTC timestamps where the wall-clock time in $tz matches Y-m-d H:i:s.
        $expectedWall = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
        $matches = [];
        $uniqueOffsets = array_values(array_unique(array_map(
            static fn (array $t): int => (int) $t['offset'],
            $transitions
        )));
        // Order offsets descending (larger offset = earlier UTC instant, i.e. DST first).
        rsort($uniqueOffsets);

        foreach ($uniqueOffsets as $offset) {
            $candidateUtcTs = $wallAsUtcTs - $offset;
            $candidateLocal = CarbonImmutable::createFromTimestampUTC($candidateUtcTs)->setTimezone($tz);
            if ($candidateLocal->format('Y-m-d H:i:s') === $expectedWall && $candidateLocal->utcOffset() * 60 === $offset) {
                $matches[$candidateUtcTs] = $candidateUtcTs;
            }
        }

        ksort($matches);
        $matchedTimestamps = array_values($matches);

        // Case 1: Exactly one match (normal non-DST-boundary wall-clock time)
        if (count($matchedTimestamps) === 1) {
            return [
                'utc' => Carbon::createFromTimestampUTC($matchedTimestamps[0]),
                'nonexistent' => false,
                'ambiguous' => false,
                'dst_note' => null,
            ];
        }

        // Case 2: Multiple matches (fall-back repeated hour)
        if (count($matchedTimestamps) > 1) {
            $chosenTs = $preferLaterOnAmbiguous
                ? $matchedTimestamps[count($matchedTimestamps) - 1]
                : $matchedTimestamps[0];

            $chosenLocal = CarbonImmutable::createFromTimestampUTC($chosenTs)->setTimezone($tz);
            $occurrenceLabel = $preferLaterOnAmbiguous ? 'second (standard)' : 'first (DST)';

            return [
                'utc' => Carbon::createFromTimestampUTC($chosenTs),
                'nonexistent' => false,
                'ambiguous' => true,
                'dst_note' => "Ambiguous DST time {$expectedWall} in {$tzName} resolved to {$occurrenceLabel} occurrence ({$chosenLocal->format('P')}).",
            ];
        }

        // Case 3: Zero matches (spring-forward gap — nonexistent local time).
        // Find the forward transition whose skipped local window contains $wallAsUtcTs and snap
        // directly to the exact transition instant (the first valid local instant after the gap).
        $transitionCount = count($transitions);
        for ($i = 1; $i < $transitionCount; $i++) {
            $prevOffset = (int) $transitions[$i - 1]['offset'];
            $nextOffset = (int) $transitions[$i]['offset'];
            $transTs = (int) $transitions[$i]['ts'];

            if ($nextOffset > $prevOffset) {
                $gapStartWall = $transTs + $prevOffset;
                $gapEndWall = $transTs + $nextOffset;

                if ($wallAsUtcTs >= $gapStartWall && $wallAsUtcTs < $gapEndWall) {
                    $snappedLocal = CarbonImmutable::createFromTimestampUTC($transTs)->setTimezone($tz);

                    return [
                        'utc' => Carbon::createFromTimestampUTC($transTs),
                        'nonexistent' => true,
                        'ambiguous' => false,
                        'dst_note' => "Nonexistent DST time {$expectedWall} in {$tzName} snapped forward to {$snappedLocal->format('Y-m-d H:i:sP')}.",
                    ];
                }
            }
        }

        // Ultimate safe fallback (should never be reached for valid calendar dates)
        $fallback = CarbonImmutable::create($year, $month, $day, $hour, $minute, $second, $tz);

        return [
            'utc' => Carbon::createFromTimestampUTC($fallback->getTimestamp()),
            'nonexistent' => true,
            'ambiguous' => false,
            'dst_note' => "Nonexistent DST time {$expectedWall} in {$tzName} adjusted to {$fallback->format('Y-m-d H:i:sP')}.",
        ];
    }

    /**
     * Resolve a calendar date boundary (`YYYY-MM-DD`) in the hospital timezone to start-of-day UTC
     * (inclusive) or end-of-day exclusive (start of next day UTC), handling midnight DST transitions.
     */
    public static function startOfDayUtc(string $isoDate, ?string $timezone = null): Carbon
    {
        $res = self::resolveLocalDateTime("{$isoDate}T00:00:00", $timezone, false);

        return $res['utc'];
    }

    /**
     * End of a calendar date (`YYYY-MM-DD`) as exclusive UTC instant (start of next day in hospital TZ).
     */
    public static function endOfDayExclusiveUtc(string $isoDate, ?string $timezone = null): Carbon
    {
        $nextDate = CarbonImmutable::createFromFormat('!Y-m-d', $isoDate, 'UTC')->addDay()->format('Y-m-d');

        return self::startOfDayUtc($nextDate, $timezone);
    }
}
