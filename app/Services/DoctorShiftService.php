<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ShiftOverlapException;
use App\Models\Doctor;
use App\Models\DoctorShift;
use App\Support\HospitalShiftTime;
use App\Support\IsoTimestamp;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class DoctorShiftService
{
    public function __construct(
        protected PushNotificationService $pushNotificationService,
        protected AuditService $auditService,
    ) {
    }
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

            $this->pushNotificationService->notifyShiftChanged(
                doctorId: $doctorId,
                action: 'assigned',
                shiftId: (string) $created->id,
                startsAtUtc: $startsAt,
                endsAtUtc: $endsAt,
                shiftType: $type,
            );

            return $created->load(['doctor' => fn ($q) => $q->withTrashed()]);
        }, 3);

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
            // Lock doctors BEFORE doctor_shifts in sorted doctor_id order (same canonical
            // lock order as create/swap) to prevent AB-BA deadlocks under concurrent traffic.
            $peekDoctorId = DoctorShift::query()
                ->where('id', $shiftId)
                ->value('doctor_id');

            if (! is_string($peekDoctorId)) {
                DoctorShift::query()->where('id', $shiftId)->firstOrFail();
            }

            $requestedDoctorId = array_key_exists('doctor_id', $data) && $data['doctor_id'] !== null
                ? trim((string) $data['doctor_id'])
                : null;

            $doctorIdsToLock = array_values(array_unique(array_filter([$peekDoctorId, $requestedDoctorId])));
            sort($doctorIdsToLock);

            $lockedDoctors = Doctor::withTrashed()
                ->whereIn('doctor_id', $doctorIdsToLock)
                ->orderBy('doctor_id', 'asc')
                ->lockForUpdate()
                ->get()
                ->keyBy('doctor_id');

            $shift = DoctorShift::query()
                ->where('id', $shiftId)
                ->lockForUpdate()
                ->firstOrFail();

            $oldDoctorId = (string) $shift->doctor_id;
            $newDoctorId = $requestedDoctorId ?? $oldDoctorId;

            // If another concurrent transaction reassigned this shift right before we locked,
            // lock the true old/new doctor rows as well.
            if (! $lockedDoctors->has($oldDoctorId) || ! $lockedDoctors->has($newDoctorId)) {
                $missingIds = array_values(array_unique(array_filter([
                    $lockedDoctors->has($oldDoctorId) ? null : $oldDoctorId,
                    $lockedDoctors->has($newDoctorId) ? null : $newDoctorId,
                ])));
                sort($missingIds);

                foreach (Doctor::withTrashed()->whereIn('doctor_id', $missingIds)->orderBy('doctor_id', 'asc')->lockForUpdate()->get() as $extraDoc) {
                    $lockedDoctors->put($extraDoc->doctor_id, $extraDoc);
                }
            }

            $oldSnapshot = $shift->toAuditSnapshot();

            /** @var Doctor|null $targetDoctor */
            $targetDoctor = $lockedDoctors->get($newDoctorId);

            // Re-check eligibility AFTER locking
            $this->assertDoctorEligible($targetDoctor);

            $oldType = (string) $shift->type;
            $newType = array_key_exists('type', $data) && $data['type'] !== null
                ? strtolower(trim((string) $data['type']))
                : $oldType;

            $currentLocalDate = $shift->starts_at
                ->copy()
                ->utc()
                ->setTimezone(HospitalShiftTime::timezone())
                ->format('Y-m-d');

            $hasExplicitOrLocalTime = ! empty($data['starts_at'])
                || ! empty($data['ends_at'])
                || ! empty($data['local_starts_at'])
                || ! empty($data['local_ends_at']);

            $hasDateInput = ! empty($data['date']);
            $dateOrTypeChanged = $hasDateInput
                && ($newType === 'custom' || $newType !== $oldType || (string) $data['date'] !== $currentLocalDate);

            $hasTimeChange = $hasExplicitOrLocalTime || $dateOrTypeChanged;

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

            $oldEndsAt = $shift->ends_at->copy()->utc();
            $oldStartsAt = $shift->starts_at->copy()->utc();

            $shift->forceFill([
                'doctor_id' => $newDoctorId,
                'type' => $newType,
                'starts_at' => $newStartsAt,
                'ends_at' => $newEndsAt,
                'notes' => $newNotes,
            ])->save();

            $nowUtc = now()->utc();
            if ($oldDoctorId !== $newDoctorId) {
                $this->pushNotificationService->notifyShiftChanged(
                    doctorId: $oldDoctorId,
                    action: 'removed',
                    shiftId: (string) $shift->id,
                    startsAtUtc: $oldStartsAt,
                    endsAtUtc: $oldEndsAt,
                    shiftType: $oldType,
                );
                $this->pushNotificationService->notifyShiftChanged(
                    doctorId: $newDoctorId,
                    action: 'assigned',
                    shiftId: (string) $shift->id,
                    startsAtUtc: $newStartsAt,
                    endsAtUtc: $newEndsAt,
                    shiftType: $newType,
                );
            } elseif ($oldEndsAt->greaterThan($nowUtc) || $newEndsAt->greaterThan($nowUtc)) {
                $this->pushNotificationService->notifyShiftChanged(
                    doctorId: $newDoctorId,
                    action: 'updated',
                    shiftId: (string) $shift->id,
                    startsAtUtc: $newStartsAt,
                    endsAtUtc: $newEndsAt,
                    shiftType: $newType,
                );
            }

            $shift->load(['doctor' => fn ($q) => $q->withTrashed()]);

            return [
                'shift' => $shift,
                'old' => $oldSnapshot,
                'new' => $shift->toAuditSnapshot(),
                'dst_note' => $dstNote,
            ];
        }, 3);
    }

    /**
     * Permanently delete a single shift or a shift plus all following unstarted shifts in its series.
     *
     * When `scope=following`, shifts that have already started (`starts_at <= now()`) are NEVER deleted
     * and are preserved as history, with `kept_started_count` reported to the administrator.
     *
     * @return array{
     *     shift_id: string,
     *     scope: string,
     *     series_id: ?string,
     *     deleted_count: int,
     *     kept_started_count: int,
     *     old: array<string, mixed>,
     *     deleted_snapshots: list<array<string, mixed>>
     * }
     */
    public function delete(string $shiftId, string $scope = 'single'): array
    {
        return DB::transaction(function () use ($shiftId, $scope): array {
            $peekDoctorId = DoctorShift::query()
                ->where('id', $shiftId)
                ->value('doctor_id');

            if (! is_string($peekDoctorId)) {
                DoctorShift::query()->where('id', $shiftId)->firstOrFail();
            }

            // Canonical lock order: doctor first, then doctor_shifts
            Doctor::withTrashed()
                ->where('doctor_id', $peekDoctorId)
                ->lockForUpdate()
                ->first();

            $shift = DoctorShift::query()
                ->where('id', $shiftId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($shift->doctor_id !== $peekDoctorId) {
                Doctor::withTrashed()
                    ->where('doctor_id', $shift->doctor_id)
                    ->lockForUpdate()
                    ->first();
            }

            $oldSnapshot = $shift->toAuditSnapshot();
            $id = (string) $shift->id;
            $seriesId = $shift->series_id;
            $nowUtc = now()->utc();

            if ($scope === 'following' && $seriesId !== null) {
                $seriesFollowing = DoctorShift::query()
                    ->where('series_id', $seriesId)
                    ->where('starts_at', '>=', $shift->starts_at)
                    ->orderBy('starts_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get();

                $deletable = $seriesFollowing->filter(
                    static fn (DoctorShift $s): bool => $s->starts_at->copy()->utc()->greaterThan($nowUtc)
                )->values();

                $keptStartedCount = $seriesFollowing->count() - $deletable->count();
                $snapshots = $deletable->map(static fn (DoctorShift $s): array => $s->toAuditSnapshot())->values()->all();
                $targetIds = $deletable->pluck('id')->all();

                if ($targetIds !== []) {
                    DoctorShift::query()->whereIn('id', $targetIds)->delete();

                    // Group deleted future shifts by doctor (typically 1 doctor per series) and send 1 summary each
                    foreach ($deletable->groupBy('doctor_id') as $affectedDoctorId => $docShifts) {
                        $notifiableCount = $docShifts->filter(
                            static fn (DoctorShift $s): bool => $s->ends_at->copy()->utc()->greaterThan($nowUtc)
                        )->count();

                        if ($notifiableCount > 0) {
                            $this->pushNotificationService->notifyBulkShiftSummary(
                                doctorId: (string) $affectedDoctorId,
                                action: 'removed',
                                affectedCount: $notifiableCount,
                                contextRange: null,
                                seriesId: $seriesId,
                            );
                        }
                    }
                }

                return [
                    'shift_id' => $id,
                    'scope' => 'following',
                    'series_id' => $seriesId,
                    'deleted_count' => count($targetIds),
                    'kept_started_count' => $keptStartedCount,
                    'old' => $oldSnapshot,
                    'deleted_snapshots' => $snapshots,
                ];
            }

            $doctorId = (string) $shift->doctor_id;
            $startsAt = $shift->starts_at->copy()->utc();
            $endsAt = $shift->ends_at->copy()->utc();
            $shiftType = (string) $shift->type;

            $shift->delete();

            $this->pushNotificationService->notifyShiftChanged(
                doctorId: $doctorId,
                action: 'removed',
                shiftId: $id,
                startsAtUtc: $startsAt,
                endsAtUtc: $endsAt,
                shiftType: $shiftType,
            );

            return [
                'shift_id' => $id,
                'scope' => 'single',
                'series_id' => $seriesId,
                'deleted_count' => 1,
                'kept_started_count' => 0,
                'old' => $oldSnapshot,
                'deleted_snapshots' => [$oldSnapshot],
            ];
        }, 3);
    }

    /**
     * Return currently active shifts for active, approved, non-deleted doctors only.
     *
     * Soft-deleted doctors' in-progress historical shifts are intentionally excluded.
     *
     * @return array{as_of: string, timezone: string, shifts: Collection<int, DoctorShift>}
     */
    public function onNow(?Carbon $asOfUtc = null): array
    {
        $now = ($asOfUtc ?? now())->copy()->utc()->startOfSecond();

        $shifts = DoctorShift::query()
            ->with(['doctor' => fn ($q) => $q->withTrashed()])
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now)
            ->whereHas('doctor', function ($query): void {
                $query->whereNull('deleted_at')
                    ->whereNotNull('approved_at');
            })
            ->orderBy('starts_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        return [
            'as_of' => $now->toIso8601ZuluString(),
            'timezone' => HospitalShiftTime::timezoneName(),
            'shifts' => $shifts,
        ];
    }

    /**
     * Repeat a shift weekly from `start_date` through `until_date` (max 26 weeks).
     *
     * Supports `dry_run: true` for conflict preview, and always re-checks all conflicts inside
     * a doctor-locked transaction on commit (all-or-nothing).
     *
     * @param  array<string, mixed>  $data
     * @return array{
     *     dry_run: bool,
     *     series_id: ?string,
     *     occurrences_count: int,
     *     candidates?: list<array{date: string, starts_at: string, ends_at: string, duration_minutes: int, type: string, dst_note: ?string}>,
     *     conflicts?: list<array<string, mixed>>,
     *     shifts?: Collection<int, DoctorShift>
     * }
     */
    public function repeatWeekly(Doctor $actor, array $data): array
    {
        $doctorId = trim((string) $data['doctor_id']);
        $type = strtolower(trim((string) $data['type']));
        $startDate = CarbonImmutable::createFromFormat('!Y-m-d', (string) $data['start_date'], 'UTC');
        $untilDate = CarbonImmutable::createFromFormat('!Y-m-d', (string) $data['until_date'], 'UTC');
        $dryRun = (bool) ($data['dry_run'] ?? false);
        $notes = array_key_exists('notes', $data) && $data['notes'] !== null && trim((string) $data['notes']) !== ''
            ? trim((string) $data['notes'])
            : null;

        /** @var list<array{date: string, starts_at: Carbon, ends_at: Carbon, duration_minutes: int, type: string, dst_note: ?string}> $planned */
        $planned = [];
        $cursor = $startDate;
        while ($cursor->lessThanOrEqualTo($untilDate)) {
            $dateStr = $cursor->format('Y-m-d');
            if ($type === 'custom') {
                $startHm = (string) $data['start_time'];
                $endHm = (string) $data['end_time'];
                $endDateStr = $endHm <= $startHm ? $cursor->addDay()->format('Y-m-d') : $dateStr;
                $resolved = HospitalShiftTime::resolveLocalRange("{$dateStr}T{$startHm}:00", "{$endDateStr}T{$endHm}:00");
            } else {
                $resolved = HospitalShiftTime::resolvePresetForDate($dateStr, $type);
            }

            $this->assertValidDuration($resolved['starts_at'], $resolved['ends_at']);

            $planned[] = [
                'date' => $dateStr,
                'starts_at' => $resolved['starts_at'],
                'ends_at' => $resolved['ends_at'],
                'duration_minutes' => (int) round(($resolved['ends_at']->getTimestamp() - $resolved['starts_at']->getTimestamp()) / 60),
                'type' => $type,
                'dst_note' => $resolved['dst_note'],
            ];

            $cursor = $cursor->addWeek();
        }

        if ($dryRun) {
            $doctor = Doctor::withTrashed()->where('doctor_id', $doctorId)->first();
            $this->assertDoctorEligible($doctor);

            $conflicts = $this->findConflictsForPlanned($doctorId, $planned, false);

            return [
                'dry_run' => true,
                'series_id' => null,
                'occurrences_count' => count($planned),
                'candidates' => array_map(static fn (array $item): array => [
                    'date' => $item['date'],
                    'starts_at' => $item['starts_at']->toIso8601ZuluString(),
                    'ends_at' => $item['ends_at']->toIso8601ZuluString(),
                    'duration_minutes' => $item['duration_minutes'],
                    'type' => $item['type'],
                    'dst_note' => $item['dst_note'],
                ], $planned),
                'conflicts' => $conflicts,
            ];
        }

        // Commit path: always re-check eligibility & conflicts inside a locked transaction (all-or-nothing)
        return DB::transaction(function () use ($actor, $doctorId, $planned, $notes): array {
            $doctor = Doctor::withTrashed()
                ->where('doctor_id', $doctorId)
                ->lockForUpdate()
                ->first();

            $this->assertDoctorEligible($doctor);

            $conflicts = $this->findConflictsForPlanned($doctorId, $planned, true);
            if ($conflicts !== []) {
                throw new ShiftOverlapException(
                    'Cannot create repeating shifts because one or more occurrences overlap existing shifts.',
                    $conflicts
                );
            }

            $seriesId = (string) Str::ulid();
            $createdIds = [];

            foreach ($planned as $item) {
                $created = DoctorShift::create([
                    'doctor_id' => $doctorId,
                    'starts_at' => $item['starts_at'],
                    'ends_at' => $item['ends_at'],
                    'type' => $item['type'],
                    'notes' => $notes,
                    'series_id' => $seriesId,
                    'created_by' => $actor->doctor_id,
                ]);
                $createdIds[] = $created->id;
            }

            $shifts = DoctorShift::query()
                ->with(['doctor' => fn ($q) => $q->withTrashed()])
                ->whereIn('id', $createdIds)
                ->orderBy('starts_at', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            $nowUtc = now()->utc();
            $upcomingCount = $shifts->filter(
                static fn (DoctorShift $s): bool => $s->ends_at->copy()->utc()->greaterThan($nowUtc)
            )->count();

            if ($upcomingCount > 0) {
                $firstDate = $planned[0]['date'] ?? '';
                $lastDate = $planned[count($planned) - 1]['date'] ?? '';
                $rangeText = $firstDate !== '' && $lastDate !== '' ? "{$firstDate} to {$lastDate}" : null;

                $this->pushNotificationService->notifyBulkShiftSummary(
                    doctorId: $doctorId,
                    action: 'assigned',
                    affectedCount: $upcomingCount,
                    contextRange: $rangeText,
                    seriesId: $seriesId,
                );
            }

            return [
                'dry_run' => false,
                'series_id' => $seriesId,
                'occurrences_count' => $shifts->count(),
                'shifts' => $shifts,
            ];
        }, 3);
    }

    /**
     * Copy a 7-day source week of shifts to a target week, preserving hospital wall-clock times across DST.
     *
     * Supports `dry_run: true` for conflict preview, and always re-checks all conflicts inside a
     * doctor-locked transaction on commit (all-or-nothing).
     *
     * @param  array<string, mixed>  $data
     * @return array{
     *     dry_run: bool,
     *     source_week_start: string,
     *     target_week_start: string,
     *     copied_count: int,
     *     skipped_inactive_count: int,
     *     doctor_ids: list<string>,
     *     candidates?: list<array<string, mixed>>,
     *     conflicts?: list<array<string, mixed>>,
     *     shifts?: Collection<int, DoctorShift>
     * }
     */
    public function copyWeek(Doctor $actor, array $data): array
    {
        $sourceStartStr = (string) $data['source_week_start'];
        $targetStartStr = (string) $data['target_week_start'];
        $filterDoctorId = isset($data['doctor_id']) && is_string($data['doctor_id']) && trim($data['doctor_id']) !== ''
            ? trim($data['doctor_id'])
            : null;
        $dryRun = (bool) ($data['dry_run'] ?? false);

        $sourceStartDate = CarbonImmutable::createFromFormat('!Y-m-d', $sourceStartStr, 'UTC');
        $targetStartDate = CarbonImmutable::createFromFormat('!Y-m-d', $targetStartStr, 'UTC');
        $sourceEndDate = $sourceStartDate->addDays(6);

        $sourceFromUtc = HospitalShiftTime::startOfDayUtc($sourceStartStr);
        $sourceToUtc = HospitalShiftTime::endOfDayExclusiveUtc($sourceEndDate->format('Y-m-d'));
        $tz = HospitalShiftTime::timezone();

        $sourceQuery = DoctorShift::query()
            ->with(['doctor' => fn ($q) => $q->withTrashed()])
            ->where('starts_at', '>=', $sourceFromUtc)
            ->where('starts_at', '<', $sourceToUtc)
            ->orderBy('starts_at', 'asc')
            ->orderBy('id', 'asc');

        if ($filterDoctorId !== null) {
            $sourceQuery->where('doctor_id', $filterDoctorId);
        }

        $sourceShifts = $sourceQuery->get();

        $skippedInactive = 0;
        /** @var list<array{source_shift_id: string, doctor_id: string, doctor_name: string, date: string, starts_at: Carbon, ends_at: Carbon, duration_minutes: int, type: string, notes: ?string, dst_note: ?string}> $planned */
        $planned = [];

        foreach ($sourceShifts as $srcShift) {
            $doc = $srcShift->doctor;
            if ($doc === null || $doc->trashed() || ! $doc->isApproved()) {
                $skippedInactive++;
                continue;
            }

            $srcLocalStart = $srcShift->starts_at->copy()->utc()->setTimezone($tz);
            $srcLocalEnd = $srcShift->ends_at->copy()->utc()->setTimezone($tz);
            $srcStartDay = CarbonImmutable::createFromFormat('!Y-m-d', $srcLocalStart->format('Y-m-d'), 'UTC');
            $dayOffset = (int) $sourceStartDate->diffInDays($srcStartDay, false);

            if ($dayOffset < 0 || $dayOffset > 6) {
                continue;
            }

            $targetDay = $targetStartDate->addDays($dayOffset);
            $targetDayStr = $targetDay->format('Y-m-d');

            if ($srcShift->type !== 'custom') {
                $resolved = HospitalShiftTime::resolvePresetForDate($targetDayStr, (string) $srcShift->type);
            } else {
                $srcEndDay = CarbonImmutable::createFromFormat('!Y-m-d', $srcLocalEnd->format('Y-m-d'), 'UTC');
                $spanDays = max(0, (int) $srcStartDay->diffInDays($srcEndDay, false));
                $targetEndDayStr = $targetDay->addDays($spanDays)->format('Y-m-d');
                $resolved = HospitalShiftTime::resolveLocalRange(
                    "{$targetDayStr}T" . $srcLocalStart->format('H:i:s'),
                    "{$targetEndDayStr}T" . $srcLocalEnd->format('H:i:s'),
                );
            }

            $this->assertValidDuration($resolved['starts_at'], $resolved['ends_at']);

            $planned[] = [
                'source_shift_id' => (string) $srcShift->id,
                'doctor_id' => (string) $srcShift->doctor_id,
                'doctor_name' => (string) $doc->full_name,
                'date' => $targetDayStr,
                'starts_at' => $resolved['starts_at'],
                'ends_at' => $resolved['ends_at'],
                'duration_minutes' => (int) round(($resolved['ends_at']->getTimestamp() - $resolved['starts_at']->getTimestamp()) / 60),
                'type' => (string) $srcShift->type,
                'notes' => $srcShift->notes,
                'dst_note' => $resolved['dst_note'],
            ];
        }

        if ($planned === []) {
            throw ValidationException::withMessages([
                'source_week_start' => ['No eligible shifts found in the source week to copy.'],
            ]);
        }

        $doctorIds = array_values(array_unique(array_column($planned, 'doctor_id')));
        sort($doctorIds);

        if ($dryRun) {
            $conflicts = $this->findCopyWeekConflicts($planned, false);

            return [
                'dry_run' => true,
                'source_week_start' => $sourceStartStr,
                'target_week_start' => $targetStartStr,
                'copied_count' => count($planned),
                'skipped_inactive_count' => $skippedInactive,
                'doctor_ids' => $doctorIds,
                'candidates' => array_map(static fn (array $item): array => [
                    'source_shift_id' => $item['source_shift_id'],
                    'doctor_id' => $item['doctor_id'],
                    'doctor_name' => $item['doctor_name'],
                    'date' => $item['date'],
                    'starts_at' => $item['starts_at']->toIso8601ZuluString(),
                    'ends_at' => $item['ends_at']->toIso8601ZuluString(),
                    'duration_minutes' => $item['duration_minutes'],
                    'type' => $item['type'],
                    'dst_note' => $item['dst_note'],
                ], $planned),
                'conflicts' => $conflicts,
            ];
        }

        // Commit path: lock all affected doctors in sorted order, re-verify eligibility & re-check ALL conflicts
        return DB::transaction(function () use ($actor, $doctorIds, $planned, $sourceStartStr, $targetStartStr, $skippedInactive): array {
            $lockedDoctors = Doctor::withTrashed()
                ->whereIn('doctor_id', $doctorIds)
                ->orderBy('doctor_id', 'asc')
                ->lockForUpdate()
                ->get()
                ->keyBy('doctor_id');

            foreach ($doctorIds as $docId) {
                $this->assertDoctorEligible($lockedDoctors->get($docId));
            }

            $conflicts = $this->findCopyWeekConflicts($planned, true);
            if ($conflicts !== []) {
                throw new ShiftOverlapException(
                    'Cannot copy week because one or more copied shifts overlap existing shifts.',
                    $conflicts
                );
            }

            $createdIds = [];
            foreach ($planned as $item) {
                $created = DoctorShift::create([
                    'doctor_id' => $item['doctor_id'],
                    'starts_at' => $item['starts_at'],
                    'ends_at' => $item['ends_at'],
                    'type' => $item['type'],
                    'notes' => $item['notes'],
                    'series_id' => null,
                    'created_by' => $actor->doctor_id,
                ]);
                $createdIds[] = $created->id;
            }

            $shifts = DoctorShift::query()
                ->with(['doctor' => fn ($q) => $q->withTrashed()])
                ->whereIn('id', $createdIds)
                ->orderBy('starts_at', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            $nowUtc = now()->utc();
            foreach ($shifts->groupBy('doctor_id') as $docId => $docShifts) {
                $upcomingCount = $docShifts->filter(
                    static fn (DoctorShift $s): bool => $s->ends_at->copy()->utc()->greaterThan($nowUtc)
                )->count();

                if ($upcomingCount > 0) {
                    $this->pushNotificationService->notifyBulkShiftSummary(
                        doctorId: (string) $docId,
                        action: 'assigned',
                        affectedCount: $upcomingCount,
                        contextRange: "week of {$targetStartStr}",
                    );
                }
            }

            return [
                'dry_run' => false,
                'source_week_start' => $sourceStartStr,
                'target_week_start' => $targetStartStr,
                'copied_count' => $shifts->count(),
                'skipped_inactive_count' => $skippedInactive,
                'doctor_ids' => $doctorIds,
                'shifts' => $shifts,
            ];
        }, 3);
    }

    /**
     * Swap the assigned doctors of two shifts atomically inside a single locked transaction.
     *
     * @return array{
     *     shifts: list<DoctorShift>,
     *     old: array{shift_a: array<string, mixed>, shift_b: array<string, mixed>},
     *     new: array{shift_a: array<string, mixed>, shift_b: array<string, mixed>}
     * }
     */
    public function swap(string $shiftAId, string $shiftBId): array
    {
        return DB::transaction(function () use ($shiftAId, $shiftBId): array {
            $peekRows = DoctorShift::query()
                ->whereIn('id', [$shiftAId, $shiftBId])
                ->get(['id', 'doctor_id'])
                ->keyBy('id');

            if (! $peekRows->has($shiftAId) || ! $peekRows->has($shiftBId)) {
                DoctorShift::query()->where('id', $peekRows->has($shiftAId) ? $shiftBId : $shiftAId)->firstOrFail();
            }

            $doctorIds = array_values(array_unique([
                (string) $peekRows->get($shiftAId)->doctor_id,
                (string) $peekRows->get($shiftBId)->doctor_id,
            ]));
            sort($doctorIds);

            // Canonical lock order: doctors sorted by doctor_id FIRST, then shifts sorted by id SECOND
            $lockedDoctors = Doctor::withTrashed()
                ->whereIn('doctor_id', $doctorIds)
                ->orderBy('doctor_id', 'asc')
                ->lockForUpdate()
                ->get()
                ->keyBy('doctor_id');

            $shiftIdsSorted = [$shiftAId, $shiftBId];
            sort($shiftIdsSorted);

            $lockedShifts = DoctorShift::query()
                ->whereIn('id', $shiftIdsSorted)
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var DoctorShift|null $shiftA */
            $shiftA = $lockedShifts->get($shiftAId);
            /** @var DoctorShift|null $shiftB */
            $shiftB = $lockedShifts->get($shiftBId);

            if ($shiftA === null || $shiftB === null) {
                DoctorShift::query()->where('id', $shiftA === null ? $shiftAId : $shiftBId)->firstOrFail();
            }

            $doctorAId = (string) $shiftA->doctor_id;
            $doctorBId = (string) $shiftB->doctor_id;

            // If a concurrent reassignment changed either doctor before we locked, lock the true doctors too
            $missingDocIds = array_values(array_unique(array_filter([
                $lockedDoctors->has($doctorAId) ? null : $doctorAId,
                $lockedDoctors->has($doctorBId) ? null : $doctorBId,
            ])));
            if ($missingDocIds !== []) {
                sort($missingDocIds);
                foreach (Doctor::withTrashed()->whereIn('doctor_id', $missingDocIds)->orderBy('doctor_id', 'asc')->lockForUpdate()->get() as $extra) {
                    $lockedDoctors->put($extra->doctor_id, $extra);
                }
            }

            if ($doctorAId === $doctorBId) {
                throw ValidationException::withMessages([
                    'shift_b_id' => ['Cannot swap two shifts assigned to the same doctor.'],
                ]);
            }

            $this->assertDoctorEligible($lockedDoctors->get($doctorAId));
            $this->assertDoctorEligible($lockedDoctors->get($doctorBId));

            $oldA = $shiftA->toAuditSnapshot();
            $oldB = $shiftB->toAuditSnapshot();

            // Check overlap for doctorB taking shiftA, and doctorA taking shiftB (excluding both swapped shifts)
            $conflicts = array_merge(
                $this->findOverlappingShifts($doctorBId, $shiftA->starts_at->copy()->utc(), $shiftA->ends_at->copy()->utc(), [$shiftA->id, $shiftB->id], true),
                $this->findOverlappingShifts($doctorAId, $shiftB->starts_at->copy()->utc(), $shiftB->ends_at->copy()->utc(), [$shiftA->id, $shiftB->id], true),
            );

            if ($conflicts !== []) {
                throw new ShiftOverlapException(
                    'Cannot swap shifts because the swap would create an overlapping shift.',
                    $conflicts
                );
            }

            $shiftA->forceFill(['doctor_id' => $doctorBId])->save();
            $shiftB->forceFill(['doctor_id' => $doctorAId])->save();

            $nowUtc = now()->utc();
            $hasUpcomingSwappedShift = $shiftA->ends_at->copy()->utc()->greaterThan($nowUtc)
                || $shiftB->ends_at->copy()->utc()->greaterThan($nowUtc);

            if ($hasUpcomingSwappedShift) {
                $this->pushNotificationService->notifyBulkShiftSummary(
                    doctorId: $doctorAId,
                    action: 'swapped',
                    affectedCount: 1,
                );
                $this->pushNotificationService->notifyBulkShiftSummary(
                    doctorId: $doctorBId,
                    action: 'swapped',
                    affectedCount: 1,
                );
            }

            $shiftA->load(['doctor' => fn ($q) => $q->withTrashed()]);
            $shiftB->load(['doctor' => fn ($q) => $q->withTrashed()]);

            return [
                'shifts' => [$shiftA, $shiftB],
                'old' => [
                    'shift_a' => $oldA,
                    'shift_b' => $oldB,
                ],
                'new' => [
                    'shift_a' => $shiftA->toAuditSnapshot(),
                    'shift_b' => $shiftB->toAuditSnapshot(),
                ],
            ];
        }, 3);
    }

    /**
     * Compute monthly SCHEDULED hours (not attendance) per doctor for a given `YYYY-MM` month in
     * `config('hospital.timezone')`.
     *
     * - Shifts crossing month boundaries are split accurately at the hospital timezone month boundary.
     * - Deleted doctors who worked during the month are included; if deleted mid-shift, they are
     *   credited only up to `doctor.deleted_at`.
     *
     * @return array{
     *     month: string,
     *     timezone: string,
     *     hours_basis: string,
     *     note: string,
     *     range: array{from: string, to: string},
     *     totals: array{doctors_count: int, shifts_count: int, scheduled_minutes: int, scheduled_hours: float},
     *     doctors: list<array{
     *         doctor_id: string,
     *         full_name: string,
     *         is_deactivated: bool,
     *         deleted_at: ?string,
     *         shifts_count: int,
     *         scheduled_minutes: int,
     *         scheduled_hours: float,
     *         by_type: array{
     *             morning: array{shifts: int, minutes: int, hours: float},
     *             evening: array{shifts: int, minutes: int, hours: float},
     *             night: array{shifts: int, minutes: int, hours: float},
     *             custom: array{shifts: int, minutes: int, hours: float}
     *         }
     *     }>
     * }
     */
    public function monthlyScheduledHoursReport(string $month): array
    {
        $tzName = HospitalShiftTime::timezoneName();
        $firstDay = CarbonImmutable::createFromFormat('!Y-m-d', "{$month}-01", 'UTC');
        $nextMonthFirstDay = $firstDay->addMonth()->format('Y-m-d');

        $monthStartUtc = HospitalShiftTime::startOfDayUtc("{$month}-01", $tzName);
        $monthEndUtc = HospitalShiftTime::startOfDayUtc($nextMonthFirstDay, $tzName);

        $monthStartTs = $monthStartUtc->getTimestamp();
        $monthEndTs = $monthEndUtc->getTimestamp();

        $shifts = DoctorShift::query()
            ->with(['doctor' => fn ($q) => $q->withTrashed()])
            ->where('starts_at', '<', $monthEndUtc)
            ->where('ends_at', '>', $monthStartUtc)
            ->orderBy('starts_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        /** @var array<string, array{
         *     doctor_id: string,
         *     full_name: string,
         *     is_deactivated: bool,
         *     deleted_at: ?string,
         *     shifts_count: int,
         *     scheduled_seconds: int,
         *     by_type: array<string, array{shifts: int, seconds: int}>
         * }> $byDoctor
         */
        $byDoctor = [];

        foreach ($shifts as $shift) {
            $doctor = $shift->doctor;
            $docId = (string) $shift->doctor_id;

            $startTs = $shift->starts_at->copy()->utc()->getTimestamp();
            $endTs = $shift->ends_at->copy()->utc()->getTimestamp();

            // Credit deleted doctors only up to their deletion timestamp
            $deletedAt = $doctor?->deleted_at;
            if ($deletedAt !== null) {
                $endTs = min($endTs, $deletedAt->copy()->utc()->getTimestamp());
            }

            if ($endTs <= $startTs) {
                continue;
            }

            $clampedStart = max($startTs, $monthStartTs);
            $clampedEnd = min($endTs, $monthEndTs);

            if ($clampedEnd <= $clampedStart) {
                continue;
            }

            $creditedSeconds = $clampedEnd - $clampedStart;
            $type = in_array((string) $shift->type, DoctorShift::TYPES, true)
                ? (string) $shift->type
                : 'custom';

            if (! isset($byDoctor[$docId])) {
                $byDoctor[$docId] = [
                    'doctor_id' => $docId,
                    'full_name' => (string) ($doctor?->full_name ?? $docId),
                    'is_deactivated' => $doctor !== null && $doctor->trashed(),
                    'deleted_at' => $deletedAt?->copy()->utc()->toIso8601ZuluString(),
                    'shifts_count' => 0,
                    'scheduled_seconds' => 0,
                    'by_type' => [
                        'morning' => ['shifts' => 0, 'seconds' => 0],
                        'evening' => ['shifts' => 0, 'seconds' => 0],
                        'night' => ['shifts' => 0, 'seconds' => 0],
                        'custom' => ['shifts' => 0, 'seconds' => 0],
                    ],
                ];
            }

            $byDoctor[$docId]['shifts_count']++;
            $byDoctor[$docId]['scheduled_seconds'] += $creditedSeconds;
            $byDoctor[$docId]['by_type'][$type]['shifts']++;
            $byDoctor[$docId]['by_type'][$type]['seconds'] += $creditedSeconds;
        }

        // Sort deterministically by full_name ASC, doctor_id ASC
        uasort($byDoctor, static function (array $a, array $b): int {
            $cmp = strcasecmp($a['full_name'], $b['full_name']);

            return $cmp !== 0 ? $cmp : strcmp($a['doctor_id'], $b['doctor_id']);
        });

        $rows = [];
        $totalShifts = 0;
        $totalMinutes = 0;

        foreach ($byDoctor as $entry) {
            $minutes = (int) round($entry['scheduled_seconds'] / 60);
            $hours = round($minutes / 60, 2);
            $totalShifts += $entry['shifts_count'];
            $totalMinutes += $minutes;

            $formattedByType = [];
            foreach (DoctorShift::TYPES as $typeKey) {
                $tMins = (int) round($entry['by_type'][$typeKey]['seconds'] / 60);
                $formattedByType[$typeKey] = [
                    'shifts' => $entry['by_type'][$typeKey]['shifts'],
                    'minutes' => $tMins,
                    'hours' => round($tMins / 60, 2),
                ];
            }

            $rows[] = [
                'doctor_id' => $entry['doctor_id'],
                'full_name' => $entry['full_name'],
                'is_deactivated' => $entry['is_deactivated'],
                'deleted_at' => $entry['deleted_at'],
                'shifts_count' => $entry['shifts_count'],
                'scheduled_minutes' => $minutes,
                'scheduled_hours' => $hours,
                'by_type' => $formattedByType,
            ];
        }

        return [
            'month' => $month,
            'timezone' => $tzName,
            'hours_basis' => 'scheduled_hours_not_attendance',
            'note' => 'Scheduled hours based on assigned shifts (not attendance logs). Shifts crossing month boundaries are split in the hospital timezone; deactivated doctors are credited only up to their deactivation time.',
            'range' => [
                'from' => $monthStartUtc->toIso8601ZuluString(),
                'to' => $monthEndUtc->toIso8601ZuluString(),
            ],
            'totals' => [
                'doctors_count' => count($rows),
                'shifts_count' => $totalShifts,
                'scheduled_minutes' => $totalMinutes,
                'scheduled_hours' => round($totalMinutes / 60, 2),
            ],
            'doctors' => $rows,
        ];
    }

    /**
     * Export the monthly SCHEDULED hours report as a formula-injection-safe CSV string.
     *
     * @return array{csv: string, count: int, month: string}
     */
    public function exportMonthlyScheduledHoursCsv(string $month): array
    {
        $report = $this->monthlyScheduledHoursReport($month);

        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return ['csv' => '', 'count' => 0, 'month' => $month];
        }

        // Prepend UTF-8 BOM so Microsoft Excel detects UTF-8 (e.g. Arabic doctor names) automatically
        fwrite($handle, "\xEF\xBB\xBF");

        fputcsv($handle, [
            'month',
            'timezone',
            'doctor_id',
            'doctor_name',
            'account_status',
            'shifts_count',
            'scheduled_hours',
            'scheduled_minutes',
            'morning_scheduled_hours',
            'evening_scheduled_hours',
            'night_scheduled_hours',
            'custom_scheduled_hours',
            'hours_basis',
        ]);

        foreach ($report['doctors'] as $row) {
            fputcsv($handle, [
                $this->auditService->sanitizeCsvCell($report['month']),
                $this->auditService->sanitizeCsvCell($report['timezone']),
                $this->auditService->sanitizeCsvCell($row['doctor_id']),
                $this->auditService->sanitizeCsvCell($row['full_name']),
                $this->auditService->sanitizeCsvCell($row['is_deactivated'] ? 'deactivated' : 'active'),
                $this->auditService->sanitizeCsvCell((string) $row['shifts_count']),
                $this->auditService->sanitizeCsvCell(number_format($row['scheduled_hours'], 2, '.', '')),
                $this->auditService->sanitizeCsvCell((string) $row['scheduled_minutes']),
                $this->auditService->sanitizeCsvCell(number_format($row['by_type']['morning']['hours'], 2, '.', '')),
                $this->auditService->sanitizeCsvCell(number_format($row['by_type']['evening']['hours'], 2, '.', '')),
                $this->auditService->sanitizeCsvCell(number_format($row['by_type']['night']['hours'], 2, '.', '')),
                $this->auditService->sanitizeCsvCell(number_format($row['by_type']['custom']['hours'], 2, '.', '')),
                $this->auditService->sanitizeCsvCell('Scheduled hours (not attendance)'),
            ]);
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return [
            'csv' => $csv,
            'count' => count($report['doctors']),
            'month' => $month,
        ];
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
        $conflicts = $this->findOverlappingShifts(
            $doctorId,
            $startsAt,
            $endsAt,
            $excludeShiftId !== null ? [$excludeShiftId] : [],
            true
        );

        if ($conflicts === []) {
            return;
        }

        throw new ShiftOverlapException(
            'This shift overlaps with an existing shift for the selected doctor.',
            $conflicts
        );
    }

    /**
     * @param  list<string>  $excludeShiftIds
     * @return list<array{id: string, doctor_id: string, starts_at: string, ends_at: string, type: string}>
     */
    private function findOverlappingShifts(
        string $doctorId,
        Carbon $startsAt,
        Carbon $endsAt,
        array $excludeShiftIds = [],
        bool $lockForUpdate = false,
    ): array {
        $query = DoctorShift::query()
            ->where('doctor_id', $doctorId)
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->orderBy('starts_at', 'asc');

        if ($excludeShiftIds !== []) {
            $query->whereNotIn('id', $excludeShiftIds);
        }

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()->map(static fn (DoctorShift $s): array => [
            'id' => (string) $s->id,
            'doctor_id' => (string) $s->doctor_id,
            'starts_at' => (string) $s->starts_at->copy()->utc()->toIso8601ZuluString(),
            'ends_at' => (string) $s->ends_at->copy()->utc()->toIso8601ZuluString(),
            'type' => (string) $s->type,
        ])->values()->all();
    }

    /**
     * @param  list<array{date: string, starts_at: Carbon, ends_at: Carbon, duration_minutes: int, type: string, dst_note: ?string}>  $planned
     * @return list<array<string, mixed>>
     */
    private function findConflictsForPlanned(string $doctorId, array $planned, bool $lockForUpdate): array
    {
        $conflicts = [];

        foreach ($planned as $item) {
            $existing = $this->findOverlappingShifts($doctorId, $item['starts_at'], $item['ends_at'], [], $lockForUpdate);
            foreach ($existing as $hit) {
                $conflicts[] = [
                    'id' => $hit['id'],
                    'doctor_id' => $doctorId,
                    'date' => $item['date'],
                    'candidate_starts_at' => $item['starts_at']->toIso8601ZuluString(),
                    'candidate_ends_at' => $item['ends_at']->toIso8601ZuluString(),
                    'starts_at' => $hit['starts_at'],
                    'ends_at' => $hit['ends_at'],
                    'type' => $hit['type'],
                ];
            }
        }

        return $conflicts;
    }

    /**
     * Check conflicts against both existing DB shifts AND intra-batch duplicates when copying a week.
     *
     * @param  list<array{source_shift_id: string, doctor_id: string, doctor_name: string, date: string, starts_at: Carbon, ends_at: Carbon, duration_minutes: int, type: string, notes: ?string, dst_note: ?string}>  $planned
     * @return list<array<string, mixed>>
     */
    private function findCopyWeekConflicts(array $planned, bool $lockForUpdate): array
    {
        $conflicts = [];

        foreach ($planned as $idx => $item) {
            $existing = $this->findOverlappingShifts($item['doctor_id'], $item['starts_at'], $item['ends_at'], [], $lockForUpdate);
            foreach ($existing as $hit) {
                $conflicts[] = [
                    'id' => $hit['id'],
                    'doctor_id' => $item['doctor_id'],
                    'doctor_name' => $item['doctor_name'],
                    'date' => $item['date'],
                    'candidate_starts_at' => $item['starts_at']->toIso8601ZuluString(),
                    'candidate_ends_at' => $item['ends_at']->toIso8601ZuluString(),
                    'starts_at' => $hit['starts_at'],
                    'ends_at' => $hit['ends_at'],
                    'type' => $hit['type'],
                ];
            }

            // Also check against earlier planned entries for the same doctor (e.g. DST compression)
            for ($prevIdx = 0; $prevIdx < $idx; $prevIdx++) {
                $prev = $planned[$prevIdx];
                if ($prev['doctor_id'] !== $item['doctor_id']) {
                    continue;
                }
                if ($prev['starts_at']->lt($item['ends_at']) && $prev['ends_at']->gt($item['starts_at'])) {
                    $conflicts[] = [
                        'id' => $prev['source_shift_id'],
                        'doctor_id' => $item['doctor_id'],
                        'doctor_name' => $item['doctor_name'],
                        'date' => $item['date'],
                        'candidate_starts_at' => $item['starts_at']->toIso8601ZuluString(),
                        'candidate_ends_at' => $item['ends_at']->toIso8601ZuluString(),
                        'starts_at' => $prev['starts_at']->toIso8601ZuluString(),
                        'ends_at' => $prev['ends_at']->toIso8601ZuluString(),
                        'type' => $prev['type'],
                    ];
                }
            }
        }

        return $conflicts;
    }
}
