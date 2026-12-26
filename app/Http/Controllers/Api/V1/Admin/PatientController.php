<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Patients\StorePatientRequest;
use App\Http\Requests\Api\Patients\UpdatePatientRequest;
use App\Http\Resources\PatientResource;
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
use Illuminate\Validation\ValidationException;

class PatientController extends Controller
{
    public function __construct(
        protected PatientService $patientService,
        protected AuditService $auditService,
    ) {
    }

    /**
     * Create a new patient record (Admin only).
     *
     * @response 201 {
     *   "success": true,
     *   "message": "Patient created successfully.",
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
     * @response 403 {
     *   "success": false,
     *   "message": "This action is unauthorized.",
     *   "error": { "code": "forbidden" }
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
    public function store(StorePatientRequest $request): JsonResponse
    {
        Gate::authorize('create', Patient::class);

        /** @var Doctor $actor */
        $actor = $request->user();

        try {
            $patient = $this->patientService->create($request->validated(), $actor);
        } catch (QueryException $e) {
            if (DatabaseErrors::isUniqueConstraintViolation($e)) {
                $driverMessage = strtolower((string) ($e->errorInfo[2] ?? ''));
                if (str_contains($driverMessage, 'file_number')) {
                    throw ValidationException::withMessages([
                        'file_number' => ['The file number has already been taken.'],
                    ]);
                }

                throw ValidationException::withMessages([
                    'patient_id' => ['The patient id has already been taken.'],
                ]);
            }

            throw $e;
        }

        $auditMeta = [
            'initial_status' => $patient->status,
        ];
        if ($patient->initialClinicalProfileEvent !== null) {
            $auditMeta['event_id'] = $patient->initialClinicalProfileEvent->event_id;
            $auditMeta['changed_fields'] = $patient->initialClinicalProfileEvent->changed_fields;
        }

        $this->auditService->record(
            event: 'admin.patient.created',
            actorDoctorId: $actor->doctor_id,
            targetType: 'patient',
            targetId: $patient->patient_id,
            metadata: $auditMeta,
            ipAddress: $request->ip(),
        );

        return ApiResponse::success([
            'patient' => new PatientResource($patient),
        ], 'Patient created successfully.', 201);
    }

    /**
     * Update an existing patient record (Admin only).
     *
     * @response 200 {
     *   "success": true,
     *   "message": "Patient updated successfully.",
     *   "data": {
     *     "patient": {
     *       "patient_id": "PAT-10001",
     *       "full_name": "Baby John Doe Updated",
     *       "date_of_birth": "2024-01-16",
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
     * @response 403 {
     *   "success": false,
     *   "message": "This action is unauthorized.",
     *   "error": { "code": "forbidden" }
     * }
     * @response 404 {
     *   "success": false,
     *   "message": "Resource not found.",
     *   "error": { "code": "not_found" }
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
    public function update(UpdatePatientRequest $request, string $patient_id): JsonResponse
    {
        $patient = Patient::findOrFail($patient_id);

        Gate::authorize('update', $patient);

        $before = [
            'full_name' => $patient->full_name,
            'date_of_birth' => $patient->date_of_birth?->format('Y-m-d'),
            'gender' => $patient->gender,
        ];

        $updated = $this->patientService->update($patient, $request->validated());

        $changedFields = [];
        if ($updated->full_name !== $before['full_name']) {
            $changedFields[] = 'full_name';
        }
        if ($updated->date_of_birth?->format('Y-m-d') !== $before['date_of_birth']) {
            $changedFields[] = 'date_of_birth';
        }
        if ($updated->gender !== $before['gender']) {
            $changedFields[] = 'gender';
        }

        $this->auditService->record(
            event: 'admin.patient.updated',
            actorDoctorId: $request->user()?->doctor_id,
            targetType: 'patient',
            targetId: $updated->patient_id,
            metadata: [
                'changed_fields' => $changedFields,
            ],
            ipAddress: $request->ip(),
        );

        return ApiResponse::success([
            'patient' => new PatientResource($updated),
        ], 'Patient updated successfully.');
    }

    /**
     * Delete a patient record (Admin only).
     *
     * @response 200 {
     *   "success": true,
     *   "message": "Patient deleted successfully.",
     *   "data": null
     * }
     * @response 401 {
     *   "success": false,
     *   "message": "Unauthenticated.",
     *   "error": { "code": "unauthenticated" }
     * }
     * @response 403 {
     *   "success": false,
     *   "message": "This action is unauthorized.",
     *   "error": { "code": "forbidden" }
     * }
     * @response 404 {
     *   "success": false,
     *   "message": "Resource not found.",
     *   "error": { "code": "not_found" }
     * }
     * @response 409 {
     *   "success": false,
     *   "message": "Cannot delete patient because clinical updates exist.",
     *   "error": { "code": "patient_has_clinical_updates" }
     * }
     * @response 429 {
     *   "success": false,
     *   "message": "Too many requests.",
     *   "error": { "code": "too_many_requests" }
     * }
     */
    public function destroy(Request $request, string $patient_id): JsonResponse
    {
        $patient = Patient::findOrFail($patient_id);

        Gate::authorize('delete', $patient);

        $this->patientService->delete($patient);

        $this->auditService->record(
            event: 'admin.patient.deleted',
            actorDoctorId: $request->user()?->doctor_id,
            targetType: 'patient',
            targetId: $patient->patient_id,
            ipAddress: $request->ip(),
        );

        return ApiResponse::success(null, 'Patient deleted successfully.');
    }
}
