<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ClinicalUpdate;
use App\Models\Doctor;
use App\Models\Patient;
use App\Services\AdminAccountService;
use App\Services\PatientImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SecurityAuditHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_responses_include_request_id_correlation_header(): void
    {
        $response = $this->getJson('/api/v1/auth/me');

        $response->assertStatus(401);
        $requestId = $response->headers->get('X-Request-Id');
        $this->assertNotNull($requestId);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $requestId
        );
    }

    public function test_rate_limit_response_preserves_retry_after_and_rate_limit_headers(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'throttle.headers@hospital.local',
                'password' => 'WrongPassword1!',
            ])->assertStatus(401);
        }

        $throttled = $this->postJson('/api/v1/auth/login', [
            'email' => 'throttle.headers@hospital.local',
            'password' => 'WrongPassword1!',
        ]);

        $throttled->assertStatus(429)
            ->assertJson(['error' => ['code' => 'too_many_requests']]);

        $this->assertNotNull($throttled->headers->get('Retry-After'));
        $this->assertGreaterThan(0, (int) $throttled->headers->get('Retry-After'));
        $this->assertNotNull($throttled->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', (string) $throttled->headers->get('X-RateLimit-Remaining'));
    }

    public function test_5xx_http_exception_hides_raw_message_when_debug_is_false(): void
    {
        config(['app.debug' => false]);

        Route::get('/api/v1/_test/sensitive-500', function (): never {
            throw new HttpException(500, 'SQLSTATE[HY000] sensitive backend details');
        });

        $response = $this->getJson('/api/v1/_test/sensitive-500');

        $response->assertStatus(500)
            ->assertJson([
                'success' => false,
                'message' => 'Internal server error.',
                'error' => ['code' => 'server_error'],
            ]);
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent() ?: '');
    }

    public function test_oversized_google_id_token_and_cursor_are_rejected_with_422(): void
    {
        $doctor = Doctor::factory()->create();
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;
        $patient = Patient::factory()->create(['patient_id' => 'PAT-BOUND-01']);

        $this->postJson('/api/v1/auth/google', [
            'id_token' => str_repeat('a', 4097),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('id_token');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/profile/link-google', [
                'id_token' => str_repeat('b', 4097),
                'current_password' => 'StrongPass123!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('id_token');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/patients/' . $patient->patient_id . '/updates?cursor=' . str_repeat('c', 513))
            ->assertStatus(422)
            ->assertJsonValidationErrors('cursor');
    }

    public function test_last_active_admin_cannot_be_deactivated(): void
    {
        $soleAdmin = Doctor::factory()->admin()->create(['doctor_id' => 'DOC-SOLE-ADMIN']);

        $service = app(AdminAccountService::class);

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('Cannot deactivate the last remaining active administrator.');

        $service->deleteDoctor($soleAdmin);
    }

    public function test_admin_can_be_deactivated_when_another_active_admin_exists(): void
    {
        $adminA = Doctor::factory()->admin()->create(['doctor_id' => 'DOC-ADMIN-A']);
        $adminB = Doctor::factory()->admin()->create(['doctor_id' => 'DOC-ADMIN-B']);

        $tokenA = $adminA->createToken('device-a', ['doctor', 'admin'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer ' . $tokenA)
            ->deleteJson('/api/v1/admin/doctors/' . $adminB->doctor_id)
            ->assertStatus(200);

        $this->assertSoftDeleted('doctors', ['doctor_id' => $adminB->doctor_id]);
    }

    public function test_phi_read_access_and_admin_denial_write_audit_logs(): void
    {
        $doctor = Doctor::factory()->create(['doctor_id' => 'DOC-AUDIT-READ']);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;
        $patient = Patient::factory()->create(['patient_id' => 'PAT-AUDIT-READ']);
        $update = ClinicalUpdate::factory()->create([
            'patient_id' => $patient->patient_id,
            'doctor_id' => $doctor->doctor_id,
            'content' => 'Confidential clinical note.',
        ]);

        $recorded = [];
        $auditLogger = \Mockery::mock();
        $auditLogger->shouldReceive('info')->andReturnUsing(function (string $event, array $ctx) use (&$recorded): void {
            $recorded[] = [$event, $ctx];
        });
        $auditLogger->shouldReceive('warning')->andReturnUsing(function (string $event, array $ctx) use (&$recorded): void {
            $recorded[] = [$event, $ctx];
        });
        Log::shouldReceive('channel')->with('audit')->andReturn($auditLogger);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/patients/' . $patient->patient_id)
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/patients/' . $patient->patient_id . '/updates')
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/updates/' . $update->update_id)
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/admin/doctors')
            ->assertStatus(403);

        $events = array_column($recorded, 0);
        $this->assertContains('patient.viewed', $events);
        $this->assertContains('clinical_updates.viewed', $events);
        $this->assertContains('clinical_update.viewed', $events);
        $this->assertContains('admin.access.denied', $events);

        // Confirm clinical content is never placed into audit log context
        $serialized = json_encode($recorded);
        $this->assertIsString($serialized);
        $this->assertStringNotContainsString('Confidential clinical note.', $serialized);
    }

    public function test_patient_import_formats_column_mismatch_counts_accurately(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'pedi_csv_');
        $this->assertIsString($tmpFile);
        file_put_contents($tmpFile, "patient_id,full_name,date_of_birth,gender\nPAT-1,OnlyTwoCols\n");

        try {
            $result = app(PatientImportService::class)->import($tmpFile, true);
            $this->assertSame(1, $result->skippedCount);
            $this->assertSame(
                'Row column count (2) does not match header column count (4).',
                $result->errors[2][0] ?? ''
            );
        } finally {
            @unlink($tmpFile);
        }
    }
}
