<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PasswordResetCodeMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $code,
        public readonly int $expiresInMinutes,
        public readonly string $doctorName = '',
    ) {
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your Password Reset Code - ' . (string) config('app.name', 'Pediatric Handover System'),
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        $greeting = $this->doctorName !== '' ? 'Hello ' . e($this->doctorName) . ',' : 'Hello,';
        $appName = e((string) config('app.name', 'Pediatric Handover System'));
        $code = e($this->code);
        $minutes = $this->expiresInMinutes;

        $html = <<<HTML
<!doctype html>
<html lang="en">
<body style="font-family: Arial, sans-serif; color: #1f2937; line-height: 1.5;">
    <p>{$greeting}</p>
    <p>Use the 6-digit verification code below in the {$appName} app to reset your password:</p>
    <p style="font-size: 28px; font-weight: bold; letter-spacing: 6px; margin: 20px 0;">{$code}</p>
    <p>This code expires in {$minutes} minutes and can only be used once.</p>
    <p>If you did not request a password reset, you can safely ignore this email.</p>
</body>
</html>
HTML;

        return new Content(
            htmlString: $html,
        );
    }
}
