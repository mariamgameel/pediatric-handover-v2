<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Devices;

use App\Models\DoctorDeviceToken;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDeviceTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        if (is_string($this->input('token'))) {
            $merged['token'] = trim($this->input('token'));
        }

        if (is_string($this->input('platform'))) {
            $merged['platform'] = strtolower(trim($this->input('platform')));
        }

        if (is_string($this->input('device_name'))) {
            $trimmed = trim($this->input('device_name'));
            $merged['device_name'] = $trimmed !== '' ? $trimmed : null;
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
            'token' => ['required', 'string', 'min:20', 'max:512'],
            'platform' => ['required', 'string', Rule::in(DoctorDeviceToken::PLATFORMS)],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }
}
