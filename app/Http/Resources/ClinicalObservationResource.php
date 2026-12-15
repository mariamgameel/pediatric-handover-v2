<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ClinicalObservation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ClinicalObservation
 */
class ClinicalObservationResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'observation_id' => $this->observation_id,
            'type' => $this->type,
            'value' => round((float) $this->value, 2),
            'unit' => $this->unit,
            'observed_at' => $this->observed_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
