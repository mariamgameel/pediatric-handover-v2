<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Firebase\FcmSendResult;

interface FcmNotificationSender
{
    /**
     * Determine whether Firebase Cloud Messaging is enabled and has valid credentials configured.
     */
    public function isConfigured(): bool;

    /**
     * Send a push notification to a single FCM device registration token.
     *
     * @param  array<string, string>  $data
     */
    public function sendToToken(
        string $deviceToken,
        string $title,
        string $body,
        array $data = [],
    ): FcmSendResult;
}
