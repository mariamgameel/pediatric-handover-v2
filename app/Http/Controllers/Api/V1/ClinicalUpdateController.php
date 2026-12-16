<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ClinicalUpdates\ListClinicalUpdatesRequest;
use App\Http\Requests\Api\ClinicalUpdates\StoreClinicalUpdateRequest;
use App\Http\Resources\ClinicalUpdateResource;
use App\Http\Resources\RecentClinicalUpdateResource;
use App\Models\ClinicalUpdate;
use App\Models\Doctor;
use App\Services\AuditService;
use App\Services\ClinicalUpdateService;
use App\Services\PushNotificationService;
use App\Support\ApiResponse;
use App\Support\ClientCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class ClinicalUpdateController extends Controller
{
    public function __construct(
        protected ClinicalUpdateService $clinicalUpdateService,
        protected AuditService $auditService,
        protected PushNotificationService $pushNotificationService,
    ) {
    }

    /**
     * Create a new clinical update for a patient.
     *
     * Clinical updates are strictly append-only. The `content` field contains PLAIN TEXT;
     * clients must NEVER render it as HTML.
     *
     * @header Idempotency-Key string Optional idempotency key (8-64 alphanumeric, underscore, or dash characters).
     * @response 201 {
     *   "success": true,
     *   "message": "Clinical update created successfully.",
     *   "data": {
     *     "update": {
     *       "update_id": "01ARZ3NDEKTSV4RRFFQ69G5FAV",
     *       "patient_id": "PAT-10001",
     *       "content": "Patient vitals stable. Temperature 37.1 C.",
     *       "author": {
     *         "doctor_id": "DOC-10001",
     *         "full_name": "Dr. Sarah Connor",
     *         "is_deactivated": false
     *       },
     *       "corrects_update_id": null,
     *       "created_at": "2026-11-24T18:00:00Z"
     *     }
     *   }
     * }
     * @response 200 {
     *   "success": true,
     *   "message": null,
     *   "data": {
     *     "update": {
     *       "update_id": "01ARZ3NDEKTSV4RRFFQ69G5FAV",
     *       "patient_id": "PAT-10001",
     *       "content": "Patient vitals stable. Temperature 37.1 C.",
     *       "author": {
     *         "doctor_id": "DOC-10001",
     *         "full_name": "Dr. Sarah Connor",
     *         "is_deactivated": false
     *       },
     *       "corrects_update_id": null,
     *       "created_at": "2026-11-24T18:00:00Z"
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
     * @response 409 {
     *   "success": false,
     *   "message": "The idempotency key has already been used with a different request payload.",
     *   "error": { "code": "idempotency_key_conflict" }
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
    public function store(StoreClinicalUpdateRequest $request, string $patient_id): JsonResponse
    {
        Gate::authorize('create', ClinicalUpdate::class);

        /** @var Doctor $author */
        $author = $request->user();
        $rawIdempotencyKey = $request->header('Idempotency-Key');
        $idempotencyKey = is_string($rawIdempotencyKey) && trim($rawIdempotencyKey) !== ''
            ? trim($rawIdempotencyKey)
            : null;

        $result = $this->clinicalUpdateService->create(
            $author,
            $patient_id,
            $request->validated(),
            $idempotencyKey
        );

        $update = $result['update'];
        $replayed = $result['replayed'];

        if ($replayed) {
            return ApiResponse::success([
                'update' => new ClinicalUpdateResource($update),
            ], null, 200)->header('Idempotent-Replayed', 'true');
        }

        $this->auditService->record(
            event: 'clinical_update.created',
            actorDoctorId: $author->doctor_id,
            targetType: 'clinical_update',
            targetId: $update->update_id,
            metadata: [
                'patient_id' => $update->patient_id,
                'is_correction' => $update->corrects_update_id !== null,
                'is_urgent' => (bool) $update->is_urgent,
                'observations_count' => $update->observations->count(),
                'has_content' => $update->content !== null,
            ],
            ipAddress: $request->ip(),
        );

        if ($update->is_urgent) {
            $this->auditService->record(
                event: 'clinical_update.flagged_urgent',
                actorDoctorId: $author->doctor_id,
                targetType: 'clinical_update',
                targetId: $update->update_id,
                metadata: [
                    'patient_id' => $update->patient_id,
                    'is_correction' => $update->corrects_update_id !== null,
                    'observations_count' => $update->observations->count(),
                ],
                ipAddress: $request->ip(),
                level: 'warning',
            );

            $this->pushNotificationService->notifyUrgentClinicalUpdate($update, $author);
        }

        return ApiResponse::success([
            'update' => new ClinicalUpdateResource($update),
        ], 'Clinical update created successfully.', 201);
    }

    /**
     * List clinical updates for a patient.
     *
     * Ordered newest first (created_at DESC, update_id DESC) using cursor pagination.
     *
     * @response 200 {
     *   "success": true,
     *   "message": null,
     *   "data": [
     *     {
     *       "update_id": "01ARZ3NDEKTSV4RRFFQ69G5FAV",
     *       "patient_id": "PAT-10001",
     *       "content": "Patient vitals stable. Temperature 37.1 C.",
     *       "author": {
     *         "doctor_id": "DOC-10001",
     *         "full_name": "Dr. Sarah Connor",
     *         "is_deactivated": false
     *       },
     *       "corrects_update_id": null,
     *       "created_at": "2026-11-24T18:00:00Z",
     *       "corrections_count": 0
     *     }
     *   ],
     *   "meta": {
     *     "per_page": 20,
     *     "next_cursor": "eyJpZCI6IjAxQVJaM05ERUtUU1Y0UlJGRlE2OUc1RkFWIiwiX3BvaW50c1RvTmV4dEl0ZW1zIjp0cnVlfQ",
     *     "prev_cursor": null,
     *     "has_more": false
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
    public function index(ListClinicalUpdatesRequest $request, string $patient_id): JsonResponse
    {
        Gate::authorize('viewAny', ClinicalUpdate::class);

        $paginator = $this->clinicalUpdateService->paginateForPatient($patient_id, $request->validated());
        $hasObservationOnly = ClientCapabilities::containsObservationOnlyUpdate($paginator->items());

        if ($hasObservationOnly && ClientCapabilities::mustBlockObservationOnlyRead($request)) {
            return $this->clientUpgradeRequiredResponse();
        }

        Log::channel('audit')->info('clinical_updates.viewed', [
            'actor_doctor_id' => $request->user()?->doctor_id,
            'patient_id' => $patient_id,
            'count' => count($paginator->items()),
            'ip' => $request->ip(),
        ]);

        /** @var list<array<string, mixed>> $items */
        $items = ClinicalUpdateResource::collection($paginator->items())->resolve();

        $meta = [
            'per_page' => $paginator->perPage(),
            'next_cursor' => $paginator->nextCursor()?->encode(),
            'prev_cursor' => $paginator->previousCursor()?->encode(),
            'has_more' => $paginator->hasMorePages(),
        ];

        $response = ApiResponse::success($items, null, 200, $meta)
            ->header('Vary', 'X-Client-Capabilities');

        if ($hasObservationOnly) {
            $response->header('X-Contains-Observation-Only-Updates', 'true');
        }

        return $response;
    }

    /**
     * List recent clinical updates across all patients for shift handover.
     *
     * Ordered newest first (created_at DESC, update_id DESC) using cursor pagination.
     *
     * @response 200 {
     *   "success": true,
     *   "message": null,
     *   "data": [
     *     {
     *       "update_id": "01ARZ3NDEKTSV4RRFFQ69G5FAV",
     *       "patient_id": "PAT-10001",
     *       "patient": {
     *         "patient_id": "PAT-10001",
     *         "full_name": "Baby John Doe"
     *       },
     *       "content": "Patient vitals stable. Temperature 37.1 C.",
     *       "author": {
     *         "doctor_id": "DOC-10001",
     *         "full_name": "Dr. Sarah Connor",
     *         "is_deactivated": false
     *       },
     *       "corrects_update_id": null,
     *       "created_at": "2026-11-24T18:00:00Z",
     *       "corrections_count": 0
     *     }
     *   ],
     *   "meta": {
     *     "per_page": 20,
     *     "next_cursor": "eyJpZCI6IjAxQVJaM05ERUtUU1Y0UlJGRlE2OUc1RkFWIiwiX3BvaW50c1RvTmV4dEl0ZW1zIjp0cnVlfQ",
     *     "prev_cursor": null,
     *     "has_more": false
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
    public function recent(ListClinicalUpdatesRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', ClinicalUpdate::class);

        $paginator = $this->clinicalUpdateService->paginateRecent($request->validated());
        $hasObservationOnly = ClientCapabilities::containsObservationOnlyUpdate($paginator->items());

        if ($hasObservationOnly && ClientCapabilities::mustBlockObservationOnlyRead($request)) {
            return $this->clientUpgradeRequiredResponse();
        }

        Log::channel('audit')->info('clinical_updates.recent_viewed', [
            'actor_doctor_id' => $request->user()?->doctor_id,
            'count' => count($paginator->items()),
            'ip' => $request->ip(),
        ]);

        /** @var list<array<string, mixed>> $items */
        $items = RecentClinicalUpdateResource::collection($paginator->items())->resolve();

        $meta = [
            'per_page' => $paginator->perPage(),
            'next_cursor' => $paginator->nextCursor()?->encode(),
            'prev_cursor' => $paginator->previousCursor()?->encode(),
            'has_more' => $paginator->hasMorePages(),
        ];

        $response = ApiResponse::success($items, null, 200, $meta)
            ->header('Vary', 'X-Client-Capabilities');

        if ($hasObservationOnly) {
            $response->header('X-Contains-Observation-Only-Updates', 'true');
        }

        return $response;
    }

    /**
     * Get a single clinical update by update_id.
     *
     * @response 200 {
     *   "success": true,
     *   "message": null,
     *   "data": {
     *     "update": {
     *       "update_id": "01ARZ3NDEKTSV4RRFFQ69G5FAV",
     *       "patient_id": "PAT-10001",
     *       "content": "Patient vitals stable. Temperature 37.1 C.",
     *       "author": {
     *         "doctor_id": "DOC-10001",
     *         "full_name": "Dr. Sarah Connor",
     *         "is_deactivated": false
     *       },
     *       "corrects_update_id": null,
     *       "created_at": "2026-11-24T18:00:00Z",
     *       "corrections": []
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
    public function show(Request $request, string $update_id): JsonResponse
    {
        $update = $this->clinicalUpdateService->getUpdate($update_id);

        Gate::authorize('view', $update);

        $hasObservationOnly = ClientCapabilities::containsObservationOnlyUpdate([$update]);
        if ($hasObservationOnly && ClientCapabilities::mustBlockObservationOnlyRead($request)) {
            return $this->clientUpgradeRequiredResponse();
        }

        Log::channel('audit')->info('clinical_update.viewed', [
            'actor_doctor_id' => $request->user()?->doctor_id,
            'patient_id' => $update->patient_id,
            'update_id' => $update->update_id,
            'ip' => $request->ip(),
        ]);

        $response = ApiResponse::success([
            'update' => new ClinicalUpdateResource($update),
        ])->header('Vary', 'X-Client-Capabilities');

        if ($hasObservationOnly) {
            $response->header('X-Contains-Observation-Only-Updates', 'true');
        }

        return $response;
    }

    private function clientUpgradeRequiredResponse(): JsonResponse
    {
        return ApiResponse::error(
            'Your client version does not support observation-only clinical updates. Please upgrade your application to view this clinical record safely.',
            'client_upgrade_required',
            426
        )
            ->header('X-Required-Client-Capabilities', ClientCapabilities::OBSERVATION_ONLY_UPDATES)
            ->header('Vary', 'X-Client-Capabilities');
    }
}
