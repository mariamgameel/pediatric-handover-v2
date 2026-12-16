<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Shifts;

use App\Models\DoctorShift;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RepeatShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];
        foreach (['doctor_id', 'type', 'start_date', 'until_date', 'start_time', 'end_time', 'notes'] as $field) {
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
            'start_date' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}$/'],
            'until_date' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}$/'],
            'start_time' => ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'end_time' => ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'dry_run' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $type = (string) $this->input('type');
            if ($type === 'custom') {
                if ($this->input('start_time') === null) {
                    $v->errors()->add('start_time', 'Start time (HH:MM) is required for custom repeating shifts.');
                }
                if ($this->input('end_time') === null) {
                    $v->errors()->add('end_time', 'End time (HH:MM) is required for custom repeating shifts.');
                }
            }

            $startDateStr = (string) $this->input('start_date');
            $untilDateStr = (string) $this->input('until_date');

            $start = CarbonImmutable::createFromFormat('!Y-m-d', $startDateStr, 'UTC');
            $until = CarbonImmutable::createFromFormat('!Y-m-d', $untilDateStr, 'UTC');

            if ($start === false || $start->format('Y-m-d') !== $startDateStr) {
                $v->errors()->add('start_date', 'The start_date is not a valid calendar date.');

                return;
            }

            if ($until === false || $until->format('Y-m-d') !== $untilDateStr) {
                $v->errors()->add('until_date', 'The until_date is not a valid calendar date.');

                return;
            }

            if ($until->lessThan($start)) {
                $v->errors()->add('until_date', 'The repeat end date must be on or after the start date.');

                return;
            }

            $maxWeeks = (int) config('hospital.shift_max_repeat_weeks', 26);
            $diffDays = (int) $start->diffInDays($until);
            $occurrences = intdiv($diffDays, 7) + 1;

            if ($occurrences > $maxWeeks || $diffDays > ($maxWeeks * 7 - 1)) {
                $v->errors()->add('until_date', "Repeating shifts cannot exceed {$maxWeeks} weeks.");
            }
        });
    }
}
