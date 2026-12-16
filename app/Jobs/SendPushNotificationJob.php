<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\FcmNotificationSender;
use App\Models\DoctorDeviceToken;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendPushNotificationJob
{
    use Dispatchable;

    private bool $handled = false;

    /**
     * @param  list<int>  $deviceTokenIds
     * @param  array<string, string>  $data
     */
    public function __construct(
        public readonly array $deviceTokenIds,
        public readonly string $title,
        public readonly string $body,
        public readonly array $data = [],
    ) {
    }

    /**
     * Deliver push notifications after the HTTP response is sent and prune stale device tokens.
     */
    public function handle(FcmNotificationSender $sender): void
    {
        if ($this->handled || $this->deviceTokenIds === []) {
            return;
        }

        $this->handled = true;

        if (! $sender->isConfigured()) {
            return;
        }

        $tokens = DoctorDeviceToken::query()
            ->whereIn('id', $this->deviceTokenIds)
            ->get();

        foreach ($tokens as $deviceToken) {
            try {
                $result = $sender->sendToToken(
                    deviceToken: $deviceToken->token,
                    title: $this->title,
                    body: $this->body,
                    data: $this->data,
                );

                if ($result->success) {
                    $deviceToken->forceFill(['last_used_at' => now()])->save();
                } elseif ($result->tokenInvalid) {
                    $deviceToken->delete();
                }
            } catch (Throwable $e) {
                Log::error('Unexpected error while delivering push notification.', [
                    'device_token_id' => $deviceToken->id,
                    'doctor_id' => $deviceToken->doctor_id,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
