<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\EmailChangeNotAllowedException;
use App\Exceptions\PasswordChangeNotAllowedException;
use App\Models\Doctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ProfileService
{
    /**
     * Update doctor profile attributes.
     *
     * @param array<string, mixed> $data
     */
    public function updateProfile(Doctor $doctor, array $data): Doctor
    {
        $updates = [];
        $revokeOtherTokens = false;

        if (array_key_exists('full_name', $data)) {
            $updates['full_name'] = trim((string) $data['full_name']);
        }

        if (array_key_exists('phone_number', $data)) {
            $phone = $data['phone_number'];
            $updates['phone_number'] = ($phone !== null && trim((string) $phone) !== '')
                ? trim((string) $phone)
                : null;
        }

        if (array_key_exists('email', $data)) {
            $newEmail = strtolower(trim((string) $data['email']));
            $currentEmail = strtolower((string) $doctor->email);

            if ($newEmail !== $currentEmail) {
                $this->validateEmailChange(
                    $doctor,
                    isset($data['current_password']) ? (string) $data['current_password'] : null
                );
                $updates['email'] = $newEmail;
                $revokeOtherTokens = true;
            }
        }

        if (! empty($updates)) {
            DB::transaction(function () use ($doctor, $updates, $revokeOtherTokens): void {
                $doctor->update($updates);

                if ($revokeOtherTokens) {
                    $this->revokeOtherTokens($doctor);
                }
            });
        }

        return $doctor;
    }

    /**
     * Explicitly link a verified Google account to an authenticated password-based doctor account.
     *
     * @param array{sub: string, email: string, email_verified: bool, name: string} $googlePayload
     */
    public function linkGoogle(Doctor $doctor, string $currentPassword, array $googlePayload): Doctor
    {
        if ($doctor->google_id !== null) {
            throw new ConflictHttpException('This account is already linked to a Google account.');
        }

        if (empty($doctor->password) || ! Hash::check($currentPassword, $doctor->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The provided current password does not match our records.'],
            ]);
        }

        if (! $googlePayload['email_verified']) {
            throw ValidationException::withMessages([
                'id_token' => ['Google email address is not verified.'],
            ]);
        }

        $googleEmail = strtolower(trim($googlePayload['email']));
        $doctorEmail = strtolower(trim((string) $doctor->email));

        if ($googleEmail !== $doctorEmail) {
            throw ValidationException::withMessages([
                'id_token' => ['The Google account email must match your account email address.'],
            ]);
        }

        $googleId = $googlePayload['sub'];
        $existingGoogleOwner = Doctor::withTrashed()
            ->where('google_id', $googleId)
            ->where('doctor_id', '!=', $doctor->doctor_id)
            ->exists();

        if ($existingGoogleOwner) {
            throw new ConflictHttpException('This Google account is already linked to another doctor.');
        }

        DB::transaction(function () use ($doctor, $googleId): void {
            $doctor->update(['google_id' => $googleId]);
            $this->revokeOtherTokens($doctor);
        });

        return $doctor;
    }

    /**
     * Change the authenticated doctor's password and revoke all other tokens.
     */
    public function changePassword(Doctor $doctor, ?string $currentPassword, string $newPassword): void
    {
        if (empty($doctor->password)) {
            throw new PasswordChangeNotAllowedException();
        }

        if ($currentPassword === null || ! Hash::check($currentPassword, $doctor->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The provided current password does not match our records.'],
            ]);
        }

        if (Hash::check($newPassword, $doctor->password)) {
            throw ValidationException::withMessages([
                'password' => ['The new password must be different from your current password.'],
            ]);
        }

        DB::transaction(function () use ($doctor, $newPassword): void {
            $doctor->update(['password' => $newPassword]);
            $this->revokeOtherTokens($doctor);
        });
    }

    /**
     * Validate business rules for doctor email change.
     */
    private function validateEmailChange(Doctor $doctor, ?string $currentPassword): void
    {
        // Block email changes for any account linked to Google (Google-only or hybrid)
        if (empty($doctor->password) || $doctor->google_id !== null) {
            throw new EmailChangeNotAllowedException('Email cannot be changed for accounts that sign in with Google.');
        }

        if ($currentPassword === null || ! Hash::check($currentPassword, $doctor->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The provided current password does not match our records.'],
            ]);
        }
    }

    /**
     * Revoke all Sanctum tokens belonging to the doctor except the current request token.
     */
    private function revokeOtherTokens(Doctor $doctor): void
    {
        $currentTokenId = $doctor->currentAccessToken()?->id;
        if ($currentTokenId !== null) {
            $doctor->tokens()->where('id', '!=', $currentTokenId)->delete();
        }
    }
}
