<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiDocumentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hospital.api_docs_enabled' => true]);
    }

    public function test_api_documentation_ui_is_accessible(): void
    {
        $response = $this->get('/docs/api');

        $response->assertStatus(200);
        $response->assertSee('Pediatric Handover System');
        $response->assertSee('id="swagger-ui"', false);
        $response->assertSee('SwaggerUIBundle', false);
    }

    public function test_api_documentation_is_forbidden_when_disabled_in_config(): void
    {
        config(['hospital.api_docs_enabled' => false]);

        $responseUi = $this->get('/docs/api');
        $responseUi->assertStatus(403);

        $responseJson = $this->get('/docs/api.json');
        $responseJson->assertStatus(403);
    }

    public function test_openapi_json_is_accessible_and_valid(): void
    {
        $response = $this->get('/docs/api.json');

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'application/json');

        $data = $response->json();
        $this->assertArrayHasKey('openapi', $data);
        $this->assertArrayHasKey('info', $data);
        $this->assertSame('1.0.0', $data['info']['version']);
        $this->assertArrayHasKey('paths', $data);

        // Verify documented paths
        $this->assertArrayHasKey('/auth/register', $data['paths']);
        $this->assertArrayHasKey('/auth/login', $data['paths']);
        $this->assertArrayHasKey('/auth/google', $data['paths']);
        $this->assertArrayHasKey('/auth/forgot-password', $data['paths']);
        $this->assertArrayHasKey('/auth/reset-password', $data['paths']);
        $this->assertArrayHasKey('/auth/logout', $data['paths']);
        $this->assertArrayHasKey('/auth/logout-all', $data['paths']);
        $this->assertArrayHasKey('/auth/me', $data['paths']);
        $this->assertArrayHasKey('/profile', $data['paths']);
        $this->assertArrayHasKey('/profile/link-google', $data['paths']);
        $this->assertArrayHasKey('/profile/password', $data['paths']);
        $this->assertArrayHasKey('/patients', $data['paths']);
        $this->assertArrayHasKey('/patients/{patient_id}', $data['paths']);
        $this->assertArrayHasKey('/patients/{patient_id}/updates', $data['paths']);
        $this->assertArrayHasKey('/doctors/directory', $data['paths']);
        $this->assertArrayHasKey('/updates/recent', $data['paths']);
        $this->assertArrayHasKey('/updates/{update_id}', $data['paths']);
        $this->assertArrayHasKey('/admin/patients', $data['paths']);
        $this->assertArrayHasKey('/admin/patients/{patient_id}', $data['paths']);
        $this->assertArrayHasKey('/admin/doctors', $data['paths']);
        $this->assertArrayHasKey('/admin/doctors/{doctor_id}', $data['paths']);
        $this->assertArrayHasKey('/admin/doctors/{doctor_id}/restore', $data['paths']);
        $this->assertArrayHasKey('/admin/doctors/{doctor_id}/approve', $data['paths']);

        $profilePatch = $data['paths']['/profile']['patch'];
        $this->assertArrayHasKey('responses', $profilePatch);
        $this->assertArrayHasKey('200', $profilePatch['responses']);
        $this->assertArrayHasKey('403', $profilePatch['responses']);
        $this->assertArrayHasKey('422', $profilePatch['responses']);
        $this->assertArrayHasKey('429', $profilePatch['responses']);

        // Verify bearer authentication is defined in components
        $this->assertArrayHasKey('components', $data);
        $this->assertArrayHasKey('securitySchemes', $data['components']);
    }

    public function test_api_documentation_routes_are_stateless_without_session_or_csrf_cookies(): void
    {
        $uiResponse = $this->get('/docs/api');
        $uiResponse->assertStatus(200);
        $this->assertEmpty($uiResponse->headers->getCookies());

        $jsonResponse = $this->get('/docs/api.json');
        $jsonResponse->assertStatus(200);
        $this->assertEmpty($jsonResponse->headers->getCookies());
    }

    public function test_local_storage_serving_routes_are_not_registered(): void
    {
        $this->getJson('/storage/test.txt')
            ->assertStatus(404)
            ->assertJson([
                'success' => false,
                'error' => ['code' => 'not_found'],
            ]);

        $this->putJson('/storage/test.txt')
            ->assertStatus(404)
            ->assertJson([
                'success' => false,
                'error' => ['code' => 'not_found'],
            ]);
    }

    public function test_swagger_ui_disables_persist_authorization_by_default(): void
    {
        $this->assertFalse(config('scramble.renderers.swagger.persistAuthorization'));

        $response = $this->get('/docs/api');

        $response->assertStatus(200);
        $response->assertSee('"persistAuthorization":false', false);
    }

    public function test_openapi_spec_matches_recent_api_changes_and_has_no_broken_schemas(): void
    {
        $response = $this->get('/docs/api.json');
        $response->assertStatus(200);

        $data = $response->json();

        // Reusable component schemas
        $schemas = $data['components']['schemas'] ?? [];
        foreach ([
            'DoctorResource',
            'AdminDoctorResource',
            'DoctorDirectoryResource',
            'PatientResource',
            'PatientResponsibleDoctor',
            'PatientLatestWeight',
            'PatientClinicalProfileEventResource',
            'PatientClinicalProfileHistoryMeta',
            'PatientStatusEventResource',
            'PatientStatusHistoryMeta',
            'ClinicalObservationResource',
            'ClinicalUpdateCorrectionSummary',
            'ClinicalUpdateResource',
            'RecentClinicalUpdateResource',
            'AuditLogResource',
            'PageMeta',
            'CursorMeta',
            'ErrorEnvelope',
        ] as $schemaName) {
            $this->assertArrayHasKey($schemaName, $schemas, "Missing OpenAPI schema: {$schemaName}");
        }

        // Correction summary schema includes nullable content, urgency, and observations
        $correctionProps = $schemas['ClinicalUpdateCorrectionSummary']['properties'] ?? [];
        $this->assertArrayHasKey('content', $correctionProps);
        $this->assertArrayHasKey('is_urgent', $correctionProps);
        $this->assertArrayHasKey('urgency_reason', $correctionProps);
        $this->assertArrayHasKey('observations', $correctionProps);

        // 426 client_upgrade_required documented on clinical update read endpoints
        $this->assertArrayHasKey('426', $data['paths']['/patients/{patient_id}/updates']['get']['responses'] ?? []);
        $this->assertArrayHasKey('426', $data['paths']['/updates/recent']['get']['responses'] ?? []);
        $this->assertArrayHasKey('426', $data['paths']['/updates/{update_id}']['get']['responses'] ?? []);

        // New endpoints documented
        $this->assertArrayHasKey('/patients/{patient_id}/status', $data['paths']);
        $this->assertArrayHasKey('/patients/{patient_id}/status-history', $data['paths']);
        $this->assertArrayHasKey('/patients/{patient_id}/clinical-profile', $data['paths']);
        $this->assertArrayHasKey('/patients/{patient_id}/clinical-profile-history', $data['paths']);
        $this->assertArrayHasKey('/admin/audit-logs', $data['paths']);
        $this->assertArrayHasKey('/admin/audit-logs/export', $data['paths']);

        // Clinical profile PATCH documents 200, 409 conflict, and 422 validation
        $clinicalProfilePatch = $data['paths']['/patients/{patient_id}/clinical-profile']['patch'] ?? [];
        $this->assertArrayHasKey('200', $clinicalProfilePatch['responses'] ?? []);
        $this->assertArrayHasKey('409', $clinicalProfilePatch['responses'] ?? []);
        $this->assertArrayHasKey('422', $clinicalProfilePatch['responses'] ?? []);

        // PatientResponsibleDoctor exposes strictly doctor_id, full_name, is_active (no email or phone)
        $respDocProps = array_keys($schemas['PatientResponsibleDoctor']['properties'] ?? []);
        sort($respDocProps);
        $this->assertSame(['doctor_id', 'full_name', 'is_active'], $respDocProps);

        // PatientResource includes additive clinical profile fields and derived latest_weight
        $patientProps = $schemas['PatientResource']['properties'] ?? [];
        foreach ([
            'file_number',
            'bed_number',
            'main_diagnosis',
            'associated_diagnoses',
            'allergy_status',
            'allergies',
            'responsible_doctor_id',
            'responsible_doctor',
            'latest_weight',
            'clinical_profile_last_event_id',
        ] as $prop) {
            $this->assertArrayHasKey($prop, $patientProps, "Missing PatientResource property: {$prop}");
        }

        // DoctorResource exposes has_password
        $this->assertArrayHasKey('has_password', $schemas['DoctorResource']['properties']);

        // DoctorDirectoryResource exposes only minimal fields
        $dirProps = array_keys($schemas['DoctorDirectoryResource']['properties']);
        sort($dirProps);
        $this->assertSame(['doctor_id', 'full_name', 'is_deactivated'], $dirProps);

        // No broken integer const=200 responses anywhere, every response has X-Request-Id, and 429 has Retry-After
        foreach ($data['paths'] as $path => $methods) {
            foreach ($methods as $method => $operation) {
                if (! is_array($operation) || ! isset($operation['responses'])) {
                    continue;
                }

                $this->assertNotEmpty($operation['tags'] ?? [], "Missing tag on {$method} {$path}");

                foreach ($operation['responses'] as $status => $resp) {
                    $schema = $resp['content']['application/json']['schema'] ?? [];
                    $this->assertFalse(
                        ($schema['type'] ?? null) === 'integer' && ($schema['const'] ?? null) === 200,
                        "Broken const-200 schema on {$method} {$path} ({$status})"
                    );

                    $this->assertArrayHasKey(
                        'X-Request-Id',
                        $resp['headers'] ?? [],
                        "Missing X-Request-Id header on {$method} {$path} ({$status})"
                    );

                    if ((string) $status === '429') {
                        $this->assertArrayHasKey('Retry-After', $resp['headers'] ?? []);
                        $this->assertArrayHasKey('X-RateLimit-Limit', $resp['headers'] ?? []);
                        $this->assertArrayHasKey('X-RateLimit-Remaining', $resp['headers'] ?? []);
                    }
                }
            }
        }

        // Clinical update creation documents Idempotency-Key header, 201, 200 replay header, 404, and 409
        $createUpdate = $data['paths']['/patients/{patient_id}/updates']['post'];
        $headerNames = collect($createUpdate['parameters'] ?? [])
            ->where('in', 'header')
            ->pluck('name')
            ->all();
        $this->assertContains('Idempotency-Key', $headerNames);
        $this->assertArrayHasKey('201', $createUpdate['responses']);
        $this->assertArrayHasKey('200', $createUpdate['responses']);
        $this->assertArrayHasKey('Idempotent-Replayed', $createUpdate['responses']['200']['headers'] ?? []);
        $this->assertArrayHasKey('404', $createUpdate['responses']);
        $this->assertArrayHasKey('409', $createUpdate['responses']);

        // Admin patient creation is 201; deletion documents 409; admin doctor deactivate documents 409
        $this->assertArrayHasKey('201', $data['paths']['/admin/patients']['post']['responses']);
        $this->assertArrayHasKey('409', $data['paths']['/admin/patients/{patient_id}']['delete']['responses']);
        $this->assertArrayHasKey('409', $data['paths']['/admin/doctors/{doctor_id}']['delete']['responses']);
    }
}
