<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Patients;

use App\Models\Doctor;
use App\Models\Patient;
use App\Support\PatientRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class StorePatientRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $doctor = $this->user();

        return $doctor !== null && Gate::forUser($doctor)->allows('create', Patient::class);
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        foreach (['file_number', 'bed_number', 'main_diagnosis', 'responsible_doctor_id'] as $field) {
            if (is_string($this->input($field))) {
                $trimmed = trim($this->input($field));
                $updates[$field] = $trimmed !== '' ? $trimmed : null;
            }
        }

        if (is_string($this->input('allergy_status'))) {
            $trimmed = strtolower(trim($this->input('allergy_status')));
            $updates['allergy_status'] = $trimmed !== '' ? $trimmed : null;
        }

        foreach (['associated_diagnoses', 'allergies'] as $listField) {
            if (is_array($this->input($listField))) {
                $updates[$listField] = array_values(array_map(
                    static fn (mixed $item): mixed => is_string($item) ? trim($item) : $item,
                    $this->input($listField),
                ));
            }
        }

        if ($updates !== []) {
            $this->merge($updates);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return PatientRules::rulesForCreate();
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $rawStatus = $this->input('allergy_status');
            $effectiveStatus = is_string($rawStatus) && $rawStatus !== '' ? $rawStatus : 'unknown';

            $rawAllergies = $this->input('allergies');
            $normalizedAllergies = is_array($rawAllergies)
                ? PatientRules::normalizeStringList($rawAllergies)
                : [];

            if ($effectiveStatus === 'has_allergies' && $normalizedAllergies === []) {
                $validator->errors()->add(
                    'allergies',
                    'At least one allergy is required when allergy_status is has_allergies.'
                );
            }

            if ($effectiveStatus !== 'has_allergies' && $normalizedAllergies !== []) {
                $validator->errors()->add(
                    'allergies',
                    'Allergies must be empty unless allergy_status is has_allergies.'
                );
            }

            $responsibleDoctorId = $this->input('responsible_doctor_id');
            if (is_string($responsibleDoctorId) && $responsibleDoctorId !== '') {
                $isActiveDoctor = Doctor::query()
                    ->where('doctor_id', $responsibleDoctorId)
                    ->whereNotNull('approved_at')
                    ->whereNull('deleted_at')
                    ->exists();

                if (! $isActiveDoctor) {
                    $validator->errors()->add(
                        'responsible_doctor_id',
                        'The selected responsible doctor must be an active approved doctor.'
                    );
                }
            }
        });
    }
}
