<?php

declare(strict_types=1);

namespace App\Support;

use Dedoc\Scramble\Support\Generator\Components;
use Dedoc\Scramble\Support\Generator\Header;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Tag;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\BooleanType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type;

class OpenApiDocumentEnricher
{
    public function __invoke(OpenApi $openApi): void
    {
        $openApi->info->description = implode("\n\n", [
            'REST API for the **Pediatric Handover System** — an immutable, append-only clinical handover platform for pediatric hospital departments.',
            '### Conventions',
            '- **Envelope:** Every response uses `{ "success": true, "message": string|null, "data": ..., "meta"?: {...} }` on success, and `{ "success": false, "message": string, "error": { "code": string, "details"?: {...} }, "errors"?: {...}, "meta"?: {...} }` on error.',
            '- **Authentication:** Stateless Laravel Sanctum Bearer tokens (`Authorization: Bearer <token>`, 24-hour TTL). Click **Authorize** and enter your Bearer token to test protected endpoints.',
            '- **Google Sign-In (Web & Mobile):** `POST /auth/google` and `POST /profile/link-google` verify Google OpenID Connect `id_token` JWTs directly (not Firebase Auth tokens). New Google users receive `422 doctor_id_required` with `meta: { email, name }` and resubmit with `doctor_id` to enter pending admin approval (`202`).',
            '- **Timestamps & Timezone:** All API timestamps are UTC ISO-8601 (`...Z`). Client-supplied timestamps (`observed_at`, `effective_at`, `admitted_at`) MUST include an explicit timezone offset (`Z` or `±HH:MM`); timezone-free values are rejected with `422`. Clients display timestamps in the hospital timezone (`Africa/Cairo`).',
            '- **Immutability & Observation-Only Updates:** Clinical updates, structured observations, status events, and audit logs are strictly append-only. Updates may include plain-text `content` (never render as HTML), structured `observations[]` (exact units, conservative pediatric ranges, max 2 decimal places), or observations alone (`content: null`). Mistakes are fixed by posting a correction (`corrects_update_id`, allowed only for the original author or an admin, and never on another correction).',
            '- **Client Capability Negotiation:** Clients capable of rendering observation-only updates (`content: null` + `observations[]`) should send `X-Client-Capabilities: observation-only-updates`. Legacy text-only clients (`X-Client-Schema-Version: 1`, or any client without the capability when `HOSPITAL_REQUIRE_OBSERVATION_CAPABILITY=true`) receive `426 client_upgrade_required` on endpoints containing observation-only records instead of fabricated text or omitted vitals.',
            '- **Observability & Rate Limits:** Every response includes `X-Request-Id`. Rate-limited responses (`429 too_many_requests`) include `Retry-After`, `X-RateLimit-Limit`, and `X-RateLimit-Remaining`.',
        ]);

        $openApi->tags = [
            new Tag('Authentication', 'Registration, email/password login, Google Sign-In, password reset, and token lifecycle.'),
            new Tag('Profile', 'Authenticated doctor account info, password changes, and explicit Google account linking.'),
            new Tag('Devices', 'Firebase Cloud Messaging (FCM) device token registration for Android, iOS, and Web push notifications.'),
            new Tag('Patients', 'Read-only patient listing and details for active doctors.'),
            new Tag('Clinical Updates', 'Append-only patient handover timeline, cross-patient shift feed, idempotent submission, and corrections.'),
            new Tag('Doctors Directory', 'Minimal approved/deactivated doctor directory for clinical author filters.'),
            new Tag('Admin — Doctors', 'Administrator approval, deactivation, restoration, and inspection of doctor accounts.'),
            new Tag('Admin — Patients', 'Administrator patient record creation, updates (patient_id immutable), and safe deletion.'),
            new Tag('Admin — Audit Logs', 'Administrator read-only review and CSV export of minimized, immutable audit records.'),
            new Tag('Admin — Shifts', 'Administrator-only doctor shift calendar, coverage gap analysis, and scheduling.'),
        ];

        $this->registerComponentSchemas($openApi->components);

        foreach ($openApi->paths as $path) {
            foreach ($path->operations as $operation) {
                $this->enrichOperation($path->path, $operation, $openApi->components);
            }
        }
    }

    private function registerComponentSchemas(Components $components): void
    {
        $components->addSchema('DoctorResource', Schema::fromType($this->doctorResourceType()));
        $components->addSchema('DeviceTokenResource', Schema::fromType($this->deviceTokenResourceType()));
        $components->addSchema('AdminDoctorResource', Schema::fromType($this->adminDoctorResourceType()));
        $components->addSchema('DoctorDirectoryResource', Schema::fromType($this->doctorDirectoryResourceType()));
        $components->addSchema('PatientResource', Schema::fromType($this->patientResourceType($components)));
        $components->addSchema('PatientResponsibleDoctor', Schema::fromType($this->patientResponsibleDoctorType()));
        $components->addSchema('PatientLatestWeight', Schema::fromType($this->patientLatestWeightType()));
        $components->addSchema('PatientClinicalProfileEventResource', Schema::fromType($this->patientClinicalProfileEventResourceType($components)));
        $components->addSchema('PatientClinicalProfileHistoryMeta', Schema::fromType($this->patientClinicalProfileHistoryMetaType()));
        $components->addSchema('PatientStatusEventResource', Schema::fromType($this->patientStatusEventResourceType($components)));
        $components->addSchema('PatientStatusHistoryMeta', Schema::fromType($this->patientStatusHistoryMetaType()));
        $components->addSchema('PatientSummary', Schema::fromType($this->patientSummaryType()));
        $components->addSchema('ClinicalUpdateAuthor', Schema::fromType($this->clinicalUpdateAuthorType()));
        $components->addSchema('ClinicalObservationResource', Schema::fromType($this->clinicalObservationResourceType()));
        $components->addSchema('ClinicalUpdateCorrectionSummary', Schema::fromType($this->clinicalUpdateCorrectionSummaryType($components)));
        $components->addSchema('ClinicalUpdateResource', Schema::fromType($this->clinicalUpdateResourceType($components)));
        $components->addSchema('RecentClinicalUpdateResource', Schema::fromType($this->recentClinicalUpdateResourceType($components)));
        $components->addSchema('AuditLogResource', Schema::fromType($this->auditLogResourceType()));
        $components->addSchema('DoctorShiftResource', Schema::fromType($this->doctorShiftResourceType()));
        $components->addSchema('CoverageGapResource', Schema::fromType($this->coverageGapResourceType()));
        $components->addSchema('PageMeta', Schema::fromType($this->pageMetaType()));
        $components->addSchema('CursorMeta', Schema::fromType($this->cursorMetaType()));
        $components->addSchema('ErrorEnvelope', Schema::fromType($this->errorEnvelopeType()));
    }

    private function enrichOperation(string $path, Operation $operation, Components $components): void
    {
        $key = strtoupper($operation->method) . ' /' . ltrim($path, '/');

        switch ($key) {
            case 'POST /auth/register':
                $operation->tags = ['Authentication'];
                $this->replaceResponses($operation, [
                    $this->successResponse(202, 'Registration submitted and pending administrator approval.', $this->objectOf([
                        'doctor' => $this->ref('DoctorResource', $components),
                    ])),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including duplicate `doctor_id` or `email`.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /auth/login':
                $operation->tags = ['Authentication'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Logged in successfully.', $this->objectOf([
                        'token' => (new StringType())->setDescription('Sanctum personal access Bearer token.'),
                        'token_type' => (new StringType())->example('Bearer'),
                        'doctor' => $this->ref('DoctorResource', $components),
                    ])),
                    $this->errorResponse(401, 'Invalid credentials (`invalid_credentials`) or deactivated account (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Account is pending administrator approval (`account_pending_approval`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /auth/google':
                $operation->tags = ['Authentication'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Logged in successfully with Google (existing approved account).', $this->objectOf([
                        'token' => (new StringType())->setDescription('Sanctum personal access Bearer token.'),
                        'token_type' => (new StringType())->example('Bearer'),
                        'doctor' => $this->ref('DoctorResource', $components),
                    ])),
                    $this->successResponse(202, 'New Google registration submitted and pending administrator approval.', $this->objectOf([
                        'doctor' => $this->ref('DoctorResource', $components),
                    ])),
                    $this->errorResponse(401, 'Invalid/expired Google ID token (`invalid_token`) or deactivated account (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Account is pending administrator approval (`account_pending_approval`).', $components),
                    $this->errorResponse(409, 'Email belongs to an existing password account (`account_exists_link_required`) or another Google account (`conflict`).', $components),
                    $this->errorResponse(422, 'Missing Hospital Doctor ID for first-time registration (`doctor_id_required` with `meta: { email, name }`), unverified email (`unverified_email`), or validation failed (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                    $this->errorResponse(503, 'Google JWKS verification service temporarily unavailable (`service_unavailable`).', $components),
                ]);
                break;

            case 'POST /auth/forgot-password':
                $operation->tags = ['Authentication'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Generic confirmation message (never reveals whether the account exists).', null),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /auth/reset-password':
                $operation->tags = ['Authentication'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Password reset successfully; all active tokens revoked.', null),
                    $this->errorResponse(422, 'Invalid/expired/locked 6-digit code or password validation failed (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /auth/logout':
                $operation->tags = ['Authentication'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Current Bearer token revoked.', null),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Pending approval (`account_pending_approval`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /auth/logout-all':
                $operation->tags = ['Authentication'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'All active Bearer tokens for this doctor revoked.', null),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Pending approval (`account_pending_approval`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /auth/me':
                $operation->tags = ['Authentication'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Authenticated doctor profile.', $this->objectOf([
                        'doctor' => $this->ref('DoctorResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated or deactivated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Pending approval (`account_pending_approval`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'PATCH /profile':
                $operation->tags = ['Profile'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Profile updated. If email changed, all other device tokens are revoked.', $this->objectOf([
                        'doctor' => $this->ref('DoctorResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Email change blocked for Google-linked accounts (`email_change_not_allowed`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including missing/invalid `current_password` when changing email.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /profile/link-google':
                $operation->tags = ['Profile'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Google account linked; email is now locked and other device tokens are revoked.', $this->objectOf([
                        'doctor' => $this->ref('DoctorResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`) or invalid Google ID token (`invalid_token`).', $components),
                    $this->errorResponse(409, 'Account already linked to Google or Google account belongs to another doctor (`conflict`).', $components),
                    $this->errorResponse(422, 'Wrong `current_password`, unverified Google email, or Google email mismatch (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                    $this->errorResponse(503, 'Google JWKS service temporarily unavailable (`service_unavailable`).', $components),
                ]);
                break;

            case 'PUT /profile/password':
                $operation->tags = ['Profile'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Password changed. Current session remains active; all other tokens are revoked.', null),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Password change blocked for Google-only accounts (`password_change_not_allowed`).', $components),
                    $this->errorResponse(422, 'Wrong `current_password`, reused password, or password policy violation (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /devices/tokens':
                $operation->tags = ['Devices'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Registered push notification devices for the authenticated doctor.', $this->objectOf([
                        'devices' => (new ArrayType())->setItems($this->ref('DeviceTokenResource', $components)),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Pending approval (`account_pending_approval`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /devices/tokens':
                $operation->tags = ['Devices'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'FCM device token registered or refreshed for push notifications.', $this->objectOf([
                        'device' => $this->ref('DeviceTokenResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Pending approval (`account_pending_approval`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including unsupported platform or short token.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'DELETE /devices/tokens':
                $operation->tags = ['Devices'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'FCM device token unregistered from push notifications.', null),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Pending approval (`account_pending_approval`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /patients':
                $operation->tags = ['Patients'];
                $this->replaceResponses($operation, [
                    $this->successResponse(
                        200,
                        'Paginated list of patients.',
                        (new ArrayType())->setItems($this->ref('PatientResource', $components)),
                        $this->ref('PageMeta', $components)
                    ),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(422, 'Invalid filter or pagination parameters (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /patients':
                $operation->tags = ['Patients'];
                $this->replaceResponses($operation, [
                    $this->successResponse(201, 'Patient record created by an active approved doctor or administrator.', $this->objectOf([
                        'patient' => $this->ref('PatientResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Pending approval (`account_pending_approval`) or unauthorized (`forbidden`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including duplicate `patient_id`.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /patients/{patient_id}':
                $operation->tags = ['Patients'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Patient record details.', $this->objectOf([
                        'patient' => $this->ref('PatientResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(404, 'Patient not found (`not_found`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /patients/{patient_id}/status':
                $operation->tags = ['Patients'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Admission status transition recorded and append-only event created.', $this->objectOf([
                        'patient' => $this->ref('PatientResource', $components),
                        'event' => $this->ref('PatientStatusEventResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(404, 'Patient not found (`not_found`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including missing `transfer_destination` for `transferred`.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /patients/{patient_id}/status-history':
                $operation->tags = ['Patients'];
                $this->replaceResponses($operation, [
                    $this->successResponse(
                        200,
                        'Chronological append-only admission status transition history recorded since admission-status tracking began (newest first). An empty list does not indicate that no earlier admissions or transfers occurred.',
                        (new ArrayType())->setItems($this->ref('PatientStatusEventResource', $components)),
                        $this->ref('PatientStatusHistoryMeta', $components)
                    ),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(404, 'Patient not found (`not_found`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'PATCH /patients/{patient_id}/clinical-profile':
                $operation->tags = ['Patients'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Patient clinical profile fields updated (demographics remain admin-only). Requires `last_event_id` for optimistic concurrency control.', $this->objectOf([
                        'patient' => $this->ref('PatientResource', $components),
                        'event' => $this->ref('PatientClinicalProfileEventResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Pending approval (`account_pending_approval`) or unauthorized (`forbidden`).', $components),
                    $this->errorResponse(404, 'Patient not found (`not_found`).', $components),
                    $this->errorResponse(409, 'Stale `last_event_id` — another clinician updated the clinical profile (`clinical_profile_conflict`, with `meta.current_last_event_id`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including missing `last_event_id`, prohibited demographic fields, duplicate `file_number`, inactive `responsible_doctor_id`, or allergy status/list mismatch (explicit `allergies: []` required when leaving `has_allergies`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /patients/{patient_id}/clinical-profile-history':
                $operation->tags = ['Patients'];
                $this->replaceResponses($operation, [
                    $this->successResponse(
                        200,
                        'Chronological append-only clinical profile change history (newest first) with exact old and new field values.',
                        (new ArrayType())->setItems($this->ref('PatientClinicalProfileEventResource', $components)),
                        $this->ref('PatientClinicalProfileHistoryMeta', $components)
                    ),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(404, 'Patient not found (`not_found`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /doctors/directory':
                $operation->tags = ['Doctors Directory'];
                $this->replaceResponses($operation, [
                    $this->successResponse(
                        200,
                        'Minimal directory of approved and deactivated doctors (pending accounts excluded; pass `active_only=true` to exclude deactivated doctors; no email, phone, or admin fields).',
                        (new ArrayType())->setItems($this->ref('DoctorDirectoryResource', $components)),
                        $this->ref('PageMeta', $components)
                    ),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(422, 'Invalid search or pagination parameters (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /patients/{patient_id}/updates':
                $operation->tags = ['Clinical Updates'];
                $this->ensureHeaderParameter(
                    $operation,
                    'Idempotency-Key',
                    'Optional client-generated idempotency key (8–64 chars matching `^[A-Za-z0-9_-]{8,64}$`). Reusing the same key with the same payload replays the original update with `200` and `Idempotent-Replayed: true`; reusing it with a different payload returns `409 idempotency_key_conflict`.',
                    false,
                    '550e8400-e29b-41d4-a716-446655440000'
                );

                $replayResponse = $this->successResponse(
                    200,
                    'Idempotent replay of an already created clinical update.',
                    $this->objectOf([
                        'update' => $this->ref('ClinicalUpdateResource', $components),
                    ])
                );
                $replayResponse->addHeader(
                    'Idempotent-Replayed',
                    (new Header(
                        description: 'Present and set to `true` when this response replayed a previous idempotent creation.',
                        schema: Schema::fromType((new StringType())->example('true')),
                    ))
                );

                $this->replaceResponses($operation, [
                    $this->successResponse(201, 'Clinical update created.', $this->objectOf([
                        'update' => $this->ref('ClinicalUpdateResource', $components),
                    ])),
                    $replayResponse,
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Unauthorized correction attempt — only the original author or an admin may correct an update (`forbidden`).', $components),
                    $this->errorResponse(404, 'Patient not found (`not_found`).', $components),
                    $this->errorResponse(409, 'Idempotency key reused with a different payload (`idempotency_key_conflict`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including invalid `Idempotency-Key` format or attempting to correct a correction.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /patients/{patient_id}/updates':
                $operation->tags = ['Clinical Updates'];
                $this->ensureClientCapabilityHeader($operation);
                $this->replaceResponses($operation, [
                    $this->successResponse(
                        200,
                        'Cursor-paginated clinical updates for a patient (newest first). Observation-only updates return `content: null` alongside `observations[]`.',
                        (new ArrayType())->setItems($this->ref('ClinicalUpdateResource', $components)),
                        $this->ref('CursorMeta', $components)
                    ),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(404, 'Patient not found (`not_found`).', $components),
                    $this->errorResponse(422, 'Invalid query parameters (`validation_failed`), including cursor > 512 chars or invalid `since`.', $components),
                    $this->errorResponse(426, 'Client does not support observation-only clinical updates (`client_upgrade_required`). Send `X-Client-Capabilities: observation-only-updates` after updating the client.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /updates/recent':
                $operation->tags = ['Clinical Updates'];
                $this->ensureClientCapabilityHeader($operation);
                $this->replaceResponses($operation, [
                    $this->successResponse(
                        200,
                        'Cursor-paginated cross-patient clinical updates feed for shift handover (newest first). Observation-only updates return `content: null` alongside `observations[]`.',
                        (new ArrayType())->setItems($this->ref('RecentClinicalUpdateResource', $components)),
                        $this->ref('CursorMeta', $components)
                    ),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(422, 'Invalid query parameters (`validation_failed`).', $components),
                    $this->errorResponse(426, 'Client does not support observation-only clinical updates (`client_upgrade_required`). Send `X-Client-Capabilities: observation-only-updates` after updating the client.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /updates/{update_id}':
                $operation->tags = ['Clinical Updates'];
                $this->ensureClientCapabilityHeader($operation);
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Single clinical update with its ordered `corrections[]` array (each correction includes nullable `content`, `is_urgent`, `urgency_reason`, and `observations[]`).', $this->objectOf([
                        'update' => $this->ref('ClinicalUpdateResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(404, 'Clinical update not found (`not_found`).', $components),
                    $this->errorResponse(426, 'Client does not support observation-only clinical updates (`client_upgrade_required`). Send `X-Client-Capabilities: observation-only-updates` after updating the client.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /admin/doctors':
                $operation->tags = ['Admin — Doctors'];
                $this->replaceResponses($operation, [
                    $this->successResponse(
                        200,
                        'Paginated doctor accounts filtered by status (`active|pending|deactivated|all`).',
                        (new ArrayType())->setItems($this->ref('AdminDoctorResource', $components)),
                        $this->ref('PageMeta', $components)
                    ),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(422, 'Invalid filter parameters (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /admin/doctors/{doctor_id}':
                $operation->tags = ['Admin — Doctors'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Doctor account details including clinical update count.', $this->objectOf([
                        'doctor' => $this->ref('AdminDoctorResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(404, 'Doctor not found (`not_found`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'DELETE /admin/doctors/{doctor_id}':
                $operation->tags = ['Admin — Doctors'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Doctor deactivated (soft-deleted) and all active tokens revoked. Clinical updates remain permanently intact.', null),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`) or attempted self-deactivation (`cannot_deactivate_self`).', $components),
                    $this->errorResponse(404, 'Doctor not found (`not_found`).', $components),
                    $this->errorResponse(409, 'Doctor already deactivated (`doctor_already_deactivated`) or cannot deactivate the last remaining active administrator (`conflict`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /admin/doctors/{doctor_id}/restore':
                $operation->tags = ['Admin — Doctors'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Deactivated doctor account restored.', $this->objectOf([
                        'doctor' => $this->ref('AdminDoctorResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(404, 'Doctor not found (`not_found`).', $components),
                    $this->errorResponse(409, 'Doctor is not deactivated (`doctor_not_deactivated`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /admin/doctors/{doctor_id}/approve':
                $operation->tags = ['Admin — Doctors'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Pending doctor account approved.', $this->objectOf([
                        'doctor' => $this->ref('AdminDoctorResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(404, 'Doctor not found (`not_found`).', $components),
                    $this->errorResponse(409, 'Doctor is already approved (`doctor_already_approved`) or deactivated (`doctor_is_deactivated`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /admin/patients':
                $operation->tags = ['Admin — Patients'];
                $this->replaceResponses($operation, [
                    $this->successResponse(201, 'Patient record created.', $this->objectOf([
                        'patient' => $this->ref('PatientResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including duplicate `patient_id`.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'PUT /admin/patients/{patient_id}':
                $operation->tags = ['Admin — Patients'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Patient record updated (`patient_id` is immutable and must not be sent).', $this->objectOf([
                        'patient' => $this->ref('PatientResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(404, 'Patient not found (`not_found`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including prohibited `patient_id` in body.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'DELETE /admin/patients/{patient_id}':
                $operation->tags = ['Admin — Patients'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Patient record deleted (only permitted when no clinical updates or status events exist).', null),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(404, 'Patient not found (`not_found`).', $components),
                    $this->errorResponse(409, 'Patient has existing clinical updates or status history and cannot be deleted (`patient_has_clinical_updates`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /admin/audit-logs':
                $operation->tags = ['Admin — Audit Logs'];
                $this->replaceResponses($operation, [
                    $this->successResponse(
                        200,
                        'Paginated minimized audit trail records (newest first). Never includes clinical text, patient names, or secrets.',
                        (new ArrayType())->setItems($this->ref('AuditLogResource', $components)),
                        $this->ref('PageMeta', $components)
                    ),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(422, 'Invalid filter parameters (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /admin/audit-logs/export':
                $operation->tags = ['Admin — Audit Logs'];
                $csvResponse = Response::make(200)
                    ->setDescription('Formula-injection-safe CSV export of filtered minimized audit records. Logs a single `admin.audit.exported` entry.')
                    ->setContent('text/csv', Schema::fromType(new StringType()));
                $this->replaceResponses($operation, [
                    $csvResponse,
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(422, 'Invalid filter parameters (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /admin/shifts':
                $operation->tags = ['Admin — Shifts'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Shifts overlapping `[from, to)` along with 24-hour coverage gaps and shift presets.', $this->objectOf([
                        'shifts' => (new ArrayType())->setItems($this->ref('DoctorShiftResource', $components)),
                        'coverage_gaps' => (new ArrayType())->setItems($this->ref('CoverageGapResource', $components)),
                        'range' => $this->objectOf([
                            'from' => (new StringType())->format('date-time'),
                            'to' => (new StringType())->format('date-time'),
                            'timezone' => (new StringType())->example('Africa/Cairo'),
                        ]),
                        'presets' => new ObjectType(),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(422, 'Invalid or overly wide date range (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /admin/shifts':
                $operation->tags = ['Admin — Shifts'];
                $this->replaceResponses($operation, [
                    $this->successResponse(201, 'Shift created successfully.', $this->objectOf([
                        'shift' => $this->ref('DoctorShiftResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(409, 'Shift overlaps an existing shift for this doctor (`shift_overlap`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including ineligible doctor, invalid duration (>24h), or missing timezone offset.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'PATCH /admin/shifts/{shift_id}':
                $operation->tags = ['Admin — Shifts'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Shift updated successfully.', $this->objectOf([
                        'shift' => $this->ref('DoctorShiftResource', $components),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(404, 'Shift not found (`not_found`).', $components),
                    $this->errorResponse(409, 'Updated shift overlaps an existing shift for the doctor (`shift_overlap`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'DELETE /admin/shifts/{shift_id}':
                $operation->tags = ['Admin — Shifts'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Shift deleted successfully (`scope=single` default, or `scope=following` to delete unstarted shifts in the series while preserving already-started shifts as history).', $this->objectOf([
                        'deleted_count' => (new IntegerType())->example(1),
                        'kept_started_count' => (new IntegerType())->example(0),
                        'scope' => (new StringType())->enum(['single', 'following'])->example('single'),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(404, 'Shift not found (`not_found`).', $components),
                    $this->errorResponse(422, 'Invalid delete scope (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /admin/shifts/on-now':
                $operation->tags = ['Admin — Shifts'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Doctors currently on shift right now (excludes deactivated doctors even if an in-progress historical shift exists).', $this->objectOf([
                        'as_of' => (new StringType())->format('date-time'),
                        'timezone' => (new StringType())->example('Africa/Cairo'),
                        'on_now' => (new ArrayType())->setItems($this->ref('DoctorShiftResource', $components)),
                        'count' => (new IntegerType())->example(2),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /admin/shifts/repeat':
                $operation->tags = ['Admin — Shifts'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Dry-run preview of repeating weekly shifts (max 26 weeks) and any detected conflicts.', $this->objectOf([
                        'dry_run' => (new BooleanType())->example(true),
                        'occurrences_count' => (new IntegerType())->example(4),
                        'candidates' => (new ArrayType())->setItems(new ObjectType()),
                        'conflicts' => (new ArrayType())->setItems(new ObjectType()),
                    ])),
                    $this->successResponse(201, 'All repeating weekly shifts created atomically under a shared `series_id`.', $this->objectOf([
                        'dry_run' => (new BooleanType())->example(false),
                        'series_id' => (new StringType())->example('01JFN5X0Q2M8T7R4V9W1Y3Z5AB'),
                        'occurrences_count' => (new IntegerType())->example(4),
                        'shifts' => (new ArrayType())->setItems($this->ref('DoctorShiftResource', $components)),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(409, 'One or more occurrences overlap existing shifts (`shift_overlap`); nothing saved.', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including >26-week span or ineligible doctor.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /admin/shifts/copy-week':
                $operation->tags = ['Admin — Shifts'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Dry-run preview of copying a 7-day source week to a target week, with any conflicts.', $this->objectOf([
                        'dry_run' => (new BooleanType())->example(true),
                        'source_week_start' => (new StringType())->example('2026-12-14'),
                        'target_week_start' => (new StringType())->example('2026-12-21'),
                        'copied_count' => (new IntegerType())->example(7),
                        'skipped_inactive_count' => (new IntegerType())->example(0),
                        'candidates' => (new ArrayType())->setItems(new ObjectType()),
                        'conflicts' => (new ArrayType())->setItems(new ObjectType()),
                    ])),
                    $this->successResponse(201, 'Week copied atomically (all-or-nothing).', $this->objectOf([
                        'dry_run' => (new BooleanType())->example(false),
                        'source_week_start' => (new StringType())->example('2026-12-14'),
                        'target_week_start' => (new StringType())->example('2026-12-21'),
                        'copied_count' => (new IntegerType())->example(7),
                        'skipped_inactive_count' => (new IntegerType())->example(0),
                        'shifts' => (new ArrayType())->setItems($this->ref('DoctorShiftResource', $components)),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(409, 'One or more copied shifts overlap existing shifts (`shift_overlap`); nothing saved.', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including empty source week or same target week.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'POST /admin/shifts/swap':
                $operation->tags = ['Admin — Shifts'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Doctors of both shifts swapped atomically in one locked transaction.', $this->objectOf([
                        'shifts' => (new ArrayType())->setItems($this->ref('DoctorShiftResource', $components)),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(404, 'One or both shifts not found (`not_found`).', $components),
                    $this->errorResponse(409, 'Swapping would create an overlapping shift (`shift_overlap`).', $components),
                    $this->errorResponse(422, 'Validation failed (`validation_failed`), including same doctor or ineligible doctor.', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /admin/shifts/reports/monthly':
                $operation->tags = ['Admin — Shifts'];
                $this->replaceResponses($operation, [
                    $this->successResponse(200, 'Monthly scheduled hours report per doctor (not attendance). Splits shifts crossing month boundaries in hospital timezone and credits deactivated doctors only up to deactivation time.', $this->objectOf([
                        'month' => (new StringType())->example('2026-12'),
                        'timezone' => (new StringType())->example('Africa/Cairo'),
                        'hours_basis' => (new StringType())->example('scheduled_hours_not_attendance'),
                        'note' => new StringType(),
                        'range' => $this->objectOf([
                            'from' => (new StringType())->format('date-time'),
                            'to' => (new StringType())->format('date-time'),
                        ]),
                        'totals' => $this->objectOf([
                            'doctors_count' => (new IntegerType())->example(3),
                            'shifts_count' => (new IntegerType())->example(24),
                            'scheduled_minutes' => (new IntegerType())->example(11520),
                            'scheduled_hours' => new StringType(),
                        ]),
                        'doctors' => (new ArrayType())->setItems(new ObjectType()),
                    ])),
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(422, 'Invalid month parameter (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;

            case 'GET /admin/shifts/reports/monthly/export':
                $operation->tags = ['Admin — Shifts'];
                $csvResponse = Response::make(200)
                    ->setDescription('Formula-injection-safe CSV export of monthly scheduled hours per doctor (not attendance). Records an `admin.shift.monthly_report_exported` audit entry.')
                    ->setContent('text/csv', Schema::fromType(new StringType()));
                $this->replaceResponses($operation, [
                    $csvResponse,
                    $this->errorResponse(401, 'Unauthenticated (`unauthenticated`).', $components),
                    $this->errorResponse(403, 'Administrator access required (`forbidden`).', $components),
                    $this->errorResponse(422, 'Invalid month parameter (`validation_failed`).', $components),
                    $this->rateLimitResponse($components),
                ]);
                break;
        }
    }

    /**
     * @param  list<Response>  $responses
     */
    private function replaceResponses(Operation $operation, array $responses): void
    {
        foreach ($responses as $response) {
            $response->addHeader(
                'X-Request-Id',
                new Header(
                    description: 'Unique UUID correlation identifier for this request.',
                    schema: Schema::fromType((new StringType())->format('uuid')),
                )
            );
        }

        $operation->responses = $responses;
    }

    private function ensureHeaderParameter(
        Operation $operation,
        string $name,
        string $description,
        bool $required,
        string $example
    ): void {
        foreach ($operation->parameters as $param) {
            if ($param instanceof Parameter && strcasecmp($param->name, $name) === 0 && $param->in === 'header') {
                return;
            }
        }

        $param = Parameter::make($name, 'header')
            ->required($required)
            ->description($description)
            ->setSchema(Schema::fromType((new StringType())->pattern('^[A-Za-z0-9_-]{8,64}$')))
            ->example($example);

        $operation->parameters[] = $param;
    }

    private function ensureClientCapabilityHeader(Operation $operation): void
    {
        foreach ($operation->parameters as $param) {
            if ($param instanceof Parameter && strcasecmp($param->name, 'X-Client-Capabilities') === 0 && $param->in === 'header') {
                return;
            }
        }

        $param = Parameter::make('X-Client-Capabilities', 'header')
            ->required(false)
            ->description('Comma-separated client capability tokens. Send `observation-only-updates` to declare support for clinical updates with `content: null` and `observations[]`.')
            ->setSchema(Schema::fromType(new StringType()))
            ->example('observation-only-updates');

        $operation->parameters[] = $param;
    }

    private function successResponse(int $status, string $description, ?Type $dataType, ?Type $metaType = null): Response
    {
        $envelope = (new ObjectType())
            ->addProperty('success', (new BooleanType())->example(true))
            ->addProperty('message', (new StringType())->nullable(true))
            ->addProperty('data', $dataType ?? (new ObjectType())->nullable(true))
            ->setRequired(['success', 'message', 'data']);

        if ($metaType !== null) {
            $envelope->addProperty('meta', $metaType);
            $envelope->addRequired(['meta']);
        }

        return Response::make($status)
            ->setDescription($description)
            ->setContent('application/json', Schema::fromType($envelope));
    }

    private function errorResponse(int $status, string $description, Components $components): Response
    {
        return Response::make($status)
            ->setDescription($description)
            ->setContent('application/json', Schema::fromType($this->ref('ErrorEnvelope', $components)));
    }

    private function rateLimitResponse(Components $components): Response
    {
        return $this->errorResponse(429, 'Too many requests (`too_many_requests`). Wait `Retry-After` seconds before retrying.', $components)
            ->addHeader(
                'Retry-After',
                new Header(
                    description: 'Seconds until the client may retry.',
                    schema: Schema::fromType((new IntegerType())->example(60)),
                )
            )
            ->addHeader(
                'X-RateLimit-Limit',
                new Header(
                    description: 'Maximum requests allowed in the current rate-limit window.',
                    schema: Schema::fromType((new IntegerType())->example(60)),
                )
            )
            ->addHeader(
                'X-RateLimit-Remaining',
                new Header(
                    description: 'Remaining requests allowed in the current window (0 when throttled).',
                    schema: Schema::fromType((new IntegerType())->example(0)),
                )
            );
    }

    /**
     * @param  array<string, Type>  $properties
     */
    private function objectOf(array $properties): ObjectType
    {
        $object = new ObjectType();
        foreach ($properties as $name => $type) {
            $object->addProperty($name, $type);
        }
        $object->setRequired(array_keys($properties));

        return $object;
    }

    private function ref(string $schemaName, Components $components): Reference
    {
        return new Reference('schemas', $schemaName, $components);
    }

    private function doctorResourceType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('doctor_id', (new StringType())->example('DOC-10001'))
            ->addProperty('full_name', (new StringType())->example('Dr. Nadia Hassan'))
            ->addProperty('email', (new StringType())->format('email')->example('nadia@hospital.local'))
            ->addProperty('phone_number', (new StringType())->nullable(true)->example('+201012345678'))
            ->addProperty('is_admin', (new BooleanType())->example(false))
            ->addProperty('is_approved', (new BooleanType())->example(true))
            ->addProperty('is_google_linked', (new BooleanType())->example(false))
            ->addProperty('has_password', (new BooleanType())->example(true)->setDescription('Indicates whether the account has a password set (false for Google-only accounts).'))
            ->addProperty('approved_at', (new StringType())->format('date-time')->nullable(true)->example('2026-11-20T18:00:00Z'))
            ->addProperty('last_login_at', (new StringType())->format('date-time')->nullable(true)->example('2026-12-15T10:00:00Z'))
            ->addProperty('created_at', (new StringType())->format('date-time')->example('2026-11-20T17:30:00Z'))
            ->addProperty('updated_at', (new StringType())->format('date-time')->example('2026-12-15T10:00:00Z'))
            ->setRequired([
                'doctor_id', 'full_name', 'email', 'phone_number',
                'is_admin', 'is_approved', 'is_google_linked', 'has_password',
                'approved_at', 'last_login_at', 'created_at', 'updated_at',
            ]);
    }

    private function adminDoctorResourceType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('doctor_id', (new StringType())->example('DOC-10001'))
            ->addProperty('full_name', (new StringType())->example('Dr. Nadia Hassan'))
            ->addProperty('email', (new StringType())->format('email')->example('nadia@hospital.local'))
            ->addProperty('phone_number', (new StringType())->nullable(true)->example('+201012345678'))
            ->addProperty('is_admin', (new BooleanType())->example(false))
            ->addProperty('status', (new StringType())->enum(['active', 'pending', 'deactivated'])->example('active'))
            ->addProperty('has_password', (new BooleanType())->example(true))
            ->addProperty('has_google', (new BooleanType())->example(false))
            ->addProperty('approved_at', (new StringType())->format('date-time')->nullable(true)->example('2026-11-20T18:00:00Z'))
            ->addProperty('last_login_at', (new StringType())->format('date-time')->nullable(true)->example('2026-12-15T10:00:00Z'))
            ->addProperty('created_at', (new StringType())->format('date-time')->example('2026-11-20T17:30:00Z'))
            ->addProperty('updated_at', (new StringType())->format('date-time')->example('2026-12-15T10:00:00Z'))
            ->addProperty('deleted_at', (new StringType())->format('date-time')->nullable(true))
            ->addProperty('clinical_updates_count', (new IntegerType())->example(12))
            ->setRequired([
                'doctor_id', 'full_name', 'email', 'phone_number', 'is_admin', 'status',
                'has_password', 'has_google', 'approved_at', 'last_login_at',
                'created_at', 'updated_at', 'deleted_at', 'clinical_updates_count',
            ]);
    }

    private function doctorDirectoryResourceType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('doctor_id', (new StringType())->example('DOC-10001'))
            ->addProperty('full_name', (new StringType())->example('Dr. Nadia Hassan'))
            ->addProperty('is_deactivated', (new BooleanType())->example(false))
            ->setRequired(['doctor_id', 'full_name', 'is_deactivated']);
    }

    private function patientResourceType(Components $components): ObjectType
    {
        return (new ObjectType())
            ->addProperty('patient_id', (new StringType())->example('PAT-10001'))
            ->addProperty('full_name', (new StringType())->example('Baby Adam Kareem'))
            ->addProperty('date_of_birth', (new StringType())->format('date')->example('2025-09-14'))
            ->addProperty('gender', (new StringType())->enum(['male', 'female'])->example('male'))
            ->addProperty('status', (new StringType())->enum(['admitted', 'transferred', 'discharged'])->example('admitted'))
            ->addProperty('admitted_at', (new StringType())->format('date-time')->nullable(true)->setDescription('UTC ISO-8601 admission timestamp. When `status_changed_at` is null and `admitted_at` equals `created_at`, this is an approximate registration-date proxy rather than a verified clinical admission time.'))
            ->addProperty('status_changed_at', (new StringType())->format('date-time')->nullable(true))
            ->addProperty('transfer_destination', (new StringType())->nullable(true)->example('PICU Ward B'))
            ->addProperty('status_note', (new StringType())->nullable(true))
            ->addProperty('file_number', (new StringType())->nullable(true)->example('FILE-2026-0042'))
            ->addProperty('bed_number', (new StringType())->nullable(true)->example('PICU-B4'))
            ->addProperty('main_diagnosis', (new StringType())->nullable(true)->example('Acute bronchiolitis'))
            ->addProperty('associated_diagnoses', (new ArrayType())->setItems(new StringType()))
            ->addProperty('allergy_status', (new StringType())->enum(['unknown', 'none_known', 'has_allergies'])->example('unknown'))
            ->addProperty('allergies', (new ArrayType())->setItems(new StringType()))
            ->addProperty('responsible_doctor_id', (new StringType())->nullable(true)->example('DOC-10001'))
            ->addProperty('responsible_doctor', $this->ref('PatientResponsibleDoctor', $components)->nullable(true))
            ->addProperty('latest_weight', $this->ref('PatientLatestWeight', $components)->nullable(true))
            ->addProperty('clinical_profile_last_event_id', (new StringType())->nullable(true)->example('01JFN5X0Q2M8T7R4V9W1Y3Z5AB')->setDescription('Latest ULID event_id from clinical profile history (or null if none). Pass as `last_event_id` in `PATCH /patients/{patient_id}/clinical-profile`.'))
            ->addProperty('created_at', (new StringType())->format('date-time')->example('2026-11-20T18:00:00Z'))
            ->addProperty('updated_at', (new StringType())->format('date-time')->example('2026-11-20T18:00:00Z'))
            ->setRequired([
                'patient_id', 'full_name', 'date_of_birth', 'gender',
                'status', 'admitted_at', 'status_changed_at', 'transfer_destination', 'status_note',
                'file_number', 'bed_number', 'main_diagnosis', 'associated_diagnoses',
                'allergy_status', 'allergies', 'responsible_doctor_id', 'responsible_doctor',
                'latest_weight', 'clinical_profile_last_event_id',
                'created_at', 'updated_at',
            ]);
    }

    private function patientResponsibleDoctorType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('doctor_id', (new StringType())->example('DOC-10001'))
            ->addProperty('full_name', (new StringType())->example('Dr. Nadia Hassan'))
            ->addProperty('is_active', (new BooleanType())->example(true))
            ->setRequired(['doctor_id', 'full_name', 'is_active']);
    }

    private function patientLatestWeightType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('observation_id', (new StringType())->example('01JFN5X0Q2M8T7R4V9W1Y3Z5CD'))
            ->addProperty('update_id', (new StringType())->example('01JFN5X0Q2M8T7R4V9W1Y3Z5AB'))
            ->addProperty('value', (new \Dedoc\Scramble\Support\Generator\Types\NumberType())->example(8.5))
            ->addProperty('unit', (new StringType())->example('kg'))
            ->addProperty('observed_at', (new StringType())->format('date-time')->example('2026-12-20T09:30:00Z'))
            ->addProperty('source_corrected', (new BooleanType())->example(false)->setDescription('True when the source clinical update was later corrected without providing a replacement weight observation; clinicians should verify the weight.'))
            ->setRequired(['observation_id', 'update_id', 'value', 'unit', 'observed_at', 'source_corrected']);
    }

    private function patientClinicalProfileEventResourceType(Components $components): ObjectType
    {
        return (new ObjectType())
            ->addProperty('event_id', (new StringType())->example('01JFN5X0Q2M8T7R4V9W1Y3Z5AB'))
            ->addProperty('patient_id', (new StringType())->example('PAT-10001'))
            ->addProperty('changed_fields', (new ArrayType())->setItems(new StringType()))
            ->addProperty('old_values', new ObjectType())
            ->addProperty('new_values', new ObjectType())
            ->addProperty('changed_by', $this->ref('ClinicalUpdateAuthor', $components))
            ->addProperty('created_at', (new StringType())->format('date-time')->example('2026-12-20T10:00:00Z'))
            ->setRequired(['event_id', 'patient_id', 'changed_fields', 'old_values', 'new_values', 'changed_by', 'created_at']);
    }

    private function patientClinicalProfileHistoryMetaType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('total_events', (new IntegerType())->example(2))
            ->setRequired(['total_events']);
    }

    private function patientStatusEventResourceType(Components $components): ObjectType
    {
        return (new ObjectType())
            ->addProperty('event_id', (new StringType())->example('01JFN5X0Q2M8T7R4V9W1Y3Z5AB'))
            ->addProperty('patient_id', (new StringType())->example('PAT-10001'))
            ->addProperty('from_status', (new StringType())->enum(['admitted', 'transferred', 'discharged'])->nullable(true))
            ->addProperty('to_status', (new StringType())->enum(['admitted', 'transferred', 'discharged'])->example('transferred'))
            ->addProperty('effective_at', (new StringType())->format('date-time')->example('2026-12-15T10:00:00Z'))
            ->addProperty('destination', (new StringType())->nullable(true)->example('PICU Bed 4'))
            ->addProperty('note', (new StringType())->nullable(true))
            ->addProperty('changed_by', $this->ref('ClinicalUpdateAuthor', $components))
            ->addProperty('created_at', (new StringType())->format('date-time')->example('2026-12-15T10:00:00Z'))
            ->setRequired(['event_id', 'patient_id', 'from_status', 'to_status', 'effective_at', 'destination', 'note', 'changed_by', 'created_at']);
    }

    private function patientStatusHistoryMetaType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('total_events', (new IntegerType())->example(2))
            ->addProperty('history_scope', (new StringType())->example('recorded_transitions_only'))
            ->addProperty('coverage_note', (new StringType())->example('Status history includes transitions recorded since admission-status tracking began. An empty history does not indicate that no earlier admissions or transfers occurred.'))
            ->setRequired(['total_events', 'history_scope', 'coverage_note']);
    }

    private function clinicalObservationResourceType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('observation_id', (new StringType())->example('01JFN5X0Q2M8T7R4V9W1Y3Z5CD'))
            ->addProperty('type', (new StringType())->enum(['temperature', 'heart_rate', 'respiratory_rate', 'oxygen_saturation', 'blood_pressure_systolic', 'blood_pressure_diastolic', 'weight'])->example('temperature'))
            ->addProperty('value', (new \Dedoc\Scramble\Support\Generator\Types\NumberType())->example(37.2))
            ->addProperty('unit', (new StringType())->example('°C'))
            ->addProperty('observed_at', (new StringType())->format('date-time')->example('2026-12-15T10:00:00Z'))
            ->addProperty('created_at', (new StringType())->format('date-time')->example('2026-12-15T10:00:00Z'))
            ->setRequired(['observation_id', 'type', 'value', 'unit', 'observed_at', 'created_at']);
    }

    private function auditLogResourceType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('audit_id', (new StringType())->example('01JFN5X0Q2M8T7R4V9W1Y3Z5EF'))
            ->addProperty('event', (new StringType())->example('patient.status.changed'))
            ->addProperty('actor_doctor_id', (new StringType())->nullable(true)->example('DOC-10001'))
            ->addProperty('actor_name', (new StringType())->nullable(true)->example('Dr. Nadia Hassan'))
            ->addProperty('target_type', (new StringType())->nullable(true)->example('patient'))
            ->addProperty('target_id', (new StringType())->nullable(true)->example('PAT-10001'))
            ->addProperty('metadata', (new ObjectType())->nullable(true))
            ->addProperty('ip_address', (new StringType())->nullable(true)->example('127.0.0.1'))
            ->addProperty('request_id', (new StringType())->format('uuid')->nullable(true))
            ->addProperty('created_at', (new StringType())->format('date-time')->example('2026-12-15T10:00:00Z'))
            ->setRequired(['audit_id', 'event', 'actor_doctor_id', 'actor_name', 'target_type', 'target_id', 'metadata', 'ip_address', 'request_id', 'created_at']);
    }

    private function patientSummaryType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('patient_id', (new StringType())->example('PAT-10001'))
            ->addProperty('full_name', (new StringType())->example('Baby Adam Kareem'))
            ->setRequired(['patient_id', 'full_name']);
    }

    private function clinicalUpdateAuthorType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('doctor_id', (new StringType())->example('DOC-10001'))
            ->addProperty('full_name', (new StringType())->example('Dr. Nadia Hassan'))
            ->addProperty('is_deactivated', (new BooleanType())->example(false))
            ->setRequired(['doctor_id', 'full_name', 'is_deactivated']);
    }

    private function clinicalUpdateCorrectionSummaryType(Components $components): ObjectType
    {
        return (new ObjectType())
            ->addProperty('update_id', (new StringType())->example('01JFN5X0Q2M8T7R4V9W1Y3Z5AB'))
            ->addProperty('content', (new StringType())->nullable(true)->setDescription('Plain text correction body, or null for observation-only corrections.'))
            ->addProperty('is_urgent', (new BooleanType())->example(false))
            ->addProperty('urgency_reason', (new StringType())->nullable(true)->example(null))
            ->addProperty('observations', (new ArrayType())->setItems($this->ref('ClinicalObservationResource', $components)))
            ->addProperty('created_at', (new StringType())->format('date-time')->example('2026-12-15T10:15:00Z'))
            ->addProperty('author', $this->ref('ClinicalUpdateAuthor', $components))
            ->setRequired(['update_id', 'content', 'is_urgent', 'urgency_reason', 'observations', 'created_at', 'author']);
    }

    private function clinicalUpdateResourceType(Components $components): ObjectType
    {
        return (new ObjectType())
            ->addProperty('update_id', (new StringType())->example('01ARZ3NDEKTSV4RRFFQ69G5FAV'))
            ->addProperty('patient_id', (new StringType())->example('PAT-10001'))
            ->addProperty('content', (new StringType())->nullable(true)->setDescription('Plain text (1–5000 chars), or null for observation-only updates. Clients must never render as HTML.')->example('Vitals stable, temp 37.0 C, tolerating oral feeds.'))
            ->addProperty('is_urgent', (new BooleanType())->example(false))
            ->addProperty('urgency_reason', (new StringType())->nullable(true)->example(null))
            ->addProperty('observations', (new ArrayType())->setItems($this->ref('ClinicalObservationResource', $components)))
            ->addProperty('author', $this->ref('ClinicalUpdateAuthor', $components))
            ->addProperty('corrects_update_id', (new StringType())->nullable(true)->example(null))
            ->addProperty('created_at', (new StringType())->format('date-time')->example('2026-12-15T10:00:00Z'))
            ->addProperty('corrections_count', (new IntegerType())->example(0))
            ->addProperty('corrections', (new ArrayType())->setItems($this->ref('ClinicalUpdateCorrectionSummary', $components)))
            ->setRequired(['update_id', 'patient_id', 'content', 'is_urgent', 'urgency_reason', 'observations', 'author', 'corrects_update_id', 'created_at']);
    }

    private function recentClinicalUpdateResourceType(Components $components): ObjectType
    {
        return (new ObjectType())
            ->addProperty('update_id', (new StringType())->example('01ARZ3NDEKTSV4RRFFQ69G5FAV'))
            ->addProperty('patient_id', (new StringType())->example('PAT-10001'))
            ->addProperty('patient', $this->ref('PatientSummary', $components))
            ->addProperty('content', (new StringType())->nullable(true)->setDescription('Plain text (1–5000 chars), or null for observation-only updates. Clients must never render as HTML.'))
            ->addProperty('is_urgent', (new BooleanType())->example(false))
            ->addProperty('urgency_reason', (new StringType())->nullable(true)->example(null))
            ->addProperty('observations', (new ArrayType())->setItems($this->ref('ClinicalObservationResource', $components)))
            ->addProperty('author', $this->ref('ClinicalUpdateAuthor', $components))
            ->addProperty('corrects_update_id', (new StringType())->nullable(true)->example(null))
            ->addProperty('created_at', (new StringType())->format('date-time')->example('2026-12-15T10:00:00Z'))
            ->addProperty('corrections_count', (new IntegerType())->example(0))
            ->setRequired(['update_id', 'patient_id', 'patient', 'content', 'is_urgent', 'urgency_reason', 'observations', 'author', 'corrects_update_id', 'created_at', 'corrections_count']);
    }

    private function deviceTokenResourceType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('id', (new IntegerType())->example(1))
            ->addProperty('platform', (new StringType())->enum(['android', 'ios', 'web'])->example('android'))
            ->addProperty('device_name', (new StringType())->nullable(true)->example('Ward Pixel 8'))
            ->addProperty('last_used_at', (new StringType())->format('date-time')->nullable(true)->example('2026-12-16T10:00:00Z'))
            ->addProperty('created_at', (new StringType())->format('date-time')->nullable(true)->example('2026-12-16T10:00:00Z'))
            ->addProperty('updated_at', (new StringType())->format('date-time')->nullable(true)->example('2026-12-16T10:00:00Z'))
            ->setRequired(['id', 'platform', 'device_name', 'last_used_at', 'created_at', 'updated_at']);
    }

    private function doctorShiftResourceType(): ObjectType
    {
        $doctorObj = (new ObjectType())
            ->addProperty('doctor_id', (new StringType())->example('DOC-10001'))
            ->addProperty('full_name', (new StringType())->example('Dr. Nadia Hassan'))
            ->addProperty('is_deactivated', (new BooleanType())->example(false))
            ->addProperty('deleted_at', (new StringType())->format('date-time')->nullable(true)->example(null))
            ->setRequired(['doctor_id', 'full_name', 'is_deactivated', 'deleted_at']);

        return (new ObjectType())
            ->addProperty('id', (new StringType())->example('01JFN5X0Q2M8T7R4V9W1Y3Z5AB'))
            ->addProperty('doctor_id', (new StringType())->example('DOC-10001'))
            ->addProperty('doctor', $doctorObj->nullable(true))
            ->addProperty('starts_at', (new StringType())->format('date-time')->example('2026-12-16T06:00:00Z'))
            ->addProperty('ends_at', (new StringType())->format('date-time')->example('2026-12-16T14:00:00Z'))
            ->addProperty('duration_minutes', (new IntegerType())->example(480))
            ->addProperty('type', (new StringType())->enum(['morning', 'evening', 'night', 'custom'])->example('morning'))
            ->addProperty('notes', (new StringType())->nullable(true)->example('NICU primary coverage'))
            ->addProperty('series_id', (new StringType())->nullable(true)->example(null))
            ->addProperty('created_by', (new StringType())->example('DOC-ADMIN-01'))
            ->addProperty('created_at', (new StringType())->format('date-time')->example('2026-12-16T05:00:00Z'))
            ->addProperty('updated_at', (new StringType())->format('date-time')->example('2026-12-16T05:00:00Z'))
            ->setRequired(['id', 'doctor_id', 'doctor', 'starts_at', 'ends_at', 'duration_minutes', 'type', 'notes', 'series_id', 'created_by', 'created_at', 'updated_at']);
    }

    private function coverageGapResourceType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('starts_at', (new StringType())->format('date-time')->example('2026-12-16T14:00:00Z'))
            ->addProperty('ends_at', (new StringType())->format('date-time')->example('2026-12-16T22:00:00Z'))
            ->addProperty('duration_minutes', (new IntegerType())->example(480))
            ->setRequired(['starts_at', 'ends_at', 'duration_minutes']);
    }

    private function pageMetaType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('current_page', (new IntegerType())->example(1))
            ->addProperty('per_page', (new IntegerType())->example(20))
            ->addProperty('total', (new IntegerType())->example(42))
            ->addProperty('last_page', (new IntegerType())->example(3))
            ->setRequired(['current_page', 'per_page', 'total', 'last_page']);
    }

    private function cursorMetaType(): ObjectType
    {
        return (new ObjectType())
            ->addProperty('per_page', (new IntegerType())->example(20))
            ->addProperty('next_cursor', (new StringType())->nullable(true))
            ->addProperty('prev_cursor', (new StringType())->nullable(true))
            ->addProperty('has_more', (new BooleanType())->example(false))
            ->setRequired(['per_page', 'next_cursor', 'prev_cursor', 'has_more']);
    }

    private function errorEnvelopeType(): ObjectType
    {
        $errorObj = (new ObjectType())
            ->addProperty('code', (new StringType())->example('validation_failed'))
            ->addProperty('details', (new ObjectType())->additionalProperties(
                (new ArrayType())->setItems(new StringType())
            ))
            ->setRequired(['code']);

        return (new ObjectType())
            ->addProperty('success', (new BooleanType())->example(false))
            ->addProperty('message', (new StringType())->example('Validation failed.'))
            ->addProperty('error', $errorObj)
            ->addProperty('errors', (new ObjectType())->additionalProperties(
                (new ArrayType())->setItems(new StringType())
            ))
            ->addProperty('meta', new ObjectType())
            ->setRequired(['success', 'message', 'error']);
    }
}
