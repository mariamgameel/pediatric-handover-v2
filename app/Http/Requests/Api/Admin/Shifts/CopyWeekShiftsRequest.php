<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Shifts;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CopyWeekShiftsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];
        foreach (['source_week_start', 'target_week_start', 'doctor_id'] as $field) {
            if (is_string($this->input($field))) {
                $trimmed = trim($this->input($field));
                $merged[$field] = $trimmed !== '' ? $trimmed : null;
            }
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
            'source_week_start' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}$/'],
            'target_week_start' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}$/'],
            'doctor_id' => ['nullable', 'string', 'max:' . $doctorIdLength],
            'dry_run' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $srcStr = (string) $this->input('source_week_start');
            $tgtStr = (string) $this->input('target_week_start');

            $src = CarbonImmutable::createFromFormat('!Y-m-d', $srcStr, 'UTC');
            $tgt = CarbonImmutable::createFromFormat('!Y-m-d', $tgtStr, 'UTC');

            if ($src === false || $src->format('Y-m-d') !== $srcStr) {
                $v->errors()->add('source_week_start', 'The source_week_start is not a valid calendar date.');

                return;
            }

            if ($tgt === false || $tgt->format('Y-m-d') !== $tgtStr) {
                $v->errors()->add('target_week_start', 'The target_week_start is not a valid calendar date.');

                return;
            }

            if ($srcStr === $tgtStr) {
                $v->errors()->add('target_week_start', 'Target week start must be different from source week start.');
            }
        });
    }
}
