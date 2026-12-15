<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Patients;

use App\Models\Patient;
use App\Support\IsoTimestamp;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Throwable;

class ChangePatientStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $doctor = $this->user();
        if ($doctor === null) {
            return false;
        }

        $patientId = (string) $this->route('patient_id');
        $patient = Patient::find($patientId);

        return Gate::forUser($doctor)->allows('changeStatus', $patient ?? Patient::class);
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        if (is_string($this->input('status'))) {
            $updates['status'] = strtolower(trim($this->input('status')));
        }

        if (is_string($this->input('transfer_destination'))) {
            $trimmed = trim($this->input('transfer_destination'));
            $updates['transfer_destination'] = $trimmed !== '' ? $trimmed : null;
        }

        if (is_string($this->input('status_note'))) {
            $trimmed = trim($this->input('status_note'));
            $updates['status_note'] = $trimmed !== '' ? $trimmed : null;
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
        /** @var list<string> $allowedStatuses */
        $allowedStatuses = config('hospital.patient_statuses', ['admitted', 'transferred', 'discharged']);

        return [
            'status' => ['required', 'string', Rule::in($allowedStatuses)],
            'effective_at' => ['sometimes', 'nullable', 'date'],
            'transfer_destination' => ['required_if:status,transferred', 'nullable', 'string', 'max:255'],
            'status_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $effectiveAt = $this->input('effective_at');
            if (is_string($effectiveAt) && trim($effectiveAt) !== '') {
                if (! IsoTimestamp::hasExplicitTimezone($effectiveAt)) {
                    $validator->errors()->add(
                        'effective_at',
                        IsoTimestamp::TIMEZONE_ERROR_MESSAGE
                    );
                } else {
                    try {
                        $parsed = IsoTimestamp::parseToUtcSecond($effectiveAt);
                        if ($parsed->isAfter(now()->utc()->addMinutes(5))) {
                            $validator->errors()->add(
                                'effective_at',
                                'The effective date/time cannot be in the future.'
                            );
                        }
                        if ($parsed->year < 1900) {
                            $validator->errors()->add(
                                'effective_at',
                                'The effective date/time is out of valid range.'
                            );
                        }
                    } catch (Throwable) {
                        $validator->errors()->add(
                            'effective_at',
                            IsoTimestamp::TIMEZONE_ERROR_MESSAGE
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
            'transfer_destination.required_if' => 'A transfer destination is required when marking a patient as transferred.',
        ];
    }
}
