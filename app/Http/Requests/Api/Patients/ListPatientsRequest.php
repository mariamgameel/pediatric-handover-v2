<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Patients;

use App\Models\Patient;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ListPatientsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $doctor = $this->user();

        return $doctor !== null && Gate::forUser($doctor)->allows('viewAny', Patient::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var list<string> $allowedGenders */
        $allowedGenders = config('hospital.genders', ['male', 'female']);
        /** @var list<string> $allowedStatuses */
        $allowedStatuses = config('hospital.patient_statuses', ['admitted', 'transferred', 'discharged']);

        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'gender' => ['sometimes', 'nullable', 'string', Rule::in($allowedGenders)],
            'status' => ['sometimes', 'nullable', 'string', Rule::in($allowedStatuses)],
            'direction' => ['sometimes', 'nullable', 'string', Rule::in(['asc', 'desc'])],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
