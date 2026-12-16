<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Shifts;

use App\Models\DoctorShift;
use App\Support\HospitalShiftTime;
use App\Support\IsoTimestamp;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];
        foreach (['doctor_id', 'type', 'date', 'starts_at', 'ends_at', 'local_starts_at', 'local_ends_at'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $trimmed = trim($this->input($field));
                $merged[$field] = $trimmed !== '' ? $trimmed : null;
            }
        }

        if ($this->has('notes') && is_string($this->input('notes'))) {
            $trimmed = trim($this->input('notes'));
            $merged['notes'] = $trimmed !== '' ? $trimmed : null;
        }

        if (isset($merged['type']) && is_string($merged['type'])) {
            $merged['type'] = strtolower($merged['type']);
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $doctorIdLength = (int) config('hospital.doctor_id_max_length', 64);

        return [
            'doctor_id' => ['sometimes', 'required', 'string', 'max:' . $doctorIdLength],
            'type' => ['sometimes', 'required', 'string', Rule::in(DoctorShift::TYPES)],
            'date' => ['sometimes', 'nullable', 'string', 'regex:/^\d{4}-\d{2}-\d{2}$/'],
            'starts_at' => ['sometimes', 'nullable', 'string', 'max:64'],
            'ends_at' => ['sometimes', 'nullable', 'string', 'max:64'],
            'local_starts_at' => ['sometimes', 'nullable', 'string', 'max:32'],
            'local_ends_at' => ['sometimes', 'nullable', 'string', 'max:32'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $updatableKeys = ['doctor_id', 'type', 'date', 'starts_at', 'ends_at', 'local_starts_at', 'local_ends_at', 'notes'];
            $hasAnyField = false;
            foreach ($updatableKeys as $key) {
                if ($this->exists($key)) {
                    $hasAnyField = true;
                    break;
                }
            }

            if (! $hasAnyField) {
                $v->errors()->add('doctor_id', 'Provide at least one field to update.');

                return;
            }

            $hasExplicit = $this->input('starts_at') !== null || $this->input('ends_at') !== null;
            $hasLocal = $this->input('local_starts_at') !== null || $this->input('local_ends_at') !== null;
            $hasDate = $this->input('date') !== null;

            $modes = ($hasExplicit ? 1 : 0) + ($hasLocal ? 1 : 0) + ($hasDate ? 1 : 0);
            if ($modes > 1) {
                $v->errors()->add('starts_at', 'Specify only one time format: explicit starts_at/ends_at, local_starts_at/local_ends_at, or preset date.');

                return;
            }

            if ($hasExplicit) {
                if ($this->input('starts_at') !== null && ! IsoTimestamp::hasExplicitTimezone((string) $this->input('starts_at'))) {
                    $v->errors()->add('starts_at', IsoTimestamp::TIMEZONE_ERROR_MESSAGE);
                }
                if ($this->input('ends_at') !== null && ! IsoTimestamp::hasExplicitTimezone((string) $this->input('ends_at'))) {
                    $v->errors()->add('ends_at', IsoTimestamp::TIMEZONE_ERROR_MESSAGE);
                }
            }

            if ($hasLocal) {
                if ($this->input('local_starts_at') === null || $this->input('local_ends_at') === null) {
                    $v->errors()->add('local_starts_at', 'Both local_starts_at and local_ends_at must be provided together.');
                } else {
                    if (! HospitalShiftTime::isLocalDateTime((string) $this->input('local_starts_at'))) {
                        $v->errors()->add('local_starts_at', 'The local_starts_at must match YYYY-MM-DDTHH:MM(:SS) format.');
                    }
                    if (! HospitalShiftTime::isLocalDateTime((string) $this->input('local_ends_at'))) {
                        $v->errors()->add('local_ends_at', 'The local_ends_at must match YYYY-MM-DDTHH:MM(:SS) format.');
                    }
                }
            }
        });
    }
}
