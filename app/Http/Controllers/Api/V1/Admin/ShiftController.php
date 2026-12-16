<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Admin\Shifts\ListShiftsRequest;
use App\Http\Requests\Api\Admin\Shifts\StoreShiftRequest;
use App\Http\Requests\Api\Admin\Shifts\UpdateShiftRequest;
use App\Http\Resources\DoctorShiftResource;
use App\Models\Doctor;
use App\Models\DoctorShift;
use App\Services\AuditService;
use App\Services\DoctorShiftService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
     * Delete a doctor shift (Admin only).
     */
    public function destroy(Request $request, string $shift_id): JsonResponse
    {
        $existing = DoctorShift::query()->where('id', $shift_id)->firstOrFail();
        Gate::authorize('delete', $existing);

        /** @var Doctor $actor */
        $actor = $request->user();
        $result = $this->shiftService->delete($shift_id);

        $this->auditService->record(
            event: 'admin.shift.deleted',
            actorDoctorId: $actor->doctor_id,
            targetType: 'doctor_shift',
            targetId: $result['shift_id'],
            metadata: [
                'old' => $result['old'],
                'new' => null,
            ],
            ipAddress: $request->ip(),
        );

        return ApiResponse::success(null, 'Shift deleted successfully.');
    }
}
