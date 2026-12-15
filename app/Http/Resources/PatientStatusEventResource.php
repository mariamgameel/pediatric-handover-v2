<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PatientStatusEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PatientStatusEvent
 */
class PatientStatusEventResource extends JsonResource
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
            'from_status' => $this->from_status,
            'to_status' => $this->to_status,
            'effective_at' => $this->effective_at?->toIso8601ZuluString(),
            'destination' => $this->destination,
            'note' => $this->note,
            'changed_by' => [
                'doctor_id' => $actor?->doctor_id ?? $this->changed_by_doctor_id,
                'full_name' => $actor?->full_name ?? '',
                'is_deactivated' => $actor !== null ? $actor->trashed() : true,
            ],
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
