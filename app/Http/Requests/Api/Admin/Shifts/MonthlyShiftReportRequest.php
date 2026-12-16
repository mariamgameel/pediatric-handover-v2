<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Shifts;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class MonthlyShiftReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('month'))) {
            $this->merge([
                'month' => trim($this->input('month')),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $month = (string) $this->input('month');
            $parsed = CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC');
            if ($parsed === false || $parsed->format('Y-m') !== $month) {
                $v->errors()->add('month', 'The month must be a valid YYYY-MM value.');
            }
        });
    }
}
