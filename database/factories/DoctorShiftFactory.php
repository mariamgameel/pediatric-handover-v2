<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Doctor;
use App\Models\DoctorShift;
use App\Support\HospitalShiftTime;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DoctorShift>
 */
class DoctorShiftFactory extends Factory
{
    protected $model = DoctorShift::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $date = now(HospitalShiftTime::timezoneName())->addDays(fake()->numberBetween(1, 14))->format('Y-m-d');
        $resolved = HospitalShiftTime::resolvePresetForDate($date, 'morning');

        return [
            'doctor_id' => Doctor::factory(),
            'starts_at' => $resolved['starts_at'],
            'ends_at' => $resolved['ends_at'],
            'type' => 'morning',
            'notes' => null,
            'series_id' => null,
            'created_by' => Doctor::factory()->admin(),
        ];
    }
}
