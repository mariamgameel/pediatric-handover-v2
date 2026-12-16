<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Admin\Shifts\CopyWeekShiftsRequest;
use App\Http\Requests\Api\Admin\Shifts\DeleteShiftRequest;
use App\Http\Requests\Api\Admin\Shifts\ListShiftsRequest;
use App\Http\Requests\Api\Admin\Shifts\MonthlyShiftReportRequest;
use App\Http\Requests\Api\Admin\Shifts\RepeatShiftRequest;
use App\Http\Requests\Api\Admin\Shifts\StoreShiftRequest;
use App\Http\Requests\Api\Admin\Shifts\SwapShiftsRequest;
use App\Http\Requests\Api\Admin\Shifts\UpdateShiftRequest;
use App\Http\Resources\DoctorShiftResource;
use App\Models\Doctor;
use App\Models\DoctorShift;
use App\Services\AuditService;
use App\Services\DoctorShiftService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ShiftController extends Controller
{
    public function __construct(
        protected DoctorShiftService $shiftService,
        protected AuditService $auditService,
    ) {
    }

    /**
     * List shifts overlapping a date range along with 24-hour coverage gaps (Admin only).
     */
    public function index(ListShiftsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', DoctorShift::class);

        $doctorId = $request->validated('doctor_id');
        $result = $this->shiftService->listWithCoverageGaps(
            fromUtc: $request->resolvedFromUtc(),
            toUtc: $request->resolvedToUtc(),
            doctorId: is_string($doctorId) ? $doctorId : null,
        );

        /** @var list<array<string, mixed>> $shifts */
        $shifts = DoctorShiftResource::collection($result['shifts'])->resolve();

        return ApiResponse::success([
            'shifts' => $shifts,
            'coverage_gaps' => $result['coverage_gaps'],
            'range' => $result['range'],
            'presets' => $result['presets'],
        ]);
    }

    /**
     * Return doctors currently on duty (Admin only).
     */
    public function onNow(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', DoctorShift::class);

        $result = $this->shiftService->onNow();

        /** @var list<array<string, mixed>> $shifts */
        $shifts = DoctorShiftResource::collection($result['shifts'])->resolve();

        return ApiResponse::success([
            'as_of' => $result['as_of'],
            'timezone' => $result['timezone'],
            'on_now' => $shifts,
            'count' => count($shifts),
        ]);
    }

    /**
     * Create a new doctor shift (Admin only).
     */
    public function store(StoreShiftRequest $request): JsonResponse
    {
        Gate::authorize('create', DoctorShift::class);

        /** @var Doctor $actor */
        $actor = $request->user();
        $result = $this->shiftService->create($actor, $request->validated());
        $shift = $result['shift'];

        $this->auditService->record(
            event: 'admin.shift.created',
            actorDoctorId: $actor->doctor_id,
            targetType: 'doctor_shift',
            targetId: $shift->id,
            metadata: [
                'new' => $result['new'],
                'dst_note' => $result['dst_note'],
            ],
            ipAddress: $request->ip(),
        );

        $meta = $result['dst_note'] !== null ? ['dst_note' => $result['dst_note']] : null;

        return ApiResponse::success([
            'shift' => new DoctorShiftResource($shift),
        ], 'Shift created successfully.', 201, $meta);
    }

    /**
     * Repeat a shift weekly up to 26 weeks (supports dry_run preview; saves all-or-nothing) (Admin only).
     */
    public function repeat(RepeatShiftRequest $request): JsonResponse
    {
        Gate::authorize('create', DoctorShift::class);

        /** @var Doctor $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $result = $this->shiftService->repeatWeekly($actor, $validated);

        if ($result['dry_run']) {
            return ApiResponse::success([
                'dry_run' => true,
                'occurrences_count' => $result['occurrences_count'],
                'candidates' => $result['candidates'] ?? [],
                'conflicts' => $result['conflicts'] ?? [],
            ]);
        }

        /** @var list<array<string, mixed>> $shifts */
        $shifts = DoctorShiftResource::collection($result['shifts'] ?? collect())->resolve();

        $this->auditService->record(
            event: 'admin.shift.series_created',
            actorDoctorId: $actor->doctor_id,
            targetType: 'doctor_shift',
            targetId: $result['series_id'],
            metadata: [
                'series_id' => $result['series_id'],
                'doctor_id' => (string) $validated['doctor_id'],
                'type' => (string) $validated['type'],
                'start_date' => (string) $validated['start_date'],
                'until_date' => (string) $validated['until_date'],
                'count' => $result['occurrences_count'],
            ],
            ipAddress: $request->ip(),
        );

        return ApiResponse::success([
            'dry_run' => false,
            'series_id' => $result['series_id'],
            'occurrences_count' => $result['occurrences_count'],
            'shifts' => $shifts,
        ], 'Repeating shifts created successfully.', 201);
    }

    /**
     * Copy a 7-day source week of shifts to a target week (supports dry_run preview; saves all-or-nothing) (Admin only).
     */
    public function copyWeek(CopyWeekShiftsRequest $request): JsonResponse
    {
        Gate::authorize('create', DoctorShift::class);

        /** @var Doctor $actor */
        $actor = $request->user();
        $result = $this->shiftService->copyWeek($actor, $request->validated());

        if ($result['dry_run']) {
            return ApiResponse::success([
                'dry_run' => true,
                'source_week_start' => $result['source_week_start'],
                'target_week_start' => $result['target_week_start'],
                'copied_count' => $result['copied_count'],
                'skipped_inactive_count' => $result['skipped_inactive_count'],
                'candidates' => $result['candidates'] ?? [],
                'conflicts' => $result['conflicts'] ?? [],
            ]);
        }

        /** @var list<array<string, mixed>> $shifts */
        $shifts = DoctorShiftResource::collection($result['shifts'] ?? collect())->resolve();

        $this->auditService->record(
            event: 'admin.shift.week_copied',
            actorDoctorId: $actor->doctor_id,
            targetType: 'doctor_shift',
            targetId: null,
            metadata: [
                'source_week_start' => $result['source_week_start'],
                'target_week_start' => $result['target_week_start'],
                'copied_count' => $result['copied_count'],
                'skipped_inactive_count' => $result['skipped_inactive_count'],
                'doctor_ids' => $result['doctor_ids'],
            ],
            ipAddress: $request->ip(),
        );

        return ApiResponse::success([
            'dry_run' => false,
            'source_week_start' => $result['source_week_start'],
            'target_week_start' => $result['target_week_start'],
            'copied_count' => $result['copied_count'],
            'skipped_inactive_count' => $result['skipped_inactive_count'],
            'shifts' => $shifts,
        ], 'Week copied successfully.', 201);
    }

    /**
     * Swap the assigned doctors of two shifts atomically (Admin only).
     */
    public function swap(SwapShiftsRequest $request): JsonResponse
    {
        Gate::authorize('create', DoctorShift::class);

        /** @var Doctor $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $result = $this->shiftService->swap(
            (string) $validated['shift_a_id'],
            (string) $validated['shift_b_id'],
        );

        $this->auditService->record(
            event: 'admin.shift.swapped',
            actorDoctorId: $actor->doctor_id,
            targetType: 'doctor_shift',
            targetId: (string) $validated['shift_a_id'],
            metadata: [
                'shift_a_id' => (string) $validated['shift_a_id'],
                'shift_b_id' => (string) $validated['shift_b_id'],
                'old' => $result['old'],
                'new' => $result['new'],
            ],
            ipAddress: $request->ip(),
        );

        /** @var list<array<string, mixed>> $shifts */
        $shifts = DoctorShiftResource::collection($result['shifts'])->resolve();

        return ApiResponse::success([
            'shifts' => $shifts,
        ], 'Shifts swapped successfully.');
    }

    /**
     * Update an existing doctor shift (Admin only).
     */
    public function update(UpdateShiftRequest $request, string $shift_id): JsonResponse
    {
        $existing = DoctorShift::query()->where('id', $shift_id)->firstOrFail();
        Gate::authorize('update', $existing);

        /** @var Doctor $actor */
        $actor = $request->user();
        $result = $this->shiftService->update($shift_id, $request->validated());
        $shift = $result['shift'];

        $this->auditService->record(
            event: 'admin.shift.updated',
            actorDoctorId: $actor->doctor_id,
            targetType: 'doctor_shift',
            targetId: $shift->id,
            metadata: [
                'old' => $result['old'],
                'new' => $result['new'],
                'dst_note' => $result['dst_note'],
            ],
            ipAddress: $request->ip(),
        );

        $meta = $result['dst_note'] !== null ? ['dst_note' => $result['dst_note']] : null;

        return ApiResponse::success([
            'shift' => new DoctorShiftResource($shift),
        ], 'Shift updated successfully.', 200, $meta);
    }

    /**
     * Delete a single shift or a shift and all following occurrences in its series (Admin only).
     */
    public function destroy(DeleteShiftRequest $request, string $shift_id): JsonResponse
    {
        $existing = DoctorShift::query()->where('id', $shift_id)->firstOrFail();
        Gate::authorize('delete', $existing);

        /** @var Doctor $actor */
        $actor = $request->user();
        $result = $this->shiftService->delete($shift_id, $request->scope());

        $this->auditService->record(
            event: 'admin.shift.deleted',
            actorDoctorId: $actor->doctor_id,
            targetType: 'doctor_shift',
            targetId: $result['shift_id'],
            metadata: [
                'scope' => $result['scope'],
                'series_id' => $result['series_id'],
                'deleted_count' => $result['deleted_count'],
                'kept_started_count' => $result['kept_started_count'],
                'old' => $result['scope'] === 'following' ? $result['deleted_snapshots'] : $result['old'],
                'new' => null,
            ],
            ipAddress: $request->ip(),
        );

        $message = match (true) {
            $result['scope'] === 'following' && $result['deleted_count'] === 0 && $result['kept_started_count'] > 0 => sprintf(
                'No future shifts deleted; %d already-started shift(s) were kept as history.',
                $result['kept_started_count']
            ),
            $result['scope'] === 'following' && $result['kept_started_count'] > 0 => sprintf(
                'Deleted %d upcoming shift(s); %d already-started shift(s) were kept as history.',
                $result['deleted_count'],
                $result['kept_started_count']
            ),
            $result['deleted_count'] > 1 => sprintf(
                'Deleted %d shifts from series.',
                $result['deleted_count']
            ),
            default => 'Shift deleted successfully.',
        };

        return ApiResponse::success([
            'deleted_count' => $result['deleted_count'],
            'kept_started_count' => $result['kept_started_count'],
            'scope' => $result['scope'],
        ], $message);
    }

    /**
     * Monthly scheduled hours report per doctor (splits shifts crossing month boundaries) (Admin only).
     */
    public function monthlyReport(MonthlyShiftReportRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', DoctorShift::class);

        $report = $this->shiftService->monthlyScheduledHoursReport(
            (string) $request->validated('month')
        );

        return ApiResponse::success($report);
    }

    /**
     * Export monthly scheduled hours report as a formula-injection-safe CSV (Admin only).
     */
    public function exportMonthlyReport(MonthlyShiftReportRequest $request): Response
    {
        Gate::authorize('viewAny', DoctorShift::class);

        $month = (string) $request->validated('month');
        $result = $this->shiftService->exportMonthlyScheduledHoursCsv($month);

        $this->auditService->record(
            event: 'admin.shift.monthly_report_exported',
            actorDoctorId: $request->user()?->doctor_id,
            targetType: 'doctor_shift',
            targetId: null,
            metadata: [
                'month' => $month,
                'doctors_count' => $result['count'],
            ],
            ipAddress: $request->ip(),
        );

        $filename = "scheduled-hours-{$month}.csv";

        return response($result['csv'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
