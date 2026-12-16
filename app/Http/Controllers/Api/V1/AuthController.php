<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Contracts\GoogleIdTokenVerifier;
use App\Exceptions\GoogleServiceUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Auth\ApiGoogleAuthRequest;
use App\Http\Requests\Api\Auth\ApiLoginRequest;
use App\Http\Requests\Api\Auth\ApiRegisterRequest;
use App\Http\Requests\Api\Auth\ForgotPasswordRequest;
use App\Http\Requests\Api\Auth\ResetPasswordRequest;
use App\Http\Resources\DoctorResource;
use App\Models\Doctor;
use App\Services\AuditService;
use App\Services\PasswordResetService;
use App\Services\PushNotificationService;
use App\Support\ApiResponse;
use App\Support\DatabaseErrors;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class AuthController extends Controller
{
    public function __construct(
        protected AuditService $auditService,
        protected PushNotificationService $pushNotificationService,
    ) {
    }
    /**
     * Static bcrypt hash used for constant-time password verification on lookup misses.
     */
    private const DUMMY_BCRYPT_HASH = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    /**
     * Register a new doctor with email and password.
     *
     * Newly registered accounts require administrator approval before authentication tokens are issued.
     */
    public function register(ApiRegisterRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $doctor = Doctor::create([
                'doctor_id' => $validated['doctor_id'],
                'full_name' => $validated['full_name'],
                'email' => $validated['email'],
                'password' => $validated['password'],
                'phone_number' => $validated['phone_number'] ?? null,
                'last_login_at' => null,
            ]);
        } catch (QueryException $e) {
            if (DatabaseErrors::isUniqueConstraintViolation($e)) {
                $errors = [];
                if (Doctor::withTrashed()->where('doctor_id', $validated['doctor_id'])->exists()) {
                    $errors['doctor_id'] = ['The doctor id has already been taken.'];
                }
                if (Doctor::withTrashed()->where('email', $validated['email'])->exists()) {
                    $errors['email'] = ['The email has already been taken.'];
                }
                if ($errors === []) {
                    $errors['email'] = ['An account with these credentials already exists.'];
                }

                throw ValidationException::withMessages($errors);
            }

            throw $e;
        }

        $this->auditService->record(
            event: 'auth.register.submitted',
            actorDoctorId: $doctor->doctor_id,
            targetType: 'doctor',
            targetId: $doctor->doctor_id,
            ipAddress: $request->ip(),
        );

        $this->pushNotificationService->notifyAdminsOfPendingRegistration($doctor);

        return ApiResponse::success([
            'doctor' => new DoctorResource($doctor),
        ], 'Registration submitted and pending administrator approval.', 202);
    }

    /**
     * Authenticate an existing doctor with email and password.
     */
    public function login(ApiLoginRequest $request): JsonResponse
    {
        $email = strtolower(trim((string) $request->validated('email')));
        $password = (string) $request->validated('password');

        $doctor = Doctor::withTrashed()->where('email', $email)->first();

        $hashToCheck = ($doctor !== null && $doctor->password !== null)
            ? $doctor->password
            : self::DUMMY_BCRYPT_HASH;

        $passwordMatches = Hash::check($password, $hashToCheck);

        if ($doctor === null || $doctor->password === null || ! $passwordMatches) {
            $this->auditService->record(
                event: 'auth.login.failed',
                actorDoctorId: null,
                targetType: 'doctor',
                targetId: $doctor?->doctor_id,
                metadata: ['email_hash' => hash('sha256', $email)],
                ipAddress: $request->ip(),
                level: 'warning',
            );

            return ApiResponse::error('Invalid email or password.', 'invalid_credentials', 401);
        }

        if ($doctor->trashed()) {
            $this->auditService->record(
                event: 'auth.login.rejected_inactive',
                actorDoctorId: $doctor->doctor_id,
                targetType: 'doctor',
                targetId: $doctor->doctor_id,
                ipAddress: $request->ip(),
                level: 'warning',
            );

            return ApiResponse::error('Your doctor account is inactive.', 'unauthenticated', 401);
        }

        if (! $doctor->isApproved()) {
            $this->auditService->record(
                event: 'auth.login.rejected_pending',
                actorDoctorId: $doctor->doctor_id,
                targetType: 'doctor',
                targetId: $doctor->doctor_id,
                ipAddress: $request->ip(),
                level: 'warning',
            );

            return ApiResponse::error('Your doctor account is pending administrator approval.', 'account_pending_approval', 403);
        }

        $doctor->update(['last_login_at' => now()]);

        $deviceName = is_string($request->input('device_name')) && trim($request->input('device_name')) !== ''
            ? trim($request->input('device_name'))
            : 'default';
        $abilities = $doctor->isAdmin() ? ['doctor', 'admin'] : ['doctor'];
        $token = $doctor->createToken($deviceName, $abilities)->plainTextToken;

        $this->auditService->record(
            event: 'auth.login.succeeded',
            actorDoctorId: $doctor->doctor_id,
            targetType: 'doctor',
            targetId: $doctor->doctor_id,
            metadata: ['is_admin' => $doctor->isAdmin()],
            ipAddress: $request->ip(),
        );

        return ApiResponse::success([
            'token' => $token,
            'token_type' => 'Bearer',
            'doctor' => new DoctorResource($doctor),
        ], 'Logged in successfully.');
    }

    /**
     * Authenticate or register a doctor using a Google ID token.
     */
    public function google(ApiGoogleAuthRequest $request, GoogleIdTokenVerifier $verifier): JsonResponse
    {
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
                event: 'auth.google.invalid_token',
                ipAddress: $request->ip(),
                level: 'warning',
            );

            return ApiResponse::error($e->getMessage(), 'invalid_token', 401);
        }

        if (! $payload['email_verified']) {
            return ApiResponse::error('Google email address is not verified.', 'unverified_email', 422);
        }

        $googleId = $payload['sub'];
        $email = strtolower(trim($payload['email']));

        // 1. Resolve existing doctor by google_id
        $doctor = Doctor::withTrashed()->where('google_id', $googleId)->first();

        if ($doctor !== null) {
            if ($doctor->trashed()) {
                $this->auditService->record(
                    event: 'auth.google.rejected_inactive',
                    actorDoctorId: $doctor->doctor_id,
                    targetType: 'doctor',
                    targetId: $doctor->doctor_id,
                    ipAddress: $request->ip(),
                    level: 'warning',
                );

                return ApiResponse::error('Your doctor account is inactive.', 'unauthenticated', 401);
            }

            if (! $doctor->isApproved()) {
                $this->auditService->record(
                    event: 'auth.google.rejected_pending',
                    actorDoctorId: $doctor->doctor_id,
                    targetType: 'doctor',
                    targetId: $doctor->doctor_id,
                    ipAddress: $request->ip(),
                    level: 'warning',
                );

                return ApiResponse::error('Your doctor account is pending administrator approval.', 'account_pending_approval', 403);
            }

            $doctor->update(['last_login_at' => now()]);

            $deviceName = is_string($request->input('device_name')) && trim($request->input('device_name')) !== ''
                ? trim($request->input('device_name'))
                : 'default';
            $abilities = $doctor->isAdmin() ? ['doctor', 'admin'] : ['doctor'];
            $token = $doctor->createToken($deviceName, $abilities)->plainTextToken;

            $this->auditService->record(
                event: 'auth.google.login.succeeded',
                actorDoctorId: $doctor->doctor_id,
                targetType: 'doctor',
                targetId: $doctor->doctor_id,
                metadata: ['is_admin' => $doctor->isAdmin()],
                ipAddress: $request->ip(),
            );

            return ApiResponse::success([
                'token' => $token,
                'token_type' => 'Bearer',
                'doctor' => new DoctorResource($doctor),
            ], 'Logged in successfully with Google.');
        }

        // 2. Prevent silent account takeover / linking when email already exists
        $existingByEmail = Doctor::withTrashed()->where('email', $email)->first();

        if ($existingByEmail !== null) {
            if ($existingByEmail->trashed()) {
                $this->auditService->record(
                    event: 'auth.google.rejected_inactive',
                    actorDoctorId: $existingByEmail->doctor_id,
                    targetType: 'doctor',
                    targetId: $existingByEmail->doctor_id,
                    ipAddress: $request->ip(),
                    level: 'warning',
                );

                return ApiResponse::error('Your doctor account is inactive.', 'unauthenticated', 401);
            }

            if ($existingByEmail->google_id !== null && $existingByEmail->google_id !== $googleId) {
                $this->auditService->record(
                    event: 'auth.google.rejected_different_google_account',
                    actorDoctorId: $existingByEmail->doctor_id,
                    targetType: 'doctor',
                    targetId: $existingByEmail->doctor_id,
                    ipAddress: $request->ip(),
                    level: 'warning',
                );

                return ApiResponse::error('This account is already linked to a different Google account.', 'conflict', 409);
            }

            $this->auditService->record(
                event: 'auth.google.rejected_link_required',
                actorDoctorId: $existingByEmail->doctor_id,
                targetType: 'doctor',
                targetId: $existingByEmail->doctor_id,
                ipAddress: $request->ip(),
                level: 'warning',
            );

            return ApiResponse::error(
                'An account with this email already exists. Please sign in with your password and link your Google account from your profile.',
                'account_exists_link_required',
                409
            );
        }

        // 3. New doctor registration flow (pending administrator approval)
        $doctorId = $request->input('doctor_id');

        if (! is_string($doctorId) || trim($doctorId) === '') {
            return ApiResponse::error(
                'Hospital Doctor ID is required for registration.',
                'doctor_id_required',
                422,
                null,
                [
                    'email' => $email,
                    'name' => $payload['name'],
                ]
            );
        }

        $doctorId = trim($doctorId);
        $doctorIdLength = (int) config('hospital.doctor_id_max_length', 64);
        $doctorIdPattern = (string) config('hospital.doctor_id_pattern', '/^[A-Za-z0-9\-_]+$/');

        $validator = Validator::make(['doctor_id' => $doctorId], [
            'doctor_id' => [
                'required',
                'string',
                'max:' . $doctorIdLength,
                'regex:' . $doctorIdPattern,
                Rule::unique(Doctor::class, 'doctor_id'),
            ],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('Validation failed.', 'validation_failed', 422, $validator->errors()->toArray());
        }

        try {
            $doctor = Doctor::create([
                'doctor_id' => $doctorId,
                'full_name' => $payload['name'] !== '' ? $payload['name'] : 'Dr. ' . $doctorId,
                'email' => $email,
                'google_id' => $googleId,
                'password' => null,
                'last_login_at' => null,
            ]);
        } catch (QueryException $e) {
            if (DatabaseErrors::isUniqueConstraintViolation($e)) {
                if (Doctor::withTrashed()->where('doctor_id', $doctorId)->exists()) {
                    throw ValidationException::withMessages([
                        'doctor_id' => ['The doctor id has already been taken.'],
                    ]);
                }

                return ApiResponse::error(
                    'An account with this email or Google profile already exists.',
                    'conflict',
                    409
                );
            }

            throw $e;
        }

        $this->auditService->record(
            event: 'auth.google.register.submitted',
            actorDoctorId: $doctor->doctor_id,
            targetType: 'doctor',
            targetId: $doctor->doctor_id,
            ipAddress: $request->ip(),
        );

        $this->pushNotificationService->notifyAdminsOfPendingRegistration($doctor);

        return ApiResponse::success([
            'doctor' => new DoctorResource($doctor),
        ], 'Registration submitted and pending administrator approval.', 202);
    }

    /**
     * Get the authenticated doctor's profile.
     */
    public function me(Request $request): JsonResponse
    {
        /** @var Doctor $doctor */
        $doctor = $request->user();

        return ApiResponse::success([
            'doctor' => new DoctorResource($doctor),
        ]);
    }

    /**
     * Log out the authenticated doctor by revoking the current personal access token.
     */
    public function logout(Request $request): JsonResponse
    {
        $doctor = $request->user();
        $deviceToken = $request->input('device_token');
        if ($doctor !== null && is_string($deviceToken) && trim($deviceToken) !== '') {
            $this->pushNotificationService->unregisterToken($doctor, $deviceToken);
        }

        $doctor?->currentAccessToken()?->delete();
        auth()->forgetGuards();

        $this->auditService->record(
            event: 'auth.logout',
            actorDoctorId: $doctor?->doctor_id,
            targetType: 'doctor',
            targetId: $doctor?->doctor_id,
            ipAddress: $request->ip(),
        );

        return ApiResponse::success(null, 'Logged out successfully.');
    }

    /**
     * Log out from all devices by revoking all personal access tokens.
     */
    public function logoutAll(Request $request): JsonResponse
    {
        $doctor = $request->user();
        $doctor?->tokens()->delete();
        $doctor?->deviceTokens()->delete();
        auth()->forgetGuards();

        $this->auditService->record(
            event: 'auth.logout_all',
            actorDoctorId: $doctor?->doctor_id,
            targetType: 'doctor',
            targetId: $doctor?->doctor_id,
            ipAddress: $request->ip(),
        );

        return ApiResponse::success(null, 'Logged out from all devices.');
    }

    /**
     * Request a 6-digit password reset code via email.
     *
     * Always returns the same generic response regardless of whether an eligible account exists.
     *
     * @response 200 {
     *   "success": true,
     *   "message": "If an eligible account exists for this email, a 6-digit password reset code has been sent.",
     *   "data": null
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
    public function forgotPassword(ForgotPasswordRequest $request, PasswordResetService $passwordResetService): JsonResponse
    {
        $passwordResetService->requestResetCode(
            (string) $request->validated('email'),
            $request->ip()
        );

        return ApiResponse::success(
            null,
            'If an eligible account exists for this email, a 6-digit password reset code has been sent.'
        );
    }

    /**
     * Reset a doctor's password using a 6-digit emailed code.
     *
     * Revokes all active access tokens and preserves account approval state.
     *
     * @response 200 {
     *   "success": true,
     *   "message": "Password has been reset successfully. Please log in with your new password.",
     *   "data": null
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
    public function resetPassword(ResetPasswordRequest $request, PasswordResetService $passwordResetService): JsonResponse
    {
        $validated = $request->validated();

        $passwordResetService->resetPassword(
            (string) $validated['email'],
            (string) $validated['code'],
            (string) $validated['password'],
            $request->ip()
        );

        return ApiResponse::success(
            null,
            'Password has been reset successfully. Please log in with your new password.'
        );
    }
}
