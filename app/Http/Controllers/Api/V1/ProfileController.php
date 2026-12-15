<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Contracts\GoogleIdTokenVerifier;
use App\Exceptions\GoogleServiceUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Profile\ChangePasswordRequest;
use App\Http\Requests\Api\Profile\LinkGoogleRequest;
use App\Http\Requests\Api\Profile\UpdateProfileRequest;
use App\Http\Resources\DoctorResource;
use App\Models\Doctor;
use App\Services\AuditService;
use App\Services\ProfileService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

class ProfileController extends Controller
{
    public function __construct(
        protected AuditService $auditService,
    ) {
    }
    /**
     * Update doctor profile.
     *
     * @response 200 {
     *   "success": true,
     *   "message": "Profile updated successfully.",
     *   "data": {
     *     "doctor": {
     *       "doctor_id": "DOC-10001",
     *       "full_name": "Dr. Sarah Connor",
     *       "email": "sarah@hospital.local",
     *       "phone_number": "+201012345678",
     *       "is_admin": false,
     *       "is_approved": true,
     *       "is_google_linked": false,
     *       "has_password": true,
     *       "approved_at": "2026-11-20T18:00:00Z",
     *       "last_login_at": "2026-11-20T18:00:00Z",
     *       "created_at": "2026-11-20T18:00:00Z",
     *       "updated_at": "2026-11-20T18:00:00Z"
     *     }
     *   }
     * }
     * @response 403 {
     *   "success": false,
     *   "message": "Email cannot be changed for accounts that sign in with Google.",
     *   "error": { "code": "email_change_not_allowed" }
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
    public function update(UpdateProfileRequest $request, ProfileService $profileService): JsonResponse
    {
        /** @var Doctor $doctor */
        $doctor = $request->user();
        $previousEmail = $doctor->email;

        $updatedDoctor = $profileService->updateProfile($doctor, $request->validated());

        if ($updatedDoctor->email !== $previousEmail) {
            $this->auditService->record(
                event: 'profile.email.changed',
                actorDoctorId: $updatedDoctor->doctor_id,
                targetType: 'doctor',
                targetId: $updatedDoctor->doctor_id,
                ipAddress: $request->ip(),
            );
        }

        return ApiResponse::success([
            'doctor' => new DoctorResource($updatedDoctor),
        ], 'Profile updated successfully.');
    }

    /**
     * Link a verified Google account to the authenticated doctor profile.
     *
     * Requires the doctor's current password and a valid Google ID token whose verified email matches the account email.
     *
     * @response 200 {
     *   "success": true,
     *   "message": "Google account linked successfully.",
     *   "data": {
     *     "doctor": {
     *       "doctor_id": "DOC-10001",
     *       "full_name": "Dr. Sarah Connor",
     *       "email": "sarah@hospital.local",
     *       "phone_number": "+201012345678",
     *       "is_admin": false,
     *       "is_approved": true,
     *       "is_google_linked": true,
     *       "has_password": true,
     *       "approved_at": "2026-11-20T18:00:00Z",
     *       "last_login_at": "2026-11-20T18:00:00Z",
     *       "created_at": "2026-11-20T18:00:00Z",
     *       "updated_at": "2026-11-20T18:00:00Z"
     *     }
     *   }
     * }
     * @response 401 {
     *   "success": false,
     *   "message": "Invalid Google ID token.",
     *   "error": { "code": "invalid_token" }
     * }
     * @response 409 {
     *   "success": false,
     *   "message": "This account is already linked to a Google account.",
     *   "error": { "code": "conflict" }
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
    public function linkGoogle(
        LinkGoogleRequest $request,
        GoogleIdTokenVerifier $verifier,
        ProfileService $profileService
    ): JsonResponse {
        try {
            $payload = $verifier->verify((string) $request->validated('id_token'));
        } catch (GoogleServiceUnavailableException $e) {
            return ApiResponse::error(
                'Google authentication service is currently unavailable. Please try again later.',
                'service_unavailable',
                503
            );
        } catch (InvalidArgumentException $e) {
            $this->auditService->record(
                event: 'profile.google.invalid_token',
                actorDoctorId: $request->user()?->doctor_id,
                targetType: 'doctor',
                targetId: $request->user()?->doctor_id,
                ipAddress: $request->ip(),
                level: 'warning',
            );

            return ApiResponse::error($e->getMessage(), 'invalid_token', 401);
        }

        /** @var Doctor $doctor */
        $doctor = $request->user();

        $updatedDoctor = $profileService->linkGoogle(
            $doctor,
            (string) $request->validated('current_password'),
            $payload
        );

        $this->auditService->record(
            event: 'profile.google.linked',
            actorDoctorId: $updatedDoctor->doctor_id,
            targetType: 'doctor',
            targetId: $updatedDoctor->doctor_id,
            ipAddress: $request->ip(),
        );

        return ApiResponse::success([
            'doctor' => new DoctorResource($updatedDoctor),
        ], 'Google account linked successfully.');
    }

    /**
     * Change the authenticated doctor's password.
     *
     * Requires the current password and rejects reusing it. Keeps the current access token and revokes all other tokens.
     *
     * @response 200 {
     *   "success": true,
     *   "message": "Password changed successfully.",
     *   "data": null
     * }
     * @response 401 {
     *   "success": false,
     *   "message": "Unauthenticated.",
     *   "error": { "code": "unauthenticated" }
     * }
     * @response 403 {
     *   "success": false,
     *   "message": "Password cannot be changed for accounts that sign in only with Google.",
     *   "error": { "code": "password_change_not_allowed" }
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
    public function changePassword(ChangePasswordRequest $request, ProfileService $profileService): JsonResponse
    {
        /** @var Doctor $doctor */
        $doctor = $request->user();
        $validated = $request->validated();

        $profileService->changePassword(
            $doctor,
            isset($validated['current_password']) ? (string) $validated['current_password'] : null,
            (string) $validated['password']
        );

        $this->auditService->record(
            event: 'profile.password.changed',
            actorDoctorId: $doctor->doctor_id,
            targetType: 'doctor',
            targetId: $doctor->doctor_id,
            ipAddress: $request->ip(),
        );

        return ApiResponse::success(null, 'Password changed successfully.');
    }
}
