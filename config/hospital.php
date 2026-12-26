<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Hospital ID Constraints
    |--------------------------------------------------------------------------
    |
    | Maximum column length for external hospital-provided doctor and patient
    | identifiers. Stored centrally to easily adjust once formats are finalized.
    |
    */
    'doctor_id_max_length' => (int) env('HOSPITAL_DOCTOR_ID_MAX_LENGTH', 64),
    'doctor_id_pattern' => env('HOSPITAL_DOCTOR_ID_PATTERN', '/^[A-Za-z0-9\-_]+$/'),
    'patient_id_max_length' => (int) env('HOSPITAL_PATIENT_ID_MAX_LENGTH', 64),
    'patient_id_pattern' => env('HOSPITAL_PATIENT_ID_PATTERN', '/^[A-Za-z0-9\-_]+$/'),
    'timezone' => env('HOSPITAL_TIMEZONE', 'Africa/Cairo'),

    /*
    |--------------------------------------------------------------------------
    | Allowed Genders
    |--------------------------------------------------------------------------
    |
    | Whitelist of valid gender values accepted across forms, models, and imports.
    |
    */
    'genders' => [
        'male',
        'female',
    ],

    /*
    |--------------------------------------------------------------------------
    | Patient Admission Statuses
    |--------------------------------------------------------------------------
    */
    'patient_statuses' => [
        'admitted',
        'transferred',
        'discharged',
    ],

    /*
    |--------------------------------------------------------------------------
    | Patient Allergy Statuses
    |--------------------------------------------------------------------------
    */
    'allergy_statuses' => [
        'unknown',
        'none_known',
        'has_allergies',
    ],

    /*
    |--------------------------------------------------------------------------
    | Structured Clinical Observation Catalog
    |--------------------------------------------------------------------------
    |
    | Conservative pediatric validation ranges and explicit canonical units.
    | Values are never silently converted; clinicians must provide a supported unit.
    |
    */
    'observation_types' => [
        'temperature' => [
            'unit' => '°C',
            'min' => 30.0,
            'max' => 45.0,
        ],
        'heart_rate' => [
            'unit' => 'bpm',
            'min' => 20.0,
            'max' => 300.0,
        ],
        'respiratory_rate' => [
            'unit' => 'breaths/min',
            'min' => 5.0,
            'max' => 120.0,
        ],
        'oxygen_saturation' => [
            'unit' => '%',
            'min' => 50.0,
            'max' => 100.0,
        ],
        'blood_pressure_systolic' => [
            'unit' => 'mmHg',
            'min' => 30.0,
            'max' => 250.0,
        ],
        'blood_pressure_diastolic' => [
            'unit' => 'mmHg',
            'min' => 15.0,
            'max' => 180.0,
        ],
        'weight' => [
            'unit' => 'kg',
            'min' => 0.2,
            'max' => 200.0,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Initial Administrator Credentials
    |--------------------------------------------------------------------------
    |
    | Used by AdminSeeder to bootstrap the initial hospital administrator.
    |
    */
    'admin_doctor_id' => env('ADMIN_DOCTOR_ID', 'DOC-ADMIN-01'),
    'admin_name' => env('ADMIN_NAME', 'Hospital Admin'),
    'admin_email' => env('ADMIN_EMAIL', 'admin@hospital.local'),
    'admin_password' => env('ADMIN_PASSWORD', ''),

    /*
    |--------------------------------------------------------------------------
    | API Documentation Access Gate
    |--------------------------------------------------------------------------
    |
    | Controls whether the Scramble interactive API docs and OpenAPI JSON
    | spec routes are accessible. Defaults to false in all environments.
    |
    */
    'api_docs_enabled' => filter_var(env('API_DOCS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'api_docs_public' => filter_var(env('API_DOCS_PUBLIC', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Client Capability Enforcement for Observation-Only Updates
    |--------------------------------------------------------------------------
    |
    | When enabled, read endpoints that would return a clinical update with
    | `content = null` require `X-Client-Capabilities: observation-only-updates`,
    | returning 426 `client_upgrade_required` to un-upgraded clients rather than
    | letting them crash or hide observations. Clients declaring
    | `X-Client-Schema-Version: 1` are always protected with 426 regardless.
    |
    */
    'enforce_observation_only_client_capability' => filter_var(
        env('HOSPITAL_REQUIRE_OBSERVATION_CAPABILITY', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    |--------------------------------------------------------------------------
    | Admin Doctor Shift Calendar Settings
    |--------------------------------------------------------------------------
    |
    | Preset wall-clock times are evaluated in `hospital.timezone`.
    | End times <= start times (e.g. 16:00-00:00) cross midnight to the next day.
    |
    */
    'shift_types' => [
        'morning',
        'evening',
        'night',
        'custom',
    ],

    'shift_presets' => [
        'morning' => [
            'start' => '08:00',
            'end' => '16:00',
        ],
        'evening' => [
            'start' => '16:00',
            'end' => '00:00',
        ],
        'night' => [
            'start' => '00:00',
            'end' => '08:00',
        ],
    ],

    'shift_max_duration_hours' => 24,
    'shift_max_query_days' => 62,
    'shift_max_repeat_weeks' => 26,
];
