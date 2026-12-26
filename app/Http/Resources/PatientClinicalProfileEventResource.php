<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PatientClinicalProfileEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PatientClinicalProfileEvent
 */
class PatientClinicalProfileEventResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $actor = $this->changedBy;

        return [
            'event_id' => $this->event_id,
            'patient_id' => $this->patient_id,
            'changed_fields' => is_array($this->changed_fields) ? array_values($this->changed_fields) : [],
            'old_values' => is_array($this->old_values) ? $this->old_values : [],
            'new_values' => is_array($this->new_values) ? $this->new_values : [],
            'changed_by' => [
                'doctor_id' => $actor?->doctor_id ?? $this->changed_by_doctor_id,
                'full_name' => $actor?->full_name ?? '',
                'is_deactivated' => $actor !== null ? $actor->trashed() : true,
            ],
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
