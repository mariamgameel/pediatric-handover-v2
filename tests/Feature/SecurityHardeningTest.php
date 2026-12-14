<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\GoogleIdTokenVerifier;
use App\Models\ClinicalUpdate;
use App\Models\Doctor;
use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use LogicException;
use Mockery;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_doctor_cannot_login_or_access_phi_until_approved_by_admin(): void
    {
        $admin = Doctor::factory()->admin()->create(['doctor_id' => 'DOC-ADMIN-APP']);
        $adminToken = $admin->createToken('admin-device', ['doctor', 'admin'])->plainTextToken;

        $patient = Patient::factory()->create(['patient_id' => 'PAT-SEC-01']);

        // 1. Register new doctor -> 202 pending, no token issued
        $registerResponse = $this->postJson('/api/v1/auth/register', [
            'doctor_id' => 'DOC-PENDING-01',
            'full_name' => 'Dr. Pending User',
            'email' => 'pending.user@hospital.local',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ]);

        $registerResponse->assertStatus(202);
        $registerResponse->assertJsonMissingPath('data.token');

        // 2. Login rejected with 403 while pending
        $this->postJson('/api/v1/auth/login', [
            'email' => 'pending.user@hospital.local',
            'password' => 'StrongPass123!',
        ])
            ->assertStatus(403)
            ->assertJson(['error' => ['code' => 'account_pending_approval']]);

        // 3. Even if a token somehow existed, doctor.active middleware blocks & revokes it
        $pendingDoctor = Doctor::findOrFail('DOC-PENDING-01');
        $rogueToken = $pendingDoctor->createToken('rogue', ['doctor'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer ' . $rogueToken)
            ->getJson('/api/v1/patients/' . $patient->patient_id)
            ->assertStatus(403)
            ->assertJson(['error' => ['code' => 'account_pending_approval']]);

        $this->assertSame(0, $pendingDoctor->tokens()->count());

        // 4. Admin can list pending doctors
        auth()->forgetGuards();
        $listPending = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->getJson('/api/v1/admin/doctors?status=pending');
        $listPending->assertStatus(200);
        $pendingIds = collect($listPending->json('data'))->pluck('doctor_id')->all();
        $this->assertContains('DOC-PENDING-01', $pendingIds);

        // 5. Admin approves the pending doctor
        $approveRes = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/doctors/DOC-PENDING-01/approve');
        $approveRes->assertStatus(200);
        $approveRes->assertJsonPath('data.doctor.status', 'active');
        $this->assertNotNull($approveRes->json('data.doctor.approved_at'));

        // Re-approving returns 409
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/doctors/DOC-PENDING-01/approve')
            ->assertStatus(409)
            ->assertJson(['error' => ['code' => 'doctor_already_approved']]);

        // 6. Approved doctor can now log in and access patients
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'pending.user@hospital.local',
            'password' => 'StrongPass123!',
        ]);
        $loginRes->assertStatus(200);
        $approvedToken = (string) $loginRes->json('data.token');

        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $approvedToken)
            ->getJson('/api/v1/patients/' . $patient->patient_id)
            ->assertStatus(200);
    }

    public function test_approved_at_cannot_be_mass_assigned_during_registration(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'doctor_id' => 'DOC-MASS-01',
            'full_name' => 'Dr. Bypass',
            'email' => 'bypass@hospital.local',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
            'approved_at' => now()->toIso8601String(),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('approved_at');
    }

    public function test_google_login_against_deactivated_unlinked_doctor_does_not_mutate_google_id(): void
    {
        $doctor = Doctor::factory()->create([
            'google_id' => null,
            'email' => 'deact.unlinked@hospital.local',
        ]);
        $doctor->delete();

        $mockVerifier = Mockery::mock(GoogleIdTokenVerifier::class);
        $mockVerifier->shouldReceive('verify')
            ->once()
            ->andReturn([
                'sub' => 'attacker-google-sub',
                'email' => 'deact.unlinked@hospital.local',
                'email_verified' => true,
                'name' => 'Attacker',
            ]);
        $this->app->instance(GoogleIdTokenVerifier::class, $mockVerifier);

        $this->postJson('/api/v1/auth/google', ['id_token' => 'fake-token'])
            ->assertStatus(401)
            ->assertJson(['error' => ['code' => 'unauthenticated']]);

        $doctor->refresh();
        $this->assertNull($doctor->google_id);
    }

    public function test_explicit_google_linking_requires_password_matching_email_and_revokes_other_tokens(): void
    {
        $doctor = Doctor::factory()->create([
            'email' => 'link.me@hospital.local',
            'password' => Hash::make('StrongPass123!'),
            'google_id' => null,
        ]);

        $currentToken = $doctor->createToken('current-device', ['doctor'])->plainTextToken;
        $otherToken = $doctor->createToken('other-device', ['doctor'])->plainTextToken;

        // 1. Mismatched Google email is rejected
        $mockMismatch = Mockery::mock(GoogleIdTokenVerifier::class);
        $mockMismatch->shouldReceive('verify')->once()->andReturn([
            'sub' => 'google-sub-mismatch',
            'email' => 'someone.else@hospital.local',
            'email_verified' => true,
            'name' => 'Other User',
        ]);
        $this->app->instance(GoogleIdTokenVerifier::class, $mockMismatch);

        $this->withHeader('Authorization', 'Bearer ' . $currentToken)
            ->postJson('/api/v1/profile/link-google', [
                'id_token' => 'token-mismatch',
                'current_password' => 'StrongPass123!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('id_token');

        // 2. Wrong password is rejected
        $mockWrongPw = Mockery::mock(GoogleIdTokenVerifier::class);
        $mockWrongPw->shouldReceive('verify')->once()->andReturn([
            'sub' => 'google-sub-valid',
            'email' => 'link.me@hospital.local',
            'email_verified' => true,
            'name' => 'Dr. Link Me',
        ]);
        $this->app->instance(GoogleIdTokenVerifier::class, $mockWrongPw);

        $this->withHeader('Authorization', 'Bearer ' . $currentToken)
            ->postJson('/api/v1/profile/link-google', [
                'id_token' => 'token-valid',
                'current_password' => 'WrongPass123!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        // 3. Valid password + matching verified email links account and revokes other tokens
        $mockOk = Mockery::mock(GoogleIdTokenVerifier::class);
        $mockOk->shouldReceive('verify')->once()->andReturn([
            'sub' => 'google-sub-valid',
            'email' => 'LINK.ME@HOSPITAL.LOCAL',
            'email_verified' => true,
            'name' => 'Dr. Link Me',
        ]);
        $this->app->instance(GoogleIdTokenVerifier::class, $mockOk);

        $this->withHeader('Authorization', 'Bearer ' . $currentToken)
            ->postJson('/api/v1/profile/link-google', [
                'id_token' => 'token-valid',
                'current_password' => 'StrongPass123!',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.doctor.is_google_linked', true);

        $doctor->refresh();
        $this->assertSame('google-sub-valid', $doctor->google_id);
        $this->assertSame(1, $doctor->tokens()->count());

        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $otherToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }

    public function test_malformed_doctor_id_is_rejected_on_email_and_google_registration(): void
    {
        foreach (['doc.rogue', 'doc space', 'doc@evil', 'doc/slash'] as $badId) {
            $this->postJson('/api/v1/auth/register', [
                'doctor_id' => $badId,
                'full_name' => 'Dr. Malformed',
                'email' => 'malformed.' . md5($badId) . '@hospital.local',
                'password' => 'StrongPass123!',
                'password_confirmation' => 'StrongPass123!',
            ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('doctor_id');

            $this->postJson('/api/v1/auth/google', [
                'id_token' => 'some-token',
                'doctor_id' => $badId,
            ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('doctor_id');
        }
    }

    public function test_login_rate_limiter_blocks_password_spraying_per_ip(): void
    {
        // 20 distinct emails from the same IP should trigger the per-IP limit on the 21st request
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => "spray{$i}@hospital.local",
                'password' => 'WrongPassword1!',
            ])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => 'spray20@hospital.local',
            'password' => 'WrongPassword1!',
        ])->assertStatus(429);
    }

    public function test_non_scalar_inputs_return_422_instead_of_500(): void
    {
        $doctor = Doctor::factory()->create();
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;
        $patient = Patient::factory()->create(['patient_id' => 'PAT-ARR-01']);

        // Array email on login
        $this->postJson('/api/v1/auth/login', [
            'email' => ['array@hospital.local'],
            'password' => 'StrongPass123!',
        ])->assertStatus(422);

        // Array email on profile update
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->patchJson('/api/v1/profile', [
                'email' => ['array@hospital.local'],
            ])->assertStatus(422);

        // Array since query param on clinical updates index
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/patients/' . $patient->patient_id . '/updates?since[]=2026-01-01')
            ->assertStatus(422);
    }

    public function test_email_normalization_enforces_case_insensitive_uniqueness_and_login(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'doctor_id' => 'DOC-CASE-01',
            'full_name' => 'Dr. Mixed Case',
            'email' => '  Mixed.Case@Hospital.Local  ',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ])->assertStatus(202);

        $this->assertDatabaseHas('doctors', [
            'doctor_id' => 'DOC-CASE-01',
            'email' => 'mixed.case@hospital.local',
        ]);

        // Duplicate with different casing is rejected
        $this->postJson('/api/v1/auth/register', [
            'doctor_id' => 'DOC-CASE-02',
            'full_name' => 'Dr. Duplicate Case',
            'email' => 'MIXED.CASE@hospital.local',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        // Approve and login using uppercase email
        Doctor::findOrFail('DOC-CASE-01')->approve();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'MIXED.CASE@HOSPITAL.LOCAL',
            'password' => 'StrongPass123!',
        ])->assertStatus(200);
    }

    public function test_pre_promotion_doctor_token_without_admin_ability_is_rejected_by_admin_middleware(): void
    {
        $doctor = Doctor::factory()->create(['is_admin' => false]);
        $doctorOnlyToken = $doctor->createToken('old-device', ['doctor'])->plainTextToken;

        // Promote doctor in DB without issuing a new admin token
        $doctor->makeAdmin();

        $this->withHeader('Authorization', 'Bearer ' . $doctorOnlyToken)
            ->getJson('/api/v1/admin/doctors')
            ->assertStatus(403)
            ->assertJson(['error' => ['code' => 'forbidden']]);
    }

    public function test_api_responses_include_security_and_no_cache_headers(): void
    {
        $doctor = Doctor::factory()->create();
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/me');

        $response->assertStatus(200);
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertHeader('Pragma', 'no-cache');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));

        // Disallowed CORS origin should not receive Access-Control-Allow-Origin
        $corsResponse = $this->withHeaders([
            'Origin' => 'https://evil.example.com',
            'Authorization' => 'Bearer ' . $token,
        ])->getJson('/api/v1/auth/me');

        $this->assertNull($corsResponse->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_empty_idempotency_key_header_returns_422(): void
    {
        $doctor = Doctor::factory()->create();
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;
        $patient = Patient::factory()->create(['patient_id' => 'PAT-IDEM-01']);

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => '',
        ])->postJson('/api/v1/patients/' . $patient->patient_id . '/updates', [
            'content' => 'Vitals checked and stable.',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('idempotency_key');
    }

    public function test_clinical_update_model_blocks_eloquent_updates(): void
    {
        $doctor = Doctor::factory()->create();
        $patient = Patient::factory()->create();
        $update = ClinicalUpdate::factory()->create([
            'doctor_id' => $doctor->doctor_id,
            'patient_id' => $patient->patient_id,
            'content' => 'Original note.',
        ]);

        $this->expectException(LogicException::class);
        $update->update(['content' => 'Tampered note.']);
    }

    public function test_malformed_google_jwks_payload_returns_503_and_is_not_cached(): void
    {
        Cache::forget('google_openid_jwks');

        Http::fake([
            'https://www.googleapis.com/oauth2/v3/certs' => Http::response('not-json', 200),
        ]);

        $this->postJson('/api/v1/auth/google', ['id_token' => 'header.payload.sig'])
            ->assertStatus(503)
            ->assertJson(['error' => ['code' => 'service_unavailable']]);

        $this->assertNull(Cache::get('google_openid_jwks'));
    }

    public function test_doctor_and_patient_id_patterns_are_decoupled_and_work_independently(): void
    {
        $admin = Doctor::factory()->admin()->create(['doctor_id' => 'DOC-PAT-ADMIN']);
        $adminToken = $admin->createToken('admin-device', ['doctor', 'admin'])->plainTextToken;

        // 1. Verify config/hospital.php default for doctor_id_pattern ignores HOSPITAL_PATIENT_ID_PATTERN
        $previousPatientEnv = $_ENV['HOSPITAL_PATIENT_ID_PATTERN'] ?? null;
        $previousDoctorEnv = $_ENV['HOSPITAL_DOCTOR_ID_PATTERN'] ?? null;
        putenv('HOSPITAL_PATIENT_ID_PATTERN=/^PAT-\d{5}$/');
        $_ENV['HOSPITAL_PATIENT_ID_PATTERN'] = '/^PAT-\d{5}$/';
        putenv('HOSPITAL_DOCTOR_ID_PATTERN');
        unset($_ENV['HOSPITAL_DOCTOR_ID_PATTERN']);

        try {
            /** @var array<string, mixed> $hospitalConfig */
            $hospitalConfig = require config_path('hospital.php');
            $this->assertSame('/^PAT-\d{5}$/', $hospitalConfig['patient_id_pattern']);
            $this->assertSame('/^[A-Za-z0-9\-_]+$/', $hospitalConfig['doctor_id_pattern']);
        } finally {
            if ($previousPatientEnv === null) {
                putenv('HOSPITAL_PATIENT_ID_PATTERN');
                unset($_ENV['HOSPITAL_PATIENT_ID_PATTERN']);
            } else {
                putenv('HOSPITAL_PATIENT_ID_PATTERN=' . $previousPatientEnv);
                $_ENV['HOSPITAL_PATIENT_ID_PATTERN'] = $previousPatientEnv;
            }

            if ($previousDoctorEnv !== null) {
                putenv('HOSPITAL_DOCTOR_ID_PATTERN=' . $previousDoctorEnv);
                $_ENV['HOSPITAL_DOCTOR_ID_PATTERN'] = $previousDoctorEnv;
            }
        }

        // 2. Restricting patient_id_pattern does not affect doctor registration
        config([
            'hospital.patient_id_pattern' => '/^PAT-\d{5}$/',
            'hospital.doctor_id_pattern' => '/^[A-Za-z0-9\-_]+$/',
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/patients', [
                'patient_id' => 'INVALID-PAT',
                'full_name' => 'Baby Invalid',
                'date_of_birth' => '2024-01-15',
                'gender' => 'male',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('patient_id');

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/patients', [
                'patient_id' => 'PAT-12345',
                'full_name' => 'Baby Valid',
                'date_of_birth' => '2024-01-15',
                'gender' => 'male',
            ])
            ->assertStatus(201);

        $this->postJson('/api/v1/auth/register', [
            'doctor_id' => 'CUSTOM-DOC-ALPHA',
            'full_name' => 'Dr. Independent',
            'email' => 'independent.doc@hospital.local',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ])->assertStatus(202);

        // 3. Restricting doctor_id_pattern works independently without restricting patient creation
        config([
            'hospital.patient_id_pattern' => '/^[A-Za-z0-9\-_]+$/',
            'hospital.doctor_id_pattern' => '/^DOC-\d{4}$/',
        ]);

        $this->postJson('/api/v1/auth/register', [
            'doctor_id' => 'WRONG-DOC-ID',
            'full_name' => 'Dr. Wrong Pattern',
            'email' => 'wrong.pattern@hospital.local',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('doctor_id');

        $this->postJson('/api/v1/auth/register', [
            'doctor_id' => 'DOC-4321',
            'full_name' => 'Dr. Matching Pattern',
            'email' => 'matching.pattern@hospital.local',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ])->assertStatus(202);

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/patients', [
                'patient_id' => 'ANY-PATIENT-ABC',
                'full_name' => 'Baby Unconstrained',
                'date_of_birth' => '2024-02-20',
                'gender' => 'female',
            ])
            ->assertStatus(201);
    }
}
