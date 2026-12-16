<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Shifts;

use App\Models\DoctorShift;
use App\Support\HospitalShiftTime;
use App\Support\IsoTimestamp;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];
        foreach (['doctor_id', 'type', 'date', 'starts_at', 'ends_at', 'local_starts_at', 'local_ends_at', 'notes'] as $field) {
            if (is_string($this->input($field))) {
                $trimmed = trim($this->input($field));
                $merged[$field] = $trimmed !== '' ? $trimmed : null;
            }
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
            'doctor_id' => ['required', 'string', 'max:' . $doctorIdLength],
            'type' => ['required', 'string', Rule::in(DoctorShift::TYPES)],
            'date' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}-\d{2}$/'],
            'starts_at' => ['nullable', 'string', 'max:64'],
            'ends_at' => ['nullable', 'string', 'max:64'],
            'local_starts_at' => ['nullable', 'string', 'max:32'],
            'local_ends_at' => ['nullable', 'string', 'max:32'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $type = (string) $this->input('type');
            $date = $this->input('date');
            $startsAt = $this->input('starts_at');
            $endsAt = $this->input('ends_at');
            $localStartsAt = $this->input('local_starts_at');
            $localEndsAt = $this->input('local_ends_at');

            $hasExplicit = $startsAt !== null || $endsAt !== null;
            $hasLocal = $localStartsAt !== null || $localEndsAt !== null;
            $hasDate = $date !== null;

            $modes = ($hasExplicit ? 1 : 0) + ($hasLocal ? 1 : 0) + ($hasDate ? 1 : 0);
            if ($modes === 0) {
                $v->errors()->add('starts_at', 'Provide either starts_at and ends_at, local_starts_at and local_ends_at, or a preset date.');

                return;
            }

            if ($modes > 1) {
                $v->errors()->add('starts_at', 'Specify only one time format: explicit starts_at/ends_at, local_starts_at/local_ends_at, or preset date.');

                return;
            }

            if ($hasDate) {
                if ($type === 'custom') {
                    $v->errors()->add('date', 'Custom shifts require explicit starts_at/ends_at or local_starts_at/local_ends_at.');
                }

                return;
            }

            if ($hasExplicit) {
                if ($startsAt === null) {
                    $v->errors()->add('starts_at', 'The starts_at field is required.');
                } elseif (! IsoTimestamp::hasExplicitTimezone((string) $startsAt)) {
                    $v->errors()->add('starts_at', IsoTimestamp::TIMEZONE_ERROR_MESSAGE);
                }

                if ($endsAt === null) {
                    $v->errors()->add('ends_at', 'The ends_at field is required.');
                } elseif (! IsoTimestamp::hasExplicitTimezone((string) $endsAt)) {
                    $v->errors()->add('ends_at', IsoTimestamp::TIMEZONE_ERROR_MESSAGE);
                }

                return;
            }

            if ($localStartsAt === null) {
                $v->errors()->add('local_starts_at', 'The local_starts_at field is required.');
            } elseif (! HospitalShiftTime::isLocalDateTime((string) $localStartsAt)) {
                $v->errors()->add('local_starts_at', 'The local_starts_at must match YYYY-MM-DDTHH:MM(:SS) format.');
            }

            if ($localEndsAt === null) {
                $v->errors()->add('local_ends_at', 'The local_ends_at field is required.');
            } elseif (! HospitalShiftTime::isLocalDateTime((string) $localEndsAt)) {
                $v->errors()->add('local_ends_at', 'The local_ends_at must match YYYY-MM-DDTHH:MM(:SS) format.');
            }
        });
    }
}
