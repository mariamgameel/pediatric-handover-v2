<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Auth;

use Illuminate\Foundation\Http\FormRequest;

class ApiGoogleAuthRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normalize doctor_id before validation.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('doctor_id'))) {
            $this->merge([
                'doctor_id' => trim($this->input('doctor_id')),
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $doctorIdLength = (int) config('hospital.doctor_id_max_length', 64);
        $doctorIdPattern = (string) config('hospital.doctor_id_pattern', config('hospital.patient_id_pattern', '/^[A-Za-z0-9\-_]+$/'));

        return [
            'id_token' => ['required', 'string'],
            'doctor_id' => ['nullable', 'string', 'max:' . $doctorIdLength, 'regex:' . $doctorIdPattern],
            'device_name' => ['nullable', 'string', 'max:255'],
            'is_admin' => ['prohibited'],
            'approved_at' => ['prohibited'],
        ];
    }
}
