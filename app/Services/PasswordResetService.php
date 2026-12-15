<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\SendPasswordResetCodeJob;
use App\Models\Doctor;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PasswordResetService
{
    public function __construct(
        protected AuditService $auditService,
    ) {
    }
    public const CODE_TTL_MINUTES = 15;

    public const MAX_ATTEMPTS = 5;

    /**
     * Static bcrypt hash used for constant-time verification on lookup misses.
     */
    private const DUMMY_BCRYPT_HASH = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    /**
     * Issue a 6-digit password reset code for an eligible password-based doctor account.
     *
     * Always performs equivalent hashing work and returns cleanly without disclosing account status.
     */
    public function requestResetCode(string $rawEmail, ?string $ip = null): void
    {
        $email = strtolower(trim($rawEmail));
        $emailHash = hash('sha256', $email);
        $doctor = Doctor::withTrashed()->where('email', $email)->first();

        $isEligible = $doctor !== null && ! $doctor->trashed() && $doctor->password !== null;

        if (! $isEligible) {
            // Equalize bcrypt work to reduce timing side-channels
            Hash::make('000000');

            $this->auditService->record(
                event: 'auth.password_reset.requested',
                actorDoctorId: null,
                targetType: 'doctor',
                targetId: null,
                metadata: ['email_hash' => $emailHash, 'eligible' => false],
                ipAddress: $ip,
            );

            return;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $hashedCode = Hash::make($code);
        $now = now();
        $expiresAt = $now->copy()->addMinutes(self::CODE_TTL_MINUTES);
        $table = $this->tokenTable();

        DB::transaction(function () use ($table, $email, $hashedCode, $now, $expiresAt): void {
            DB::table($table)->where('email', $email)->delete();
            DB::table($table)->insert([
                'email' => $email,
                'token' => $hashedCode,
                'created_at' => $now,
                'expires_at' => $expiresAt,
                'attempts' => 0,
            ]);
        });

        SendPasswordResetCodeJob::dispatchAfterResponse(
            doctorId: $doctor->doctor_id,
            email: $doctor->email,
            doctorName: $doctor->full_name,
            code: $code,
            expiresInMinutes: self::CODE_TTL_MINUTES,
        );

        $this->auditService->record(
            event: 'auth.password_reset.requested',
            actorDoctorId: $doctor->doctor_id,
            targetType: 'doctor',
            targetId: $doctor->doctor_id,
            metadata: ['email_hash' => $emailHash, 'eligible' => true],
            ipAddress: $ip,
        );
    }

    /**
     * Validate a 6-digit reset code, update the doctor's password, and revoke all tokens.
     *
     * @throws ValidationException
     */
    public function resetPassword(string $rawEmail, string $code, string $newPassword, ?string $ip = null): void
    {
        $email = strtolower(trim($rawEmail));
        $emailHash = hash('sha256', $email);
        $table = $this->tokenTable();

        /** @var array{ok: bool, reason?: string, doctor_id?: string} $outcome */
        $outcome = DB::transaction(function () use ($table, $email, $code, $newPassword): array {
            $record = DB::table($table)->where('email', $email)->lockForUpdate()->first();
            $doctor = Doctor::withTrashed()->where('email', $email)->first();

            $isEligibleDoctor = $doctor !== null && ! $doctor->trashed() && $doctor->password !== null;

            if ($record === null || ! $isEligibleDoctor) {
                Hash::check($code, self::DUMMY_BCRYPT_HASH);

                if ($record !== null) {
                    DB::table($table)->where('email', $email)->delete();
                }

                return ['ok' => false, 'reason' => 'invalid_or_ineligible'];
            }

            $expiresAt = $record->expires_at !== null
                ? Carbon::parse((string) $record->expires_at)
                : Carbon::parse((string) $record->created_at)->addMinutes(self::CODE_TTL_MINUTES);

            if ($expiresAt->isPast()) {
                Hash::check($code, self::DUMMY_BCRYPT_HASH);
                DB::table($table)->where('email', $email)->delete();

                return ['ok' => false, 'reason' => 'expired', 'doctor_id' => $doctor->doctor_id];
            }

            if ((int) $record->attempts >= self::MAX_ATTEMPTS) {
                Hash::check($code, self::DUMMY_BCRYPT_HASH);
                DB::table($table)->where('email', $email)->delete();

                return ['ok' => false, 'reason' => 'max_attempts', 'doctor_id' => $doctor->doctor_id];
            }

            if (! Hash::check($code, (string) $record->token)) {
                $newAttempts = (int) $record->attempts + 1;

                if ($newAttempts >= self::MAX_ATTEMPTS) {
                    DB::table($table)->where('email', $email)->delete();
                } else {
                    DB::table($table)->where('email', $email)->update([
                        'attempts' => $newAttempts,
                    ]);
                }

                return ['ok' => false, 'reason' => 'wrong_code', 'doctor_id' => $doctor->doctor_id];
            }

            // Valid code: update password without modifying approval/admin state, revoke all tokens, consume code
            $doctor->update(['password' => $newPassword]);
            $doctor->tokens()->delete();
            DB::table($table)->where('email', $email)->delete();

            return ['ok' => true, 'doctor_id' => $doctor->doctor_id];
        });

        if (! $outcome['ok']) {
            $this->auditService->record(
                event: 'auth.password_reset.failed',
                actorDoctorId: $outcome['doctor_id'] ?? null,
                targetType: 'doctor',
                targetId: $outcome['doctor_id'] ?? null,
                metadata: [
                    'email_hash' => $emailHash,
                    'reason' => $outcome['reason'] ?? 'invalid',
                ],
                ipAddress: $ip,
                level: 'warning',
            );

            throw ValidationException::withMessages([
                'code' => ['The password reset code is invalid or has expired.'],
            ]);
        }

        $this->auditService->record(
            event: 'auth.password_reset.succeeded',
            actorDoctorId: $outcome['doctor_id'] ?? null,
            targetType: 'doctor',
            targetId: $outcome['doctor_id'] ?? null,
            ipAddress: $ip,
        );
    }

    private function tokenTable(): string
    {
        return (string) config('auth.passwords.doctors.table', 'doctor_password_reset_tokens');
    }
}
