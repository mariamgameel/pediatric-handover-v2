<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Devices;

use App\Models\Doctor;
use App\Models\DoctorDeviceToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeviceTokenTest extends TestCase
{
    use RefreshDatabase;

    private const VALID_TOKEN_A = 'fcm_android_token_abcdefghijklmnopqrstuvwxyz_1234567890';

    private const VALID_TOKEN_B = 'fcm_ios_token_zyxwvutsrqponmlkjihgfedcba_0987654321';

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/v1/devices/tokens')->assertStatus(401);
        $this->postJson('/api/v1/devices/tokens', [
            'token' => self::VALID_TOKEN_A,
            'platform' => 'android',
        ])->assertStatus(401);
        $this->deleteJson('/api/v1/devices/tokens', [
            'token' => self::VALID_TOKEN_A,
        ])->assertStatus(401);
    }

    public function test_doctor_can_register_list_and_unregister_device_tokens(): void
    {
        $doctor = Doctor::factory()->create();
        Sanctum::actingAs($doctor, ['doctor']);

        $registerResponse = $this->postJson('/api/v1/devices/tokens', [
            'token' => self::VALID_TOKEN_A,
            'platform' => 'Android',
            'device_name' => 'Ward Pixel 8',
        ]);

        $registerResponse->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Device registered for push notifications.',
                'data' => [
                    'device' => [
                        'platform' => 'android',
                        'device_name' => 'Ward Pixel 8',
                    ],
                ],
            ]);

        // Raw token must never be echoed back in API responses
        $registerResponse->assertDontSee(self::VALID_TOKEN_A);

        $this->assertDatabaseHas('doctor_device_tokens', [
            'doctor_id' => $doctor->doctor_id,
            'token_hash' => DoctorDeviceToken::hashToken(self::VALID_TOKEN_A),
            'platform' => 'android',
            'device_name' => 'Ward Pixel 8',
        ]);

        // List devices only returns own devices and hides raw tokens
        $otherDoctor = Doctor::factory()->create();
        DoctorDeviceToken::factory()->create([
            'doctor_id' => $otherDoctor->doctor_id,
            'token' => self::VALID_TOKEN_B,
            'token_hash' => DoctorDeviceToken::hashToken(self::VALID_TOKEN_B),
            'platform' => 'ios',
            'device_name' => 'Other Doctor iPhone',
        ]);

        $listResponse = $this->getJson('/api/v1/devices/tokens');
        $listResponse->assertStatus(200)
            ->assertJsonCount(1, 'data.devices')
            ->assertJsonPath('data.devices.0.device_name', 'Ward Pixel 8')
            ->assertDontSee(self::VALID_TOKEN_A)
            ->assertDontSee('Other Doctor iPhone');

        // Unregistering another doctor's token does NOT delete it
        $this->deleteJson('/api/v1/devices/tokens', [
            'token' => self::VALID_TOKEN_B,
        ])->assertStatus(200);

        $this->assertDatabaseHas('doctor_device_tokens', [
            'doctor_id' => $otherDoctor->doctor_id,
            'token_hash' => DoctorDeviceToken::hashToken(self::VALID_TOKEN_B),
        ]);

        // Unregistering own token deletes it
        $this->deleteJson('/api/v1/devices/tokens', [
            'token' => self::VALID_TOKEN_A,
        ])->assertStatus(200);

        $this->assertDatabaseMissing('doctor_device_tokens', [
            'token_hash' => DoctorDeviceToken::hashToken(self::VALID_TOKEN_A),
        ]);
    }

    public function test_registering_existing_token_transfers_ownership_on_shared_device(): void
    {
        $doctorA = Doctor::factory()->create();
        $doctorB = Doctor::factory()->create();

        DoctorDeviceToken::factory()->create([
            'doctor_id' => $doctorA->doctor_id,
            'token' => self::VALID_TOKEN_A,
            'token_hash' => DoctorDeviceToken::hashToken(self::VALID_TOKEN_A),
            'platform' => 'android',
            'device_name' => 'Shared NICU Tablet',
        ]);

        Sanctum::actingAs($doctorB, ['doctor']);

        $this->postJson('/api/v1/devices/tokens', [
            'token' => self::VALID_TOKEN_A,
            'platform' => 'android',
            'device_name' => 'Shared NICU Tablet',
        ])->assertStatus(200);

        $this->assertDatabaseCount('doctor_device_tokens', 1);
        $this->assertDatabaseHas('doctor_device_tokens', [
            'doctor_id' => $doctorB->doctor_id,
            'token_hash' => DoctorDeviceToken::hashToken(self::VALID_TOKEN_A),
        ]);
    }

    public function test_invalid_platform_or_short_token_fails_validation(): void
    {
        $doctor = Doctor::factory()->create();
        Sanctum::actingAs($doctor, ['doctor']);

        $this->postJson('/api/v1/devices/tokens', [
            'token' => 'short',
            'platform' => 'windows_phone',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['token', 'platform']);
    }

    public function test_logout_logout_all_and_soft_delete_clean_up_device_tokens(): void
    {
        $doctor = Doctor::factory()->create();
        $bearerA = $doctor->createToken('phone-a', ['doctor'])->plainTextToken;

        DoctorDeviceToken::factory()->create([
            'doctor_id' => $doctor->doctor_id,
            'token' => self::VALID_TOKEN_A,
            'token_hash' => DoctorDeviceToken::hashToken(self::VALID_TOKEN_A),
            'platform' => 'android',
        ]);
        DoctorDeviceToken::factory()->create([
            'doctor_id' => $doctor->doctor_id,
            'token' => self::VALID_TOKEN_B,
            'token_hash' => DoctorDeviceToken::hashToken(self::VALID_TOKEN_B),
            'platform' => 'ios',
        ]);

        // Logout with optional device_token removes only that token
        $this->withHeader('Authorization', 'Bearer ' . $bearerA)
            ->postJson('/api/v1/auth/logout', [
                'device_token' => self::VALID_TOKEN_A,
            ])->assertStatus(200);

        $this->assertDatabaseMissing('doctor_device_tokens', [
            'token_hash' => DoctorDeviceToken::hashToken(self::VALID_TOKEN_A),
        ]);
        $this->assertDatabaseHas('doctor_device_tokens', [
            'token_hash' => DoctorDeviceToken::hashToken(self::VALID_TOKEN_B),
        ]);

        // Logout-all removes all remaining device tokens
        $bearerB = $doctor->createToken('phone-b', ['doctor'])->plainTextToken;
        $this->withHeader('Authorization', 'Bearer ' . $bearerB)
            ->postJson('/api/v1/auth/logout-all')
            ->assertStatus(200);

        $this->assertDatabaseCount('doctor_device_tokens', 0);

        // Soft-deleting a doctor also purges any device tokens
        DoctorDeviceToken::factory()->create([
            'doctor_id' => $doctor->doctor_id,
            'token' => self::VALID_TOKEN_A,
            'token_hash' => DoctorDeviceToken::hashToken(self::VALID_TOKEN_A),
            'platform' => 'android',
        ]);

        $doctor->delete();
        $this->assertDatabaseCount('doctor_device_tokens', 0);
    }
}
