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
}
