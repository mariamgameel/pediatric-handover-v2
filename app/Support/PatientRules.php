<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Validation\Rule;

class PatientRules
{
    /**
     * Ordered list of doctor-editable clinical profile fields on patients.
     *
     * @var list<string>
     */
    public const CLINICAL_PROFILE_FIELDS = [
        'file_number',
        'bed_number',
        'main_diagnosis',
        'associated_diagnoses',
        'allergy_status',
        'allergies',
        'responsible_doctor_id',
    ];

    /**
     * Normalize an optional scalar string field (trimmed, empty becomes null).
     */
    public static function normalizeNullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Normalize a list of strings: trim items, drop empty values, and deduplicate case-insensitively.
     *
     * @return list<string>
     */
    public static function normalizeStringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $seen = [];
        $result = [];

        foreach ($value as $item) {
            if (! is_string($item)) {
                continue;
            }

            $trimmed = trim($item);
            if ($trimmed === '') {
                continue;
            }

            $key = mb_strtolower($trimmed, 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $result[] = $trimmed;
        }

        return $result;
    }

    /**
     * Rules for optional patient clinical profile fields.
     *
     * @return array<string, list<mixed>>
     */
    public static function clinicalProfileRules(?string $ignorePatientId = null, bool $allowNullableAllergyStatus = false): array
    {
        $doctorIdMaxLength = (int) config('hospital.doctor_id_max_length', 64);
        /** @var list<string> $allowedAllergyStatuses */
        $allowedAllergyStatuses = config('hospital.allergy_statuses', ['unknown', 'none_known', 'has_allergies']);

        $fileNumberUniqueRule = Rule::unique('patients', 'file_number');
        if ($ignorePatientId !== null && $ignorePatientId !== '') {
            $fileNumberUniqueRule = $fileNumberUniqueRule->ignore($ignorePatientId, 'patient_id');
        }

        $allergyStatusRules = $allowNullableAllergyStatus
            ? ['sometimes', 'nullable', 'string', Rule::in($allowedAllergyStatuses)]
            : ['sometimes', 'required', 'string', Rule::in($allowedAllergyStatuses)];

        return [
            'file_number' => ['sometimes', 'nullable', 'string', 'max:64', $fileNumberUniqueRule],
            'bed_number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'main_diagnosis' => ['sometimes', 'nullable', 'string', 'max:500'],
            'associated_diagnoses' => ['sometimes', 'nullable', 'array', 'max:30'],
            'associated_diagnoses.*' => ['required', 'string', 'max:255'],
            'allergy_status' => $allergyStatusRules,
            'allergies' => ['sometimes', 'nullable', 'array', 'max:30'],
            'allergies.*' => ['required', 'string', 'max:255'],
            'responsible_doctor_id' => ['sometimes', 'nullable', 'string', 'max:' . $doctorIdMaxLength],
        ];
    }

    /**
     * Common rules for patient demographic attributes.
     *
     * @return array<string, list<mixed>>
     */
    public static function baseRules(): array
    {
        /** @var list<string> $allowedGenders */
        $allowedGenders = config('hospital.genders', ['male', 'female']);

        $hospitalTimezone = (string) config('hospital.timezone', 'Africa/Cairo');
        $todayHospital = now($hospitalTimezone)->toDateString();

        return [
            'full_name' => ['required', 'string', 'max:255'],
            'date_of_birth' => [
                'required',
                'date_format:Y-m-d',
                'before_or_equal:' . $todayHospital,
                'after_or_equal:1900-01-01',
            ],
            'gender' => [
                'required',
                'string',
                Rule::in($allowedGenders),
            ],
        ];
    }

    /**
     * Rules applied when creating a new patient record.
     *
     * @return array<string, list<mixed>>
     */
    public static function rulesForCreate(): array
    {
        $patientIdMaxLength = (int) config('hospital.patient_id_max_length', 64);
        $patientIdPattern = (string) config('hospital.patient_id_pattern', '/^[A-Za-z0-9\-_]+$/');
        /** @var list<string> $allowedStatuses */
        $allowedStatuses = config('hospital.patient_statuses', ['admitted', 'transferred', 'discharged']);

        return array_merge([
            'patient_id' => [
                'required',
                'string',
                'max:' . $patientIdMaxLength,
                'regex:' . $patientIdPattern,
                'unique:patients,patient_id',
            ],
        ], self::baseRules(), [
            'status' => ['sometimes', 'nullable', 'string', Rule::in($allowedStatuses)],
            'admitted_at' => [
                'sometimes',
                'nullable',
                'string',
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_string($value) || trim($value) === '') {
                        return;
                    }
                    if (! IsoTimestamp::hasExplicitTimezone($value)) {
                        $fail(IsoTimestamp::TIMEZONE_ERROR_MESSAGE);

                        return;
                    }
                    try {
                        $parsed = IsoTimestamp::parseToUtcSecond($value);
                        if ($parsed->isAfter(now()->utc()->addMinutes(5))) {
                            $fail('The admission date/time cannot be in the future.');
                        }
                        if ($parsed->year < 1900) {
                            $fail('The admission date/time is out of valid range.');
                        }
                    } catch (\Throwable) {
                        $fail(IsoTimestamp::TIMEZONE_ERROR_MESSAGE);
                    }
                },
            ],
            'transfer_destination' => ['required_if:status,transferred', 'nullable', 'string', 'max:255'],
            'status_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ], self::clinicalProfileRules(ignorePatientId: null, allowNullableAllergyStatus: true));
    }

    /**
     * Rules applied when updating an existing patient record.
     *
     * @return array<string, list<mixed>>
     */
    public static function rulesForUpdate(): array
    {
        return array_merge([
            'patient_id' => ['prohibited'],
        ], self::baseRules());
    }

    /**
     * Rules applied during bulk CSV patient import (upsert semantics).
     *
     * @return array<string, list<mixed>>
     */
    public static function rulesForImport(): array
    {
        $patientIdMaxLength = (int) config('hospital.patient_id_max_length', 64);
        $patientIdPattern = (string) config('hospital.patient_id_pattern', '/^[A-Za-z0-9\-_]+$/');

        return array_merge([
            'patient_id' => [
                'required',
                'string',
                'max:' . $patientIdMaxLength,
                'regex:' . $patientIdPattern,
            ],
        ], self::baseRules());
    }
}
