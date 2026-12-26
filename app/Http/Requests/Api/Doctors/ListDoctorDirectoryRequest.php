<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Doctors;

use App\Models\Doctor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ListDoctorDirectoryRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $doctor = $this->user();

        return $doctor !== null && Gate::forUser($doctor)->allows('viewDirectory', Doctor::class);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('active_only')) {
            $raw = $this->query('active_only');
            if ($raw === 'true' || $raw === '1' || $raw === true) {
                $this->merge(['active_only' => true]);
            } elseif ($raw === 'false' || $raw === '0' || $raw === false || $raw === '') {
                $this->merge(['active_only' => false]);
            }
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'active_only' => ['sometimes', 'nullable', 'boolean'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
