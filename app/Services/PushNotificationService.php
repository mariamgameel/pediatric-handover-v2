<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\FcmNotificationSender;
use App\Jobs\SendPushNotificationJob;
use App\Models\ClinicalUpdate;
use App\Models\Doctor;
use App\Models\DoctorDeviceToken;
use App\Support\HospitalShiftTime;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PushNotificationService
{
    public function __construct(
        protected FcmNotificationSender $sender,
    ) {
    }

    /**
     * Register or refresh an FCM device token for the authenticated doctor.
     *
     * If the same physical device token was previously registered under another doctor
     * (e.g., on a shared hospital tablet), ownership transfers to the current doctor.
     */
    public function registerToken(
        Doctor $doctor,
        string $token,
        string $platform,
        ?string $deviceName = null,
    ): DoctorDeviceToken {
        $cleanToken = trim($token);
        $cleanPlatform = strtolower(trim($platform));
        $cleanDeviceName = $deviceName !== null && trim($deviceName) !== ''
            ? trim($deviceName)
            : null;
        $tokenHash = DoctorDeviceToken::hashToken($cleanToken);

        return DB::transaction(function () use ($doctor, $cleanToken, $tokenHash, $cleanPlatform, $cleanDeviceName): DoctorDeviceToken {
            $record = DoctorDeviceToken::query()
                ->where('token_hash', $tokenHash)
                ->first();

            if ($record !== null) {
                $record->forceFill([
                    'doctor_id' => $doctor->doctor_id,
                    'token' => $cleanToken,
                    'platform' => $cleanPlatform,
                    'device_name' => $cleanDeviceName,
                    'last_used_at' => now(),
                ])->save();

                return $record;
            }

            return DoctorDeviceToken::create([
                'doctor_id' => $doctor->doctor_id,
                'token_hash' => $tokenHash,
                'token' => $cleanToken,
                'platform' => $cleanPlatform,
                'device_name' => $cleanDeviceName,
                'last_used_at' => now(),
            ]);
        });
    }

    /**
     * Unregister a specific device token owned by the given doctor.
     */
    public function unregisterToken(Doctor $doctor, string $token): bool
    {
        $tokenHash = DoctorDeviceToken::hashToken($token);

        $deleted = DoctorDeviceToken::query()
            ->where('doctor_id', $doctor->doctor_id)
            ->where('token_hash', $tokenHash)
            ->delete();

        return $deleted > 0;
    }

    /**
     * List all registered devices for the given doctor (newest activity first).
     *
     * @return Collection<int, DoctorDeviceToken>
     */
    public function listTokensForDoctor(Doctor $doctor): Collection
    {
        return $doctor->deviceTokens()
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Notify other active, approved doctors when an urgent clinical update is recorded.
     *
     * Intentionally omits clinical note text and patient full name so sensitive PHI is never
     * exposed on device lock screens.
     */
    public function notifyUrgentClinicalUpdate(ClinicalUpdate $update, Doctor $author): void
    {
        if (! $update->is_urgent || ! $this->sender->isConfigured()) {
            return;
        }

        /** @var list<int> $tokenIds */
        $tokenIds = DoctorDeviceToken::query()
            ->where('doctor_id', '!=', $author->doctor_id)
            ->whereHas('doctor', function ($query): void {
                $query->whereNull('deleted_at')
                    ->whereNotNull('approved_at');
            })
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($tokenIds === []) {
            return;
        }

        SendPushNotificationJob::dispatchAfterResponse(
            deviceTokenIds: $tokenIds,
            title: 'Urgent Clinical Update',
            body: "An urgent clinical update was recorded for patient {$update->patient_id}. Open the app to review.",
            data: [
                'type' => 'urgent_clinical_update',
                'patient_id' => (string) $update->patient_id,
                'update_id' => (string) $update->update_id,
            ],
        );
    }

    /**
     * Notify active hospital administrators when a new doctor registration is awaiting approval.
     */
    public function notifyAdminsOfPendingRegistration(Doctor $pendingDoctor): void
    {
        if (! $this->sender->isConfigured()) {
            return;
        }

        /** @var list<int> $tokenIds */
        $tokenIds = DoctorDeviceToken::query()
            ->whereHas('doctor', function ($query): void {
                $query->whereNull('deleted_at')
                    ->whereNotNull('approved_at')
                    ->where('is_admin', true);
            })
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($tokenIds === []) {
            return;
        }

        SendPushNotificationJob::dispatchAfterResponse(
            deviceTokenIds: $tokenIds,
            title: 'Doctor Approval Required',
            body: "Doctor {$pendingDoctor->doctor_id} registered and is waiting for administrator approval.",
            data: [
                'type' => 'doctor_registration_pending',
                'doctor_id' => (string) $pendingDoctor->doctor_id,
            ],
        );
    }

    /**
     * Notify a doctor's registered devices (if any) when their account is approved.
     */
    public function notifyDoctorApproved(Doctor $doctor): void
    {
        if (! $this->sender->isConfigured()) {
            return;
        }

        /** @var list<int> $tokenIds */
        $tokenIds = $doctor->deviceTokens()
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($tokenIds === []) {
            return;
        }

        SendPushNotificationJob::dispatchAfterResponse(
            deviceTokenIds: $tokenIds,
            title: 'Account Approved',
            body: 'Your Pediatric Handover System account has been approved. You can now sign in.',
            data: [
                'type' => 'doctor_approved',
                'doctor_id' => (string) $doctor->doctor_id,
            ],
        );
    }

    /**
     * Notify an active, approved doctor after DB commit when a single shift is assigned, updated, or removed.
     *
     * Skips shifts that have already ended and skips deactivated/pending doctors. Never includes patient data.
     */
    public function notifyShiftChanged(
        string $doctorId,
        string $action,
        string $shiftId,
        Carbon $startsAtUtc,
        Carbon $endsAtUtc,
        string $shiftType,
    ): void {
        if ($endsAtUtc->copy()->utc()->lessThanOrEqualTo(now()->utc())) {
            return;
        }

        $this->dispatchDoctorNotificationAfterCommit(
            doctorId: $doctorId,
            title: match ($action) {
                'assigned' => 'New Shift Assigned',
                'removed' => 'Shift Removed',
                default => 'Shift Updated',
            },
            body: $this->formatSingleShiftBody($action, $startsAtUtc, $endsAtUtc, $shiftType),
            data: [
                'type' => 'shift_' . $action,
                'shift_id' => $shiftId,
                'doctor_id' => $doctorId,
                'starts_at' => $startsAtUtc->copy()->utc()->toIso8601ZuluString(),
                'ends_at' => $endsAtUtc->copy()->utc()->toIso8601ZuluString(),
            ],
        );
    }

    /**
     * Send ONE summary push notification per affected doctor after DB commit for a bulk shift action
     * (repeat weekly, copy week, swap, or delete series). Never includes patient data.
     */
    public function notifyBulkShiftSummary(
        string $doctorId,
        string $action,
        int $affectedCount,
        ?string $contextRange = null,
        ?string $seriesId = null,
    ): void {
        if ($affectedCount <= 0) {
            return;
        }

        $plural = $affectedCount === 1 ? 'shift' : 'shifts';
        $rangeSuffix = ($contextRange !== null && $contextRange !== '') ? " ({$contextRange})" : '';

        [$title, $body] = match ($action) {
            'assigned' => [
                'Shifts Scheduled',
                "{$affectedCount} upcoming {$plural} have been added to your schedule{$rangeSuffix}.",
            ],
            'removed' => [
                'Shifts Removed',
                "{$affectedCount} upcoming {$plural} have been removed from your schedule{$rangeSuffix}.",
            ],
            'swapped' => [
                'Shift Swapped',
                "Your schedule has been updated following an administrator shift swap{$rangeSuffix}.",
            ],
            default => [
                'Schedule Updated',
                "{$affectedCount} upcoming {$plural} on your schedule have been updated{$rangeSuffix}.",
            ],
        };

        $data = [
            'type' => 'shift_bulk_' . $action,
            'doctor_id' => $doctorId,
            'count' => (string) $affectedCount,
        ];
        if ($seriesId !== null) {
            $data['series_id'] = $seriesId;
        }

        $this->dispatchDoctorNotificationAfterCommit(
            doctorId: $doctorId,
            title: $title,
            body: $body,
            data: $data,
        );
    }

    /**
     * Helper that defers token lookup and FCM dispatch until the active DB transaction commits.
     *
     * @param  array<string, string>  $data
     */
    private function dispatchDoctorNotificationAfterCommit(
        string $doctorId,
        string $title,
        string $body,
        array $data,
    ): void {
        DB::afterCommit(function () use ($doctorId, $title, $body, $data): void {
            if (! $this->sender->isConfigured()) {
                return;
            }

            /** @var list<int> $tokenIds */
            $tokenIds = DoctorDeviceToken::query()
                ->where('doctor_id', $doctorId)
                ->whereHas('doctor', function ($query): void {
                    $query->whereNull('deleted_at')
                        ->whereNotNull('approved_at');
                })
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($tokenIds === []) {
                return;
            }

            SendPushNotificationJob::dispatchAfterResponse(
                deviceTokenIds: $tokenIds,
                title: $title,
                body: $body,
                data: $data,
            );
        });
    }

    private function formatSingleShiftBody(
        string $action,
        Carbon $startsAtUtc,
        Carbon $endsAtUtc,
        string $shiftType,
    ): string {
        $tz = HospitalShiftTime::timezone();
        $localStart = $startsAtUtc->copy()->utc()->setTimezone($tz);
        $localEnd = $endsAtUtc->copy()->utc()->setTimezone($tz);
        $window = $localStart->format('Y-m-d H:i') . '–' . $localEnd->format('H:i') . ' ' . $tz->getName();

        return match ($action) {
            'assigned' => "You have been assigned a {$shiftType} shift ({$window}).",
            'removed' => "Your {$shiftType} shift ({$window}) has been removed from the schedule.",
            default => "Your {$shiftType} shift has been updated ({$window}).",
        };
    }

    /**
     * Synchronously send a test push notification to all registered devices for a doctor.
     *
     * @return array{sent: int, failed: int, removed: int, skipped_reason: ?string}
     */
    public function sendTestNotification(
        Doctor $doctor,
        string $title = 'Pediatric Handover Test',
        string $body = 'Firebase push notifications are connected and working!',
    ): array {
        if (! (bool) config('services.firebase.enabled', false)) {
            return [
                'sent' => 0,
                'failed' => 0,
                'removed' => 0,
                'skipped_reason' => 'FIREBASE_PUSH_ENABLED is false in .env.',
            ];
        }

        if (! $this->sender->isConfigured()) {
            return [
                'sent' => 0,
                'failed' => 0,
                'removed' => 0,
                'skipped_reason' => 'Firebase service account JSON file is missing or invalid.',
            ];
        }

        $tokens = $doctor->deviceTokens()->get();
        if ($tokens->isEmpty()) {
            return [
                'sent' => 0,
                'failed' => 0,
                'removed' => 0,
                'skipped_reason' => 'This doctor has no registered FCM device tokens yet.',
            ];
        }

        $sent = 0;
        $failed = 0;
        $removed = 0;

        foreach ($tokens as $deviceToken) {
            $result = $this->sender->sendToToken(
                deviceToken: $deviceToken->token,
                title: $title,
                body: $body,
                data: [
                    'type' => 'test_notification',
                    'doctor_id' => (string) $doctor->doctor_id,
                ],
            );

            if ($result->success) {
                $sent++;
                $deviceToken->forceFill(['last_used_at' => now()])->save();
            } else {
                $failed++;
                if ($result->tokenInvalid) {
                    $deviceToken->delete();
                    $removed++;
                }
            }
        }

        return [
            'sent' => $sent,
            'failed' => $failed,
            'removed' => $removed,
            'skipped_reason' => null,
        ];
    }
}
