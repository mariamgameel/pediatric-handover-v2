<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Auth;

use App\Jobs\SendPasswordResetCodeJob;
use App\Mail\PasswordResetCodeMail;
use App\Models\Doctor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\TestCase;

class ApiPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const GENERIC_FORGOT_MESSAGE = 'If an eligible account exists for this email, a 6-digit password reset code has been sent.';

    public function test_forgot_password_emails_6_digit_code_stores_hashed_and_reset_revokes_all_tokens(): void
    {
        Mail::fake();

        $doctor = Doctor::factory()->create([
            'email' => 'reset.doc@hospital.local',
            'password' => 'OldPassword1!',
        ]);
        $token1 = $doctor->createToken('iphone', ['doctor'])->plainTextToken;
        $token2 = $doctor->createToken('android', ['doctor'])->plainTextToken;
        $this->assertSame(2, $doctor->tokens()->count());

        $forgotResponse = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'RESET.DOC@HOSPITAL.LOCAL',
        ]);

        $forgotResponse->assertStatus(200);
        $forgotResponse->assertJson([
            'success' => true,
            'message' => self::GENERIC_FORGOT_MESSAGE,
            'data' => null,
        ]);

        $capturedCode = null;
        Mail::assertSent(PasswordResetCodeMail::class, function (PasswordResetCodeMail $mail) use ($doctor, &$capturedCode): bool {
            $capturedCode = $mail->code;
            $rendered = $mail->render();

            return $mail->hasTo($doctor->email)
                && preg_match('/^\d{6}$/', $mail->code) === 1
                && $mail->expiresInMinutes === 15
                && str_contains($rendered, $mail->code)
                && ! str_contains($rendered, 'http://')
                && ! str_contains($rendered, 'https://');
        });

        $this->assertNotNull($capturedCode);

        $record = DB::table('doctor_password_reset_tokens')
            ->where('email', 'reset.doc@hospital.local')
            ->first();

        $this->assertNotNull($record);
        $this->assertNotSame($capturedCode, $record->token);
        $this->assertTrue(Hash::check((string) $capturedCode, (string) $record->token));
        $this->assertSame(0, (int) $record->attempts);
        $this->assertNotNull($record->expires_at);

        // Reset password using the 6-digit code
        $resetResponse = $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'reset.doc@hospital.local',
            'code' => $capturedCode,
            'password' => 'NewResetPass2!',
            'password_confirmation' => 'NewResetPass2!',
        ]);

        $resetResponse->assertStatus(200);
        $resetResponse->assertJson([
            'success' => true,
            'message' => 'Password has been reset successfully. Please log in with your new password.',
            'data' => null,
        ]);

        // Password updated, reset record consumed, all tokens revoked
        $doctor->refresh();
        $this->assertTrue(Hash::check('NewResetPass2!', (string) $doctor->password));
        $this->assertFalse(Hash::check('OldPassword1!', (string) $doctor->password));
        $this->assertSame(0, $doctor->tokens()->count());
        $this->assertDatabaseMissing('doctor_password_reset_tokens', [
            'email' => 'reset.doc@hospital.local',
        ]);

        // Old tokens fail
        $this->withHeader('Authorization', 'Bearer ' . $token1)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $token2)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        // New password works for login
        $this->postJson('/api/v1/auth/login', [
            'email' => 'reset.doc@hospital.local',
            'password' => 'NewResetPass2!',
        ])->assertStatus(200);
    }

    public function test_reset_code_is_single_use_and_cannot_be_reused(): void
    {
        Mail::fake();

        Doctor::factory()->create([
            'email' => 'single.use@hospital.local',
            'password' => 'OldPassword1!',
        ]);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'single.use@hospital.local',
        ])->assertStatus(200);

        $code = null;
        Mail::assertSent(PasswordResetCodeMail::class, function (PasswordResetCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        // First use succeeds
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'single.use@hospital.local',
            'code' => $code,
            'password' => 'NewPassword2!',
            'password_confirmation' => 'NewPassword2!',
        ])->assertStatus(200);

        // Second use fails
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'single.use@hospital.local',
            'code' => $code,
            'password' => 'AnotherPass3!',
            'password_confirmation' => 'AnotherPass3!',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    public function test_requesting_new_code_invalidates_previous_code(): void
    {
        Mail::fake();

        Doctor::factory()->create([
            'email' => 'replace.code@hospital.local',
            'password' => 'OldPassword1!',
        ]);

        $codes = [];
        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'replace.code@hospital.local',
        ])->assertStatus(200);

        Mail::assertSent(PasswordResetCodeMail::class, function (PasswordResetCodeMail $mail) use (&$codes): bool {
            $codes[] = $mail->code;

            return true;
        });

        // Request second code
        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'replace.code@hospital.local',
        ])->assertStatus(200);

        $sent = Mail::sent(PasswordResetCodeMail::class);
        $this->assertCount(2, $sent);
        $firstCode = $sent[0]->code;
        $secondCode = $sent[1]->code;

        if ($firstCode !== $secondCode) {
            // First code no longer works
            $this->postJson('/api/v1/auth/reset-password', [
                'email' => 'replace.code@hospital.local',
                'code' => $firstCode,
                'password' => 'NewPassword2!',
                'password_confirmation' => 'NewPassword2!',
            ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('code');
        }

        // Second code succeeds
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'replace.code@hospital.local',
            'code' => $secondCode,
            'password' => 'NewPassword2!',
            'password_confirmation' => 'NewPassword2!',
        ])->assertStatus(200);
    }

    public function test_expired_reset_code_is_rejected_and_deleted(): void
    {
        Mail::fake();

        Doctor::factory()->create([
            'email' => 'expired.code@hospital.local',
            'password' => 'OldPassword1!',
        ]);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'expired.code@hospital.local',
        ])->assertStatus(200);

        $code = Mail::sent(PasswordResetCodeMail::class)->first()->code;

        // Advance time beyond 15 minutes
        $this->travel(16)->minutes();

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'expired.code@hospital.local',
            'code' => $code,
            'password' => 'NewPassword2!',
            'password_confirmation' => 'NewPassword2!',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $this->assertDatabaseMissing('doctor_password_reset_tokens', [
            'email' => 'expired.code@hospital.local',
        ]);
    }

    public function test_wrong_codes_increment_attempts_and_invalidate_code_after_attempt_limit(): void
    {
        Mail::fake();

        Doctor::factory()->create([
            'email' => 'attempts.doc@hospital.local',
            'password' => 'OldPassword1!',
        ]);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'attempts.doc@hospital.local',
        ])->assertStatus(200);

        $realCode = Mail::sent(PasswordResetCodeMail::class)->first()->code;
        $wrongCode = $realCode === '000000' ? '111111' : '000000';

        // 5 wrong attempts invalidate the code
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/v1/auth/reset-password', [
                'email' => 'attempts.doc@hospital.local',
                'code' => $wrongCode,
                'password' => 'NewPassword2!',
                'password_confirmation' => 'NewPassword2!',
            ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('code');

            if ($i < 5) {
                $row = DB::table('doctor_password_reset_tokens')
                    ->where('email', 'attempts.doc@hospital.local')
                    ->first();
                $this->assertNotNull($row);
                $this->assertSame($i, (int) $row->attempts);
            }
        }

        // After 5th wrong attempt, token row is deleted
        $this->assertDatabaseMissing('doctor_password_reset_tokens', [
            'email' => 'attempts.doc@hospital.local',
        ]);

        // Advance past the 1-minute rate-limit window (still well within the 15-minute code TTL)
        $this->travel(2)->minutes();

        // Even submitting the real code now fails because the code was invalidated
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'attempts.doc@hospital.local',
            'code' => $realCode,
            'password' => 'NewPassword2!',
            'password_confirmation' => 'NewPassword2!',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    public function test_unknown_email_returns_identical_response_and_sends_nothing(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'does.not.exist@hospital.local',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'message' => self::GENERIC_FORGOT_MESSAGE,
            'data' => null,
        ]);

        Mail::assertNothingSent();
        $this->assertDatabaseCount('doctor_password_reset_tokens', 0);

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'does.not.exist@hospital.local',
            'code' => '123456',
            'password' => 'NewPassword2!',
            'password_confirmation' => 'NewPassword2!',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    public function test_google_only_account_returns_identical_response_and_sends_nothing(): void
    {
        Mail::fake();

        $doctor = Doctor::factory()->googleOnly()->create([
            'email' => 'google.only@hospital.local',
        ]);

        $response = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $doctor->email,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'message' => self::GENERIC_FORGOT_MESSAGE,
            'data' => null,
        ]);

        Mail::assertNothingSent();
        $this->assertDatabaseCount('doctor_password_reset_tokens', 0);
    }

    public function test_deactivated_account_returns_identical_response_sends_nothing_and_cannot_reset(): void
    {
        Mail::fake();

        $doctor = Doctor::factory()->create([
            'email' => 'deactivated.doc@hospital.local',
            'password' => 'OldPassword1!',
        ]);
        $doctor->delete();

        $response = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $doctor->email,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'message' => self::GENERIC_FORGOT_MESSAGE,
            'data' => null,
        ]);

        Mail::assertNothingSent();
        $this->assertDatabaseCount('doctor_password_reset_tokens', 0);

        // Also verify: if a doctor is deactivated AFTER receiving a code, reset fails and deletes token
        $activeThenDeactivated = Doctor::factory()->create([
            'email' => 'soon.deact@hospital.local',
            'password' => 'OldPassword1!',
        ]);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $activeThenDeactivated->email,
        ])->assertStatus(200);

        $code = Mail::sent(PasswordResetCodeMail::class)->first()->code;
        $activeThenDeactivated->delete();

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $activeThenDeactivated->email,
            'code' => $code,
            'password' => 'NewPassword2!',
            'password_confirmation' => 'NewPassword2!',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $this->assertDatabaseMissing('doctor_password_reset_tokens', [
            'email' => $activeThenDeactivated->email,
        ]);
    }

    public function test_pending_approval_account_can_reset_password_without_bypassing_admin_approval(): void
    {
        Mail::fake();

        $pendingDoctor = Doctor::factory()->pending()->create([
            'email' => 'pending.reset@hospital.local',
            'password' => 'OldPassword1!',
        ]);
        $pendingDoctor->createToken('stale', ['doctor']);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $pendingDoctor->email,
        ])->assertStatus(200);

        $code = Mail::sent(PasswordResetCodeMail::class)->first()->code;

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $pendingDoctor->email,
            'code' => $code,
            'password' => 'NewPendingPass2!',
            'password_confirmation' => 'NewPendingPass2!',
        ])->assertStatus(200);

        $pendingDoctor->refresh();
        $this->assertTrue(Hash::check('NewPendingPass2!', (string) $pendingDoctor->password));
        $this->assertFalse($pendingDoctor->isApproved());
        $this->assertNull($pendingDoctor->approved_at);
        $this->assertSame(0, $pendingDoctor->tokens()->count());

        // Login with new password is still blocked until admin approves
        $this->postJson('/api/v1/auth/login', [
            'email' => $pendingDoctor->email,
            'password' => 'NewPendingPass2!',
        ])
            ->assertStatus(403)
            ->assertJson(['error' => ['code' => 'account_pending_approval']]);
    }

    public function test_forgot_and_reset_password_validation_and_rate_limiting(): void
    {
        Mail::fake();

        // Array email does not trigger 500
        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => ['array@hospital.local'],
        ])->assertStatus(422);

        // Non-6-digit code fails validation
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'doc@hospital.local',
            'code' => '12345',
            'password' => 'ValidPass123!',
            'password_confirmation' => 'ValidPass123!',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        // Weak password fails validation
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'doc@hospital.local',
            'code' => '123456',
            'password' => 'weak',
            'password_confirmation' => 'weak',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        // Forgot password rate limited after 3 requests for same email
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/forgot-password', [
                'email' => 'throttle.fp@hospital.local',
            ])->assertStatus(200);
        }

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'throttle.fp@hospital.local',
        ])
            ->assertStatus(429)
            ->assertJson(['error' => ['code' => 'too_many_requests']]);

        // Reset password rate limited after 5 requests for same email
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/reset-password', [
                'email' => 'throttle.rp@hospital.local',
                'code' => '123456',
                'password' => 'ValidPass123!',
                'password_confirmation' => 'ValidPass123!',
            ])->assertStatus(422);
        }

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'throttle.rp@hospital.local',
            'code' => '123456',
            'password' => 'ValidPass123!',
            'password_confirmation' => 'ValidPass123!',
        ])
            ->assertStatus(429)
            ->assertJson(['error' => ['code' => 'too_many_requests']]);
    }

    public function test_forgot_password_defers_mail_sending_until_after_http_response(): void
    {
        Bus::fake();
        Mail::fake();

        $eligibleDoctor = Doctor::factory()->create([
            'email' => 'deferred.doc@hospital.local',
            'password' => 'OldPassword1!',
        ]);
        $googleOnlyDoctor = Doctor::factory()->googleOnly()->create([
            'email' => 'deferred.google@hospital.local',
        ]);
        $deactivatedDoctor = Doctor::factory()->create([
            'email' => 'deferred.deact@hospital.local',
            'password' => 'OldPassword1!',
        ]);
        $deactivatedDoctor->delete();

        // Eligible doctor dispatches after response and does not send mail during the request
        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $eligibleDoctor->email,
        ])
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => self::GENERIC_FORGOT_MESSAGE,
                'data' => null,
            ]);

        Mail::assertNothingSent();
        Bus::assertDispatchedAfterResponse(SendPasswordResetCodeJob::class, function (SendPasswordResetCodeJob $job) use ($eligibleDoctor): bool {
            return $job->doctorId === $eligibleDoctor->doctor_id
                && $job->email === $eligibleDoctor->email
                && preg_match('/^\d{6}$/', $job->code) === 1
                && $job->expiresInMinutes === 15;
        });

        // Ineligible accounts do not dispatch any after-response mail job
        foreach (['unknown.deferred@hospital.local', $googleOnlyDoctor->email, $deactivatedDoctor->email] as $email) {
            $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])
                ->assertStatus(200)
                ->assertJson([
                    'success' => true,
                    'message' => self::GENERIC_FORGOT_MESSAGE,
                    'data' => null,
                ]);
        }

        Bus::assertDispatchedAfterResponseTimes(SendPasswordResetCodeJob::class, 1);
        Mail::assertNothingSent();
    }

    public function test_failing_mailer_does_not_change_response_and_logs_without_code(): void
    {
        $doctor = Doctor::factory()->create([
            'email' => 'mail.failure@hospital.local',
            'password' => 'OldPassword1!',
        ]);

        $capturedCode = null;
        $pendingMail = Mockery::mock(PendingMail::class);
        $pendingMail->shouldReceive('send')
            ->once()
            ->with(Mockery::on(function (PasswordResetCodeMail $mail) use (&$capturedCode): bool {
                $capturedCode = $mail->code;

                return true;
            }))
            ->andReturnUsing(function (PasswordResetCodeMail $mail): never {
                throw new RuntimeException('SMTP transport failed while delivering code ' . $mail->code);
            });

        Mail::shouldReceive('to')
            ->once()
            ->with($doctor->email)
            ->andReturn($pendingMail);

        $auditLogger = Mockery::mock(LoggerInterface::class);
        $auditLogger->shouldReceive('info')
            ->once()
            ->with('auth.password_reset.requested', Mockery::type('array'));
        $auditLogger->shouldReceive('error')
            ->once()
            ->with('auth.password_reset.mail_failed', Mockery::on(function (array $context) use ($doctor, &$capturedCode): bool {
                $serialized = (string) json_encode($context);

                return ($context['doctor_id'] ?? null) === $doctor->doctor_id
                    && ($context['exception'] ?? null) === RuntimeException::class
                    && ($capturedCode === null || ! str_contains($serialized, $capturedCode));
            }));

        Log::shouldReceive('channel')
            ->with('audit')
            ->andReturn($auditLogger);

        Log::shouldReceive('error')
            ->once()
            ->with('Failed to send password reset code email.', Mockery::on(function (array $context) use ($doctor, &$capturedCode): bool {
                $serialized = (string) json_encode($context);

                return ($context['doctor_id'] ?? null) === $doctor->doctor_id
                    && ($context['exception'] ?? null) === RuntimeException::class
                    && str_contains((string) ($context['error'] ?? ''), '[REDACTED]')
                    && ($capturedCode === null || ! str_contains($serialized, $capturedCode));
            }));

        $response = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $doctor->email,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'message' => self::GENERIC_FORGOT_MESSAGE,
            'data' => null,
        ]);
    }
}
