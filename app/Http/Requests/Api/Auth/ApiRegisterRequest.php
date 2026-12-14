<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Auth;

use App\Models\Doctor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class ApiRegisterRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normalize email and doctor_id before validation.
     */
    protected function prepareForValidation(): void
    {
        $updates = [];

        if (is_string($this->input('email'))) {
            $updates['email'] = strtolower(trim($this->input('email')));
        }

        if (is_string($this->input('doctor_id'))) {
            $updates['doctor_id'] = trim($this->input('doctor_id'));
        }

        if ($updates !== []) {
            $this->merge($updates);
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
            'doctor_id' => [
                'required',
                'string',
                'max:' . $doctorIdLength,
                'regex:' . $doctorIdPattern,
                Rule::unique(Doctor::class, 'doctor_id'),
            ],
            'full_name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique(Doctor::class, 'email'),
            ],
            'password' => ['required', 'string', 'max:72', 'confirmed', Password::defaults()],
            'phone_number' => ['nullable', 'string', 'max:30'],
            'is_admin' => ['prohibited'],
            'approved_at' => ['prohibited'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ];
    }
}
