<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Doctor;
use App\Models\DoctorDeviceToken;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DoctorDeviceToken>
 */
class DoctorDeviceTokenFactory extends Factory
{
    protected $model = DoctorDeviceToken::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $rawToken = 'fcm_' . Str::random(120);

        return [
            'doctor_id' => Doctor::factory(),
            'token' => $rawToken,
            'token_hash' => DoctorDeviceToken::hashToken($rawToken),
            'platform' => fake()->randomElement(DoctorDeviceToken::PLATFORMS),
            'device_name' => fake()->randomElement(['iPhone 15', 'Pixel 8', 'Ward Tablet', null]),
            'last_used_at' => now(),
        ];
    }
}
