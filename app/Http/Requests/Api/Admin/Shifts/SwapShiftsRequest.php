<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Shifts;

use Illuminate\Foundation\Http\FormRequest;

class SwapShiftsRequest extends FormRequest
{
    private const ULID_REGEX = '/^[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}$/';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];
        foreach (['shift_a_id', 'shift_b_id'] as $field) {
            if (is_string($this->input($field))) {
                $merged[$field] = trim($this->input($field));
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
        return [
            'shift_a_id' => ['required', 'string', 'regex:' . self::ULID_REGEX],
            'shift_b_id' => ['required', 'string', 'regex:' . self::ULID_REGEX, 'different:shift_a_id'],
        ];
    }
}
