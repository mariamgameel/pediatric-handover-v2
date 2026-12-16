<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin;

use App\Models\AuditLog;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Throwable;

class ListAuditLogsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $doctor = $this->user();

        return $doctor !== null && Gate::forUser($doctor)->allows('viewAny', AuditLog::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $doctorIdMaxLength = (int) config('hospital.doctor_id_max_length', 64);
        $doctorIdPattern = (string) config('hospital.doctor_id_pattern', '/^[A-Za-z0-9\-_]+$/');

        return [
            'event' => ['sometimes', 'nullable', 'string', 'max:80'],
            'actor_doctor_id' => ['sometimes', 'nullable', 'string', 'max:' . $doctorIdMaxLength, 'regex:' . $doctorIdPattern],
            'target_type' => ['sometimes', 'nullable', 'string', Rule::in(['doctor', 'patient', 'clinical_update', 'audit_log', 'doctor_shift'])],
            'target_id' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9\-_]+$/'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $from = $this->query('from');
            $to = $this->query('to');

            if (is_string($from) && trim($from) !== '' && is_string($to) && trim($to) !== '') {
                try {
                    if (Carbon::parse($from)->gt(Carbon::parse($to))) {
                        $validator->errors()->add('to', 'The end date must be on or after the start date.');
                    }
                } catch (Throwable) {
                    // Handled by date rule
                }
            }
        });
    }
}
