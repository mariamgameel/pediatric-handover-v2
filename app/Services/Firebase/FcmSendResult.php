<?php

declare(strict_types=1);

namespace App\Services\Firebase;

readonly class FcmSendResult
{
    public function __construct(
        public bool $success,
        public bool $tokenInvalid = false,
        public ?string $messageId = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
    ) {
    }

    public static function succeeded(?string $messageId = null): self
    {
        return new self(
            success: true,
            tokenInvalid: false,
            messageId: $messageId,
        );
    }

    public static function failed(
        ?string $errorCode = null,
        ?string $errorMessage = null,
        bool $tokenInvalid = false,
    ): self {
        return new self(
            success: false,
            tokenInvalid: $tokenInvalid,
            errorCode: $errorCode,
            errorMessage: $errorMessage,
        );
    }
}
