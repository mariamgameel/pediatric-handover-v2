<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Patients\ChangePatientStatusRequest;
use App\Http\Requests\Api\Patients\ListPatientsRequest;
use App\Http\Requests\Api\Patients\StorePatientRequest;
use App\Http\Resources\PatientResource;
use App\Http\Resources\PatientStatusEventResource;
use App\Models\Doctor;
use App\Models\Patient;
use App\Services\AuditService;
use App\Services\PatientService;
use App\Support\ApiResponse;
use App\Support\DatabaseErrors;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PatientController extends Controller
{
    public function __construct(
        protected PatientService $patientService,
        protected AuditService $auditService,
    ) {
    }

    /**
     * List and search patients.
     *
     * @response 200 {
     *   "success": true,
     *   "message": null,
     *   "data": [
     *     {
     *       "patient_id": "PAT-10001",
     *       "full_name": "Baby John Doe",
     *       "date_of_birth": "2024-01-15",
     *       "gender": "male",
     *       "created_at": "2026-11-20T18:00:00Z",
     *       "updated_at": "2026-11-20T18:00:00Z"
     *     }
     *   ],
     *   "meta": {
     *     "current_page": 1,
     *     "per_page": 20,
     *     "total": 1,
     *     "last_page": 1
     *   }
     * }
     * @response 401 {
     *   "success": false,
     *   "message": "Unauthenticated.",
     *   "error": { "code": "unauthenticated" }
     * }
     * @response 422 {
     *   "success": false,
     *   "message": "Validation failed.",
     *   "error": { "code": "validation_failed" }
     * }
     * @response 429 {
     *   "success": false,
     *   "message": "Too many requests.",
     *   "error": { "code": "too_many_requests" }
     * }
     */
    public function index(ListPatientsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Patient::class);

        $filters = $request->validated();
        $perPage = (int) ($filters['per_page'] ?? 20);

        $paginator = $this->patientService->paginate($filters, $perPage);

        /** @var list<array<string, mixed>> $items */
        $items = PatientResource::collection($paginator->items())->resolve();

        $meta = [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ];

        return ApiResponse::success($items, null, 200, $meta);
    }

    /**
     * Create a new patient record (any active approved doctor or admin).
     */
    public function store(StorePatientRequest $request): JsonResponse
    {
        Gate::authorize('create', Patient::class);

        try {
            $patient = $this->patientService->create($request->validated());
        } catch (QueryException $e) {
            if (DatabaseErrors::isUniqueConstraintViolation($e)) {
                throw ValidationException::withMessages([
                    'patient_id' => ['The patient id has already been taken.'],
                ]);
            }

            throw $e;
        }

        $this->auditService->record(
            event: 'patient.created',
            actorDoctorId: $request->user()?->doctor_id,
            targetType: 'patient',
            targetId: $patient->patient_id,
            metadata: [
                'initial_status' => $patient->status,
            ],
            ipAddress: $request->ip(),
        );

        return ApiResponse::success([
            'patient' => new PatientResource($patient),
        ], 'Patient created successfully.', 201);
    }

    /**
     * Get patient details by patient_id.
     *
     * @response 200 {
     *   "success": true,
     *   "message": null,
     *   "data": {
     *     "patient": {
     *       "patient_id": "PAT-10001",
     *       "full_name": "Baby John Doe",
     *       "date_of_birth": "2024-01-15",
     *       "gender": "male",
     *       "created_at": "2026-11-20T18:00:00Z",
     *       "updated_at": "2026-11-20T18:00:00Z"
     *     }
     *   }
     * }
     * @response 401 {
     *   "success": false,
     *   "message": "Unauthenticated.",
     *   "error": { "code": "unauthenticated" }
     * }
     * @response 404 {
     *   "success": false,
     *   "message": "Resource not found.",
     *   "error": { "code": "not_found" }
     * }
     * @response 429 {
     *   "success": false,
     *   "message": "Too many requests.",
     *   "error": { "code": "too_many_requests" }
     * }
     */
    public function show(Request $request, string $patient_id): JsonResponse
    {
        $patient = Patient::findOrFail($patient_id);

        Gate::authorize('view', $patient);

        Log::channel('audit')->info('patient.viewed', [
            'actor_doctor_id' => $request->user()?->doctor_id,
            'patient_id' => $patient->patient_id,
            'ip' => $request->ip(),
        ]);

        return ApiResponse::success([
            'patient' => new PatientResource($patient),
        ]);
    }

    /**
     * Record a patient admission status transition (admitted / transferred / discharged).
     */
    public function changeStatus(ChangePatientStatusRequest $request, string $patient_id): JsonResponse
    {
        /** @var Doctor $actor */
        $actor = $request->user();

        $result = $this->patientService->changeStatus($patient_id, $actor, $request->validated());
        $patient = $result['patient'];
        $event = $result['event'];

        $this->auditService->record(
            event: 'patient.status.changed',
            actorDoctorId: $actor->doctor_id,
            targetType: 'patient',
            targetId: $patient->patient_id,
            metadata: [
                'event_id' => $event->event_id,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'effective_at' => $event->effective_at?->toIso8601ZuluString(),
                'has_destination' => $event->destination !== null,
                'has_note' => $event->note !== null,
            ],
            ipAddress: $request->ip(),
        );

        return ApiResponse::success([
            'patient' => new PatientResource($patient),
            'event' => new PatientStatusEventResource($event),
        ], 'Patient status updated successfully.');
    }

    /**
     * List append-only admission status history for a patient (newest first).
     */
    public function statusHistory(Request $request, string $patient_id): JsonResponse
    {
        $patient = Patient::findOrFail($patient_id);
        Gate::authorize('view', $patient);

        $events = $this->patientService->getStatusHistory($patient->patient_id);

        /** @var list<array<string, mixed>> $items */
        $items = PatientStatusEventResource::collection($events)->resolve();

        $meta = [
            'total_events' => count($items),
            'history_scope' => 'recorded_transitions_only',
            'coverage_note' => 'Status history includes transitions recorded since admission-status tracking began. An empty history does not indicate that no earlier admissions or transfers occurred.',
        ];

        return ApiResponse::success($items, null, 200, $meta);
    }
}
