<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

class RecentClinicalUpdateResource extends ClinicalUpdateResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = parent::toArray($request);
        $patient = $this->patient;

        $data['patient'] = [
            'patient_id' => $patient?->patient_id ?? $this->patient_id,
            'full_name' => $patient?->full_name ?? '',
        ];

        return $data;
    }
}
