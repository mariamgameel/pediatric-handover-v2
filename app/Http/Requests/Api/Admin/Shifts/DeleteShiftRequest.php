<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Shifts;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DeleteShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('scope'))) {
            $this->merge([
                'scope' => strtolower(trim($this->input('scope'))),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'scope' => ['sometimes', 'string', Rule::in(['single', 'following'])],
        ];
    }

    public function scope(): string
    {
        return (string) ($this->validated('scope') ?? 'single');
    }
}
