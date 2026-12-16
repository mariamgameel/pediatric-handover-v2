<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ShiftOverlapException;
use App\Models\Doctor;
use App\Models\DoctorShift;
use App\Support\HospitalShiftTime;
use App\Support\IsoTimestamp;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class DoctorShiftService
{
    /**
     * List all shifts overlapping [fromUtc, toUtc) (including shifts that started before fromUtc)
     * and calculate hospital-wide 24h coverage gaps over [fromUtc, toUtc).
     *
     * Soft-deleted doctors' in-progress historical shifts only provide coverage up to `doctor.deleted_at`;
     * any remaining time after `deleted_at` counts as a coverage gap unless covered by another active doctor.
     *
     * @return array{
     *     shifts: Collection<int, DoctorShift>,
     *     coverage_gaps: list<array{starts_at: string, ends_at: string, duration_minutes: int}>,
     *     range: array{from: string, to: string, timezone: string},
     *     presets: array<string, array{start: string, end: string}>
     * }
     */
    public function listWithCoverageGaps(Carbon $fromUtc, Carbon $toUtc, ?string $doctorId = null): array
    {
        $from = $fromUtc->copy()->utc()->startOfSecond();
        $to = $toUtc->copy()->utc()->startOfSecond();

        $allOverlappingShifts = DoctorShift::query()
            ->with(['doctor' => fn ($q) => $q->withTrashed()])
            ->where('starts_at', '<', $to)
            ->where('ends_at', '>', $from)
            ->orderBy('starts_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $coverageGaps = $this->calculateCoverageGaps($allOverlappingShifts, $from, $to);

        $filteredShifts = ($doctorId !== null && trim($doctorId) !== '')
            ? $allOverlappingShifts->where('doctor_id', trim($doctorId))->values()
            : $allOverlappingShifts->values();

        /** @var array<string, array{start: string, end: string}> $presets */
        $presets = config('hospital.shift_presets', []);

        return [
            'shifts' => $filteredShifts,
            'coverage_gaps' => $coverageGaps,
            'range' => [
                'from' => $from->toIso8601ZuluString(),
                'to' => $to->toIso8601ZuluString(),
                'timezone' => HospitalShiftTime::timezoneName(),
            ],
            'presets' => $presets,
        ];
    }

    /**
     * Create a new doctor shift inside a doctor-locked transaction.
     *
     * @param  array<string, mixed>  $data
     * @return array{shift: DoctorShift, new: array<string, mixed>, dst_note: ?string}
     */
    public function create(Doctor $actor, array $data): array
    {
        $doctorId = trim((string) $data['doctor_id']);
        $type = strtolower(trim((string) $data['type']));
        $notes = array_key_exists('notes', $data) && $data['notes'] !== null
            ? trim((string) $data['notes'])
            : null;
        if ($notes === '') {
            $notes = null;
        }

        ['starts_at' => $startsAt, 'ends_at' => $endsAt, 'dst_note' => $dstNote] = $this->resolveShiftTimes($type, $data);
        $this->assertValidDuration($startsAt, $endsAt);

        $shift = DB::transaction(function () use ($actor, $doctorId, $type, $startsAt, $endsAt, $notes): DoctorShift {
            $doctor = Doctor::withTrashed()
                ->where('doctor_id', $doctorId)
                ->lockForUpdate()
                ->first();

            $this->assertDoctorEligible($doctor);
            $this->assertNoOverlap($doctorId, $startsAt, $endsAt);

            $created = DoctorShift::create([
                'doctor_id' => $doctorId,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'type' => $type,
                'notes' => $notes,
                'series_id' => null,
                'created_by' => $actor->doctor_id,
            ]);

            return $created->load(['doctor' => fn ($q) => $q->withTrashed()]);
        });

        return [
            'shift' => $shift,
            'new' => $shift->toAuditSnapshot(),
            'dst_note' => $dstNote,
        ];
    }

    /**
     * Update an existing doctor shift.
     *
     * Locks the shift row first, then locks both the old and new doctor rows in sorted `doctor_id`
     * order to prevent deadlocks, and re-verifies target doctor eligibility after locking.
     *
     * @param  array<string, mixed>  $data
     * @return array{shift: DoctorShift, old: array<string, mixed>, new: array<string, mixed>, dst_note: ?string}
     */
    public function update(string $shiftId, array $data): array
    {
        return DB::transaction(function () use ($shiftId, $data): array {
            $shift = DoctorShift::query()
                ->where('id', $shiftId)
                ->lockForUpdate()
                ->firstOrFail();

            $oldSnapshot = $shift->toAuditSnapshot();
            $oldDoctorId = (string) $shift->doctor_id;
            $newDoctorId = array_key_exists('doctor_id', $data) && $data['doctor_id'] !== null
                ? trim((string) $data['doctor_id'])
                : $oldDoctorId;

            // Lock old and new doctor rows in deterministic sorted order to prevent deadlocks
            $doctorIdsToLock = array_values(array_unique([$oldDoctorId, $newDoctorId]));
            sort($doctorIdsToLock);

            $lockedDoctors = Doctor::withTrashed()
                ->whereIn('doctor_id', $doctorIdsToLock)
                ->orderBy('doctor_id', 'asc')
                ->lockForUpdate()
                ->get()
                ->keyBy('doctor_id');

            /** @var Doctor|null $targetDoctor */
            $targetDoctor = $lockedDoctors->get($newDoctorId);

            // Re-check eligibility AFTER locking
            $this->assertDoctorEligible($targetDoctor);

            $newType = array_key_exists('type', $data) && $data['type'] !== null
                ? strtolower(trim((string) $data['type']))
                : (string) $shift->type;

            $hasTimeChange = ! empty($data['date'])
                || ! empty($data['starts_at'])
                || ! empty($data['ends_at'])
                || ! empty($data['local_starts_at'])
                || ! empty($data['local_ends_at']);

            $dstNote = null;
            if ($hasTimeChange) {
                $timeInput = $data;
                // Allow partial update of only starts_at or only ends_at
                if (
                    empty($timeInput['date'])
                    && empty($timeInput['local_starts_at'])
                    && empty($timeInput['local_ends_at'])
                ) {
                    if (empty($timeInput['starts_at'])) {
                        $timeInput['starts_at'] = $shift->starts_at?->copy()->utc()->toIso8601ZuluString();
                    }
                    if (empty($timeInput['ends_at'])) {
                        $timeInput['ends_at'] = $shift->ends_at?->copy()->utc()->toIso8601ZuluString();
                    }
                }

                ['starts_at' => $newStartsAt, 'ends_at' => $newEndsAt, 'dst_note' => $dstNote] = $this->resolveShiftTimes($newType, $timeInput);
            } else {
                $newStartsAt = $shift->starts_at->copy()->utc()->startOfSecond();
                $newEndsAt = $shift->ends_at->copy()->utc()->startOfSecond();
            }

            $this->assertValidDuration($newStartsAt, $newEndsAt);
            $this->assertNoOverlap($newDoctorId, $newStartsAt, $newEndsAt, $shift->id);

            $newNotes = array_key_exists('notes', $data)
                ? ($data['notes'] !== null && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null)
                : $shift->notes;

            $shift->forceFill([
                'doctor_id' => $newDoctorId,
                'type' => $newType,
                'starts_at' => $newStartsAt,
                'ends_at' => $newEndsAt,
                'notes' => $newNotes,
            ])->save();

            $shift->load(['doctor' => fn ($q) => $q->withTrashed()]);

            return [
                'shift' => $shift,
                'old' => $oldSnapshot,
                'new' => $shift->toAuditSnapshot(),
                'dst_note' => $dstNote,
            ];
        });
    }

    /**
     * Permanently delete a single shift and return its pre-deletion audit snapshot.
     *
     * @return array{shift_id: string, old: array<string, mixed>}
     */
    public function delete(string $shiftId): array
    {
        return DB::transaction(function () use ($shiftId): array {
            $shift = DoctorShift::query()
                ->where('id', $shiftId)
                ->lockForUpdate()
                ->firstOrFail();

            Doctor::withTrashed()
                ->where('doctor_id', $shift->doctor_id)
                ->lockForUpdate()
                ->first();

            $oldSnapshot = $shift->toAuditSnapshot();
            $id = (string) $shift->id;
            $shift->delete();

            return [
                'shift_id' => $id,
                'old' => $oldSnapshot,
            ];
        });
    }

    /**
     * Calculate uncovered intervals across [fromUtc, toUtc) using all overlapping shifts.
     *
     * @param  Collection<int, DoctorShift>  $shifts
     * @return list<array{starts_at: string, ends_at: string, duration_minutes: int}>
     */
    public function calculateCoverageGaps(Collection $shifts, Carbon $fromUtc, Carbon $toUtc): array
    {
        $fromTs = $fromUtc->getTimestamp();
        $toTs = $toUtc->getTimestamp();

        if ($toTs <= $fromTs) {
            return [];
        }

        /** @var list<array{0: int, 1: int}> $intervals */
        $intervals = [];

        foreach ($shifts as $shift) {
            $startTs = $shift->starts_at->copy()->utc()->getTimestamp();
            $endTs = $shift->ends_at->copy()->utc()->getTimestamp();

            // Deleted doctor's in-progress shift only counts as coverage up until deleted_at
            $deletedAt = $shift->doctor?->deleted_at;
            if ($deletedAt !== null) {
                $deletedTs = $deletedAt->copy()->utc()->getTimestamp();
                $endTs = min($endTs, $deletedTs);
            }

            if ($endTs <= $startTs) {
                continue;
            }

            $clampedStart = max($startTs, $fromTs);
            $clampedEnd = min($endTs, $toTs);

            if ($clampedEnd > $clampedStart) {
                $intervals[] = [$clampedStart, $clampedEnd];
            }
        }

        if ($intervals === []) {
            return [[
                'starts_at' => Carbon::createFromTimestampUTC($fromTs)->toIso8601ZuluString(),
                'ends_at' => Carbon::createFromTimestampUTC($toTs)->toIso8601ZuluString(),
                'duration_minutes' => (int) round(($toTs - $fromTs) / 60),
            ]];
        }

        usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);

        /** @var list<array{0: int, 1: int}> $merged */
        $merged = [];
        foreach ($intervals as [$start, $end]) {
            if ($merged === [] || $start > $merged[count($merged) - 1][1]) {
                $merged[] = [$start, $end];
            } else {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $end);
            }
        }

        /** @var list<array{starts_at: string, ends_at: string, duration_minutes: int}> $gaps */
        $gaps = [];
        $cursor = $fromTs;

        foreach ($merged as [$covStart, $covEnd]) {
            if ($covStart > $cursor) {
                $gaps[] = [
                    'starts_at' => Carbon::createFromTimestampUTC($cursor)->toIso8601ZuluString(),
                    'ends_at' => Carbon::createFromTimestampUTC($covStart)->toIso8601ZuluString(),
                    'duration_minutes' => (int) round(($covStart - $cursor) / 60),
                ];
            }
            $cursor = max($cursor, $covEnd);
        }

        if ($cursor < $toTs) {
            $gaps[] = [
                'starts_at' => Carbon::createFromTimestampUTC($cursor)->toIso8601ZuluString(),
                'ends_at' => Carbon::createFromTimestampUTC($toTs)->toIso8601ZuluString(),
                'duration_minutes' => (int) round(($toTs - $cursor) / 60),
            ];
        }

        return $gaps;
    }

    /**
     * Resolve shift start/end timestamps into UTC whole seconds from preset date, local wall-clock,
     * or explicit offset ISO-8601 strings.
     *
     * @param  array<string, mixed>  $data
     * @return array{starts_at: Carbon, ends_at: Carbon, dst_note: ?string}
     */
    private function resolveShiftTimes(string $type, array $data): array
    {
        try {
            if (! empty($data['date'])) {
                if ($type === 'custom') {
                    throw ValidationException::withMessages([
                        'date' => ['Custom shifts require explicit starts_at/ends_at or local_starts_at/local_ends_at.'],
                    ]);
                }

                return HospitalShiftTime::resolvePresetForDate((string) $data['date'], $type);
            }

            if (! empty($data['local_starts_at']) && ! empty($data['local_ends_at'])) {
                return HospitalShiftTime::resolveLocalRange(
                    (string) $data['local_starts_at'],
                    (string) $data['local_ends_at']
                );
            }

            if (! empty($data['starts_at']) && ! empty($data['ends_at'])) {
                return [
                    'starts_at' => IsoTimestamp::parseToUtcSecond((string) $data['starts_at']),
                    'ends_at' => IsoTimestamp::parseToUtcSecond((string) $data['ends_at']),
                    'dst_note' => null,
                ];
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'starts_at' => [$e->getMessage()],
            ]);
        }

        throw ValidationException::withMessages([
            'starts_at' => ['Provide either starts_at and ends_at, local_starts_at and local_ends_at, or a preset date.'],
        ]);
    }

    private function assertValidDuration(Carbon $startsAt, Carbon $endsAt): void
    {
        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => ['The shift end time must be after the start time.'],
            ]);
        }

        $maxHours = (int) config('hospital.shift_max_duration_hours', 24);
        $maxSeconds = $maxHours * 3600;
        if (($endsAt->getTimestamp() - $startsAt->getTimestamp()) > $maxSeconds) {
            throw ValidationException::withMessages([
                'ends_at' => ["A shift cannot be longer than {$maxHours} hours."],
            ]);
        }
    }

    private function assertDoctorEligible(?Doctor $doctor): void
    {
        if ($doctor === null) {
            throw ValidationException::withMessages([
                'doctor_id' => ['The selected doctor does not exist.'],
            ]);
        }

        if ($doctor->trashed()) {
            throw ValidationException::withMessages([
                'doctor_id' => ['Cannot assign a shift to a deactivated doctor.'],
            ]);
        }

        if (! $doctor->isApproved()) {
            throw ValidationException::withMessages([
                'doctor_id' => ['Cannot assign a shift to a doctor who is pending administrator approval.'],
            ]);
        }
    }

    private function assertNoOverlap(
        string $doctorId,
        Carbon $startsAt,
        Carbon $endsAt,
        ?string $excludeShiftId = null,
    ): void {
        $query = DoctorShift::query()
            ->where('doctor_id', $doctorId)
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->orderBy('starts_at', 'asc');

        if ($excludeShiftId !== null) {
            $query->where('id', '!=', $excludeShiftId);
        }

        $conflicting = $query->get();
        if ($conflicting->isEmpty()) {
            return;
        }

        $conflicts = $conflicting->map(static fn (DoctorShift $s): array => [
            'id' => (string) $s->id,
            'doctor_id' => (string) $s->doctor_id,
            'starts_at' => (string) $s->starts_at->copy()->utc()->toIso8601ZuluString(),
            'ends_at' => (string) $s->ends_at->copy()->utc()->toIso8601ZuluString(),
            'type' => (string) $s->type,
        ])->values()->all();

        throw new ShiftOverlapException(
            'This shift overlaps with an existing shift for the selected doctor.',
            $conflicts
        );
    }
}
