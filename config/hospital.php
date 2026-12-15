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
];
