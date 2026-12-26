<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Patient;
use App\Services\PatientService;
use App\Support\PatientRules;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Patient
 */
class PatientResource extends JsonResource
{
    /**
     * Disable data wrapping inside the resource itself
     * as our outer envelope handles the wrapping.
     *
     * @var string|null
     */
    public static $wrap = null;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Patient $patient */
        $patient = $this->resource;

        if (! $patient->hasHydratedLatestWeight || ! $patient->hasHydratedLastClinicalProfileEventId) {
            app(PatientService::class)->hydratePatient($patient);
        }

        $responsibleDoctor = null;
        if ($patient->responsible_doctor_id !== null) {
            $doctor = $patient->relationLoaded('responsibleDoctor')
                ? $patient->responsibleDoctor
                : $patient->responsibleDoctor()->first();

            if ($doctor !== null) {
                $responsibleDoctor = [
                    'doctor_id' => $doctor->doctor_id,
                    'full_name' => $doctor->full_name,
                    'is_active' => $doctor->isApproved() && ! $doctor->trashed(),
                ];
            }
        }

        return [
            'patient_id' => $this->patient_id,
            'full_name' => $this->full_name,
            'date_of_birth' => $this->date_of_birth?->format('Y-m-d'),
            'gender' => $this->gender,
            'status' => $this->status ?? 'admitted',
            'admitted_at' => $this->admitted_at?->toIso8601ZuluString(),
            'status_changed_at' => $this->status_changed_at?->toIso8601ZuluString(),
            'transfer_destination' => $this->transfer_destination,
            'status_note' => $this->status_note,
            'file_number' => $this->file_number,
            'bed_number' => $this->bed_number,
            'main_diagnosis' => $this->main_diagnosis,
            'associated_diagnoses' => PatientRules::normalizeStringList($this->associated_diagnoses ?? []),
            'allergy_status' => $this->allergy_status ?? 'unknown',
            'allergies' => PatientRules::normalizeStringList($this->allergies ?? []),
            'responsible_doctor_id' => $this->responsible_doctor_id,
            'responsible_doctor' => $responsibleDoctor,
            'latest_weight' => $patient->hydratedLatestWeight,
            'clinical_profile_last_event_id' => $patient->hydratedLastClinicalProfileEventId,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
