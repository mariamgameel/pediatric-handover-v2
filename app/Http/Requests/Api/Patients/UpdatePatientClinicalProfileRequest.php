<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Patients;

use App\Models\Patient;
use App\Support\PatientRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class UpdatePatientClinicalProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        $doctor = $this->user();
        if ($doctor === null) {
            return false;
        }

        $patientId = (string) $this->route('patient_id');
        $patient = Patient::find($patientId);

        return Gate::forUser($doctor)->allows('updateClinicalProfile', $patient ?? Patient::class);
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        if (is_string($this->input('last_event_id'))) {
            $trimmed = trim($this->input('last_event_id'));
            $updates['last_event_id'] = $trimmed !== '' ? $trimmed : null;
        }

        foreach (['file_number', 'bed_number', 'main_diagnosis', 'responsible_doctor_id'] as $field) {
            if (is_string($this->input($field))) {
                $trimmed = trim($this->input($field));
                $updates[$field] = $trimmed !== '' ? $trimmed : null;
            }
        }

        if (is_string($this->input('allergy_status'))) {
            $updates['allergy_status'] = strtolower(trim($this->input('allergy_status')));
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
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $patientId = (string) $this->route('patient_id');

        return array_merge([
            'last_event_id' => ['present', 'nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}$/'],
            'patient_id' => ['prohibited'],
            'full_name' => ['prohibited'],
            'date_of_birth' => ['prohibited'],
            'gender' => ['prohibited'],
        ], PatientRules::clinicalProfileRules(ignorePatientId: $patientId, allowNullableAllergyStatus: false));
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // Stateless cross-field sanity checks only.
            // Stateful allergy-transition rules (e.g., requiring explicit allergies: [] when
            // leaving has_allergies) and active-doctor verification are enforced inside the
            // locked transaction in PatientService::updateClinicalProfile() AFTER checking
            // last_event_id staleness, so stale concurrent edits always return 409.
            if ($this->exists('allergy_status') && $this->exists('allergies')) {
                $status = $this->input('allergy_status');
                $rawAllergies = $this->input('allergies');

                if (is_string($status) && is_array($rawAllergies)) {
                    $normalizedAllergies = PatientRules::normalizeStringList($rawAllergies);

                    if ($status === 'has_allergies' && $normalizedAllergies === []) {
                        $validator->errors()->add(
                            'allergies',
                            'At least one allergy is required when allergy_status is has_allergies.'
                        );
                    } elseif (in_array($status, ['unknown', 'none_known'], true) && $normalizedAllergies !== []) {
                        $validator->errors()->add(
                            'allergies',
                            'Allergies must be empty unless allergy_status is has_allergies.'
                        );
                    }
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'last_event_id.present' => 'The last_event_id field must be provided (use null if no clinical profile history exists yet).',
            'last_event_id.regex' => 'The last_event_id must be a valid ULID.',
            'patient_id.prohibited' => 'Demographic fields cannot be edited through the clinical profile endpoint.',
            'full_name.prohibited' => 'Demographic fields can only be edited by an administrator.',
            'date_of_birth.prohibited' => 'Demographic fields can only be edited by an administrator.',
            'gender.prohibited' => 'Demographic fields can only be edited by an administrator.',
        ];
    }
}
