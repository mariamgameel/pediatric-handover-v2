<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Profile;

use App\Models\Doctor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Mockery;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

class ApiChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_request_returns_401(): void
    {
        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'OldPassword1!',
            'password' => 'NewPassword1!',
            'password_confirmation' => 'NewPassword1!',
        ])
            ->assertStatus(401)
            ->assertJson([
                'success' => false,
                'error' => ['code' => 'unauthenticated'],
            ]);
    }

    public function test_soft_deleted_doctor_returns_401(): void
    {
        $doctor = Doctor::factory()->create([
            'password' => 'OldPassword1!',
        ]);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;
        $doctor->delete();

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'OldPassword1!',
                'password' => 'NewPassword1!',
                'password_confirmation' => 'NewPassword1!',
            ])
            ->assertStatus(401);
    }

    public function test_pending_doctor_returns_403_account_pending_approval(): void
    {
        $doctor = Doctor::factory()->pending()->create([
            'password' => 'OldPassword1!',
        ]);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'OldPassword1!',
                'password' => 'NewPassword1!',
                'password_confirmation' => 'NewPassword1!',
            ])
            ->assertStatus(403)
            ->assertJson([
                'success' => false,
                'error' => ['code' => 'account_pending_approval'],
            ]);
    }

    public function test_doctor_can_change_password_keeps_current_token_revokes_others_and_writes_audit_log(): void
    {
        $doctor = Doctor::factory()->create([
            'email' => 'change.pw@hospital.local',
            'password' => 'OldPassword1!',
        ]);

        $currentToken = $doctor->createToken('current-device', ['doctor'])->plainTextToken;
        $otherToken1 = $doctor->createToken('other-device-1', ['doctor'])->plainTextToken;
        $otherToken2 = $doctor->createToken('other-device-2', ['doctor'])->plainTextToken;

        $auditLogger = Mockery::mock(LoggerInterface::class);
        $auditLogger->shouldReceive('info')
            ->once()
            ->with('profile.password.changed', Mockery::on(function (array $context) use ($doctor): bool {
                $serialized = json_encode($context);

                return ($context['doctor_id'] ?? null) === $doctor->doctor_id
                    && isset($context['ip'])
                    && is_string($serialized)
                    && ! str_contains($serialized, 'OldPassword1!')
                    && ! str_contains($serialized, 'NewStrongPass2!');
            }));

        Log::shouldReceive('channel')
            ->with('audit')
            ->andReturn($auditLogger);

        $response = $this->withHeader('Authorization', 'Bearer ' . $currentToken)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'OldPassword1!',
                'password' => 'NewStrongPass2!',
                'password_confirmation' => 'NewStrongPass2!',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'message' => 'Password changed successfully.',
            'data' => null,
        ]);

        $doctor->refresh();
        $this->assertTrue(Hash::check('NewStrongPass2!', (string) $doctor->password));
        $this->assertFalse(Hash::check('OldPassword1!', (string) $doctor->password));

        // Only current token remains
        $this->assertSame(1, $doctor->tokens()->count());

        // Current token still works
        $this->withHeader('Authorization', 'Bearer ' . $currentToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(200);

        // Other tokens are revoked
        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $otherToken1)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $otherToken2)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }

    public function test_wrong_current_password_returns_422_and_preserves_password_and_tokens(): void
    {
        $doctor = Doctor::factory()->create([
            'password' => 'OldPassword1!',
        ]);
        $currentToken = $doctor->createToken('current-device', ['doctor'])->plainTextToken;
        $doctor->createToken('other-device', ['doctor']);

        $this->withHeader('Authorization', 'Bearer ' . $currentToken)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'WrongPassword1!',
                'password' => 'NewStrongPass2!',
                'password_confirmation' => 'NewStrongPass2!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $doctor->refresh();
        $this->assertTrue(Hash::check('OldPassword1!', (string) $doctor->password));
        $this->assertSame(2, $doctor->tokens()->count());
    }

    public function test_missing_current_password_returns_422(): void
    {
        $doctor = Doctor::factory()->create([
            'password' => 'OldPassword1!',
        ]);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/profile/password', [
                'password' => 'NewStrongPass2!',
                'password_confirmation' => 'NewStrongPass2!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');
    }

    public function test_reusing_current_password_is_rejected_with_422(): void
    {
        $doctor = Doctor::factory()->create([
            'password' => 'SamePassword1!',
        ]);
        $currentToken = $doctor->createToken('current-device', ['doctor'])->plainTextToken;
        $doctor->createToken('other-device', ['doctor']);

        $this->withHeader('Authorization', 'Bearer ' . $currentToken)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'SamePassword1!',
                'password' => 'SamePassword1!',
                'password_confirmation' => 'SamePassword1!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertSame(2, $doctor->tokens()->count());
    }

    public function test_weak_or_unconfirmed_new_password_returns_422(): void
    {
        $doctor = Doctor::factory()->create([
            'password' => 'OldPassword1!',
        ]);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;

        // Too short (< 10 chars)
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'OldPassword1!',
                'password' => 'Short1A',
                'password_confirmation' => 'Short1A',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        // Missing number
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'OldPassword1!',
                'password' => 'NoNumbersHere!',
                'password_confirmation' => 'NoNumbersHere!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        // Confirmation mismatch
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'OldPassword1!',
                'password' => 'ValidNewPass1!',
                'password_confirmation' => 'DifferentPass1!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    public function test_google_only_account_cannot_change_password_and_returns_403(): void
    {
        $doctor = Doctor::factory()->googleOnly()->create();
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/profile/password', [
                'password' => 'NewStrongPass2!',
                'password_confirmation' => 'NewStrongPass2!',
            ])
            ->assertStatus(403)
            ->assertJson([
                'success' => false,
                'message' => 'Password cannot be changed for accounts that sign in only with Google.',
                'error' => [
                    'code' => 'password_change_not_allowed',
                ],
            ]);

        $doctor->refresh();
        $this->assertNull($doctor->password);
    }

    public function test_hybrid_google_and_password_account_can_change_password(): void
    {
        $doctor = Doctor::factory()->create([
            'password' => 'OldPassword1!',
            'google_id' => 'google-sub-hybrid',
        ]);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'OldPassword1!',
                'password' => 'NewHybridPass2!',
                'password_confirmation' => 'NewHybridPass2!',
            ])
            ->assertStatus(200);

        $doctor->refresh();
        $this->assertTrue(Hash::check('NewHybridPass2!', (string) $doctor->password));
        $this->assertSame('google-sub-hybrid', $doctor->google_id);
    }

    public function test_change_password_endpoint_is_rate_limited_after_5_attempts(): void
    {
        $doctor = Doctor::factory()->create([
            'password' => 'OldPassword1!',
        ]);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;

        for ($i = 0; $i < 5; $i++) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->putJson('/api/v1/profile/password', [
                    'current_password' => 'WrongPassword1!',
                    'password' => 'NewStrongPass2!',
                    'password_confirmation' => 'NewStrongPass2!',
                ])
                ->assertStatus(422);
        }

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'OldPassword1!',
                'password' => 'NewStrongPass2!',
                'password_confirmation' => 'NewStrongPass2!',
            ])
            ->assertStatus(429)
            ->assertJson([
                'success' => false,
                'error' => ['code' => 'too_many_requests'],
            ]);
    }
}
