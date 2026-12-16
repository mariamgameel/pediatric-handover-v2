<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\DoctorShift;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DoctorShift
 */
class DoctorShiftResource extends JsonResource
{
    /**
     * @var string|null
     */
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $startsAt = $this->starts_at?->copy()->utc();
        $endsAt = $this->ends_at?->copy()->utc();
        $durationMinutes = ($startsAt !== null && $endsAt !== null)
            ? (int) round(($endsAt->getTimestamp() - $startsAt->getTimestamp()) / 60)
            : 0;

        $doctor = $this->relationLoaded('doctor') ? $this->doctor : null;

        return [
            'id' => $this->id,
            'doctor_id' => $this->doctor_id,
            'doctor' => $doctor !== null ? [
                'doctor_id' => $doctor->doctor_id,
                'full_name' => $doctor->full_name,
                'is_deactivated' => $doctor->trashed(),
                'deleted_at' => $doctor->deleted_at?->copy()->utc()->toIso8601ZuluString(),
            ] : null,
            'starts_at' => $startsAt?->toIso8601ZuluString(),
            'ends_at' => $endsAt?->toIso8601ZuluString(),
            'duration_minutes' => $durationMinutes,
            'type' => $this->type,
            'notes' => $this->notes,
            'series_id' => $this->series_id,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->copy()->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->copy()->utc()->toIso8601ZuluString(),
        ];
    }
}
