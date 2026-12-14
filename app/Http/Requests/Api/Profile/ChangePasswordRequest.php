<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Profile;

use App\Models\Doctor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class ChangePasswordRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Doctor|null $doctor */
        $doctor = $this->user();
        $hasPassword = ! empty($doctor?->password);

        return [
            'current_password' => [
                Rule::requiredIf($hasPassword),
                'nullable',
                'string',
                'max:72',
            ],
            'password' => [
                'required',
                'string',
                'max:72',
                'confirmed',
                Password::defaults(),
            ],
        ];
    }
}
