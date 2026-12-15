<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\ClinicalUpdates;

use App\Models\ClinicalUpdate;
use App\Support\DecimalValue;
use App\Support\IsoTimestamp;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Throwable;

class StoreClinicalUpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $doctor = $this->user();

        return $doctor !== null && Gate::forUser($doctor)->allows('create', ClinicalUpdate::class);
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        $updates = [];

        if ($this->has('content') && is_string($this->input('content'))) {
            $trimmed = trim($this->input('content'));
            $updates['content'] = $trimmed !== '' ? $trimmed : null;
        }

        if ($this->has('urgency_reason') && is_string($this->input('urgency_reason'))) {
            $trimmed = trim($this->input('urgency_reason'));
            $updates['urgency_reason'] = $trimmed !== '' ? $trimmed : null;
        }

        if ($this->has('observations') && is_array($this->input('observations'))) {
            $normalizedObservations = [];
            foreach ($this->input('observations') as $obs) {
                if (! is_array($obs)) {
                    $normalizedObservations[] = $obs;
                    continue;
                }
                if (isset($obs['type']) && is_string($obs['type'])) {
                    $obs['type'] = strtolower(trim($obs['type']));
                }
                if (isset($obs['unit']) && is_string($obs['unit'])) {
                    $obs['unit'] = trim($obs['unit']);
                }
                if (isset($obs['observed_at']) && is_string($obs['observed_at']) && trim($obs['observed_at']) === '') {
                    $obs['observed_at'] = null;
                }
                $normalizedObservations[] = $obs;
            }
            $updates['observations'] = $normalizedObservations;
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
        /** @var array<string, array{unit: string, min: float, max: float}> $catalog */
        $catalog = config('hospital.observation_types', []);
        $allowedTypes = array_keys($catalog);

        return [
            'content' => ['nullable', 'string', 'max:5000'],
            'corrects_update_id' => ['sometimes', 'nullable', 'string', 'ulid'],
            'is_urgent' => ['sometimes', 'boolean'],
            'urgency_reason' => ['nullable', 'string', 'max:500'],
            'observations' => ['sometimes', 'nullable', 'array', 'max:20'],
            'observations.*.type' => ['required', 'string', Rule::in($allowedTypes)],
            'observations.*.value' => ['required', 'numeric'],
            'observations.*.unit' => ['required', 'string', 'max:24'],
            'observations.*.observed_at' => ['sometimes', 'nullable', 'date'],
            'doctor_id' => ['prohibited'],
            'update_id' => ['prohibited'],
            'patient_id' => ['prohibited'],
            'created_at' => ['prohibited'],
            'updated_at' => ['prohibited'],
            'idempotency_key' => ['prohibited'],
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->headers->has('Idempotency-Key')) {
                $idempotencyKey = $this->header('Idempotency-Key');
                if (! is_string($idempotencyKey) || ! preg_match('/^[A-Za-z0-9_-]{8,64}$/', trim($idempotencyKey))) {
                    $validator->errors()->add(
                        'idempotency_key',
                        'The idempotency key must be between 8 and 64 alphanumeric characters, underscores, or dashes.'
                    );
                }
            }

            $content = $this->input('content');
            $hasContent = is_string($content) && trim($content) !== '';
            $observations = $this->input('observations');
            $hasObservations = is_array($observations) && count($observations) > 0;

            if (! $hasContent && ! $hasObservations) {
                $validator->errors()->add(
                    'content',
                    'The content field is required when no clinical observations are provided.'
                );
            }

            $isUrgent = filter_var($this->input('is_urgent', false), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
            $urgencyReason = $this->input('urgency_reason');
            $hasUrgencyReason = is_string($urgencyReason) && trim($urgencyReason) !== '';

            if ($isUrgent) {
                if (! $hasUrgencyReason) {
                    $validator->errors()->add(
                        'urgency_reason',
                        'An urgency reason is required when flagging an update for prompt attention.'
                    );
                } elseif (mb_strlen(trim($urgencyReason)) < 3) {
                    $validator->errors()->add(
                        'urgency_reason',
                        'The urgency reason must be at least 3 characters.'
                    );
                }
            } elseif ($hasUrgencyReason) {
                $validator->errors()->add(
                    'urgency_reason',
                    'An urgency reason may only be provided when the update is flagged as urgent.'
                );
            }

            if ($hasObservations) {
                /** @var array<string, array{unit: string, min: float, max: float}> $catalog */
                $catalog = config('hospital.observation_types', []);

                foreach ($observations as $index => $obs) {
                    if (! is_array($obs)) {
                        continue;
                    }

                    $type = isset($obs['type']) && is_string($obs['type']) ? $obs['type'] : null;
                    if ($type === null || ! isset($catalog[$type])) {
                        continue;
                    }

                    $spec = $catalog[$type];

                    if (isset($obs['unit']) && is_string($obs['unit']) && $obs['unit'] !== $spec['unit']) {
                        $validator->errors()->add(
                            "observations.{$index}.unit",
                            "The unit for {$type} must be {$spec['unit']}."
                        );
                    }

                    if (isset($obs['value']) && $obs['value'] !== '') {
                        $canonicalValue = DecimalValue::toCanonicalInputString($obs['value']);
                        if ($canonicalValue === null) {
                            $validator->errors()->add(
                                "observations.{$index}.value",
                                "The value for {$type} must be a decimal number with at most 2 decimal places."
                            );
                        } else {
                            $scaledVal = DecimalValue::toHundredths($canonicalValue);
                            $scaledMin = DecimalValue::toHundredths($spec['min']);
                            $scaledMax = DecimalValue::toHundredths($spec['max']);
                            if ($scaledVal < $scaledMin || $scaledVal > $scaledMax) {
                                $validator->errors()->add(
                                    "observations.{$index}.value",
                                    "The value for {$type} must be between {$spec['min']} and {$spec['max']} {$spec['unit']}."
                                );
                            }
                        }
                    }

                    if (isset($obs['observed_at']) && is_string($obs['observed_at']) && trim($obs['observed_at']) !== '') {
                        if (! IsoTimestamp::hasExplicitTimezone($obs['observed_at'])) {
                            $validator->errors()->add(
                                "observations.{$index}.observed_at",
                                IsoTimestamp::TIMEZONE_ERROR_MESSAGE
                            );
                        } else {
                            try {
                                $parsed = IsoTimestamp::parseToUtcSecond($obs['observed_at']);
                                if ($parsed->isAfter(now()->utc()->addMinutes(5))) {
                                    $validator->errors()->add(
                                        "observations.{$index}.observed_at",
                                        'The observation timestamp cannot be in the future.'
                                    );
                                }
                                if ($parsed->year < 1900) {
                                    $validator->errors()->add(
                                        "observations.{$index}.observed_at",
                                        'The observation timestamp is out of valid range.'
                                    );
                                }
                            } catch (Throwable) {
                                $validator->errors()->add(
                                    "observations.{$index}.observed_at",
                                    IsoTimestamp::TIMEZONE_ERROR_MESSAGE
                                );
                            }
                        }
                    }
                }
            }
        });
    }

    /**
     * Custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'content.max' => 'The content field must not exceed 5000 characters.',
            'doctor_id.prohibited' => 'The doctor_id field is prohibited.',
            'update_id.prohibited' => 'The update_id field is prohibited.',
            'patient_id.prohibited' => 'The patient_id field is prohibited.',
            'created_at.prohibited' => 'The created_at field is prohibited.',
            'updated_at.prohibited' => 'The updated_at field is prohibited.',
            'idempotency_key.prohibited' => 'The idempotency_key field is prohibited in the request body.',
        ];
    }
}
