<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\PasswordResetCodeMail;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendPasswordResetCodeJob
{
    use Dispatchable;

    private bool $handled = false;

    public function __construct(
        public readonly string $doctorId,
        public readonly string $email,
        public readonly string $doctorName,
        public readonly string $code,
        public readonly int $expiresInMinutes,
    ) {
    }

    /**
     * Send the password reset code email after the HTTP response has been sent.
     */
    public function handle(): void
    {
        if ($this->handled) {
            return;
        }

        $this->handled = true;

        try {
            Mail::to($this->email)->send(new PasswordResetCodeMail(
                code: $this->code,
                expiresInMinutes: $this->expiresInMinutes,
                doctorName: $this->doctorName,
            ));
        } catch (Throwable $e) {
            $emailHash = hash('sha256', strtolower(trim($this->email)));
            $sanitizedError = str_replace($this->code, '[REDACTED]', $e->getMessage());

            Log::error('Failed to send password reset code email.', [
                'doctor_id' => $this->doctorId,
                'email_hash' => $emailHash,
                'exception' => $e::class,
                'error' => $sanitizedError,
            ]);

            Log::channel('audit')->error('auth.password_reset.mail_failed', [
                'doctor_id' => $this->doctorId,
                'email_hash' => $emailHash,
                'exception' => $e::class,
            ]);
        }
    }
}
