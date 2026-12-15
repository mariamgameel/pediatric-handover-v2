<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\ClinicalUpdates;

use App\Models\ClinicalUpdate;
use App\Models\Doctor;
use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecentClinicalUpdatesApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_request_returns_401(): void
    {
        $response = $this->getJson('/api/v1/updates/recent');

        $response->assertStatus(401)
            ->assertJson([
                'success' => false,
                'error' => ['code' => 'unauthenticated'],
            ]);
    }

    public function test_pending_doctor_token_is_rejected_with_403(): void
    {
        $pendingDoctor = Doctor::factory()->pending()->create();
        $token = $pendingDoctor->createToken('test-device')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/updates/recent');

        $response->assertStatus(403)
            ->assertJson([
                'success' => false,
                'error' => ['code' => 'account_pending_approval'],
            ]);
    }

    public function test_deactivated_doctor_token_is_rejected_with_401(): void
    {
        $doctor = Doctor::factory()->create();
        $token = $doctor->createToken('test-device')->plainTextToken;
        $doctor->delete();

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/updates/recent');

        $response->assertStatus(401)
            ->assertJson([
                'success' => false,
                'error' => ['code' => 'unauthenticated'],
            ]);
    }

    public function test_active_doctor_can_read_recent_updates_across_patients_with_exact_shape(): void
    {
        $viewer = Doctor::factory()->create([
            'is_admin' => false,
        ]);
        $activeAuthor = Doctor::factory()->create([
            'doctor_id' => 'DOC-ACT-01',
            'full_name' => 'Dr. Active Author',
            'email' => 'secret.author@hospital.local',
            'phone_number' => '+201009999999',
        ]);
        $deactivatedAuthor = Doctor::factory()->create([
            'doctor_id' => 'DOC-DEL-01',
            'full_name' => 'Dr. Former Author',
        ]);

        $patientA = Patient::factory()->create([
            'patient_id' => 'PAT-REC-A',
            'full_name' => 'Patient Alpha',
            'date_of_birth' => '2024-01-10',
        ]);
        $patientB = Patient::factory()->create([
            'patient_id' => 'PAT-REC-B',
            'full_name' => 'Patient Beta',
            'date_of_birth' => '2023-05-20',
        ]);

        $older = ClinicalUpdate::factory()->create([
            'patient_id' => $patientA->patient_id,
            'doctor_id' => $deactivatedAuthor->doctor_id,
            'content' => 'Older note on Alpha.',
            'created_at' => now()->subHours(2),
            'updated_at' => now()->subHours(2),
        ]);

        $correction = ClinicalUpdate::factory()->create([
            'patient_id' => $patientA->patient_id,
            'doctor_id' => $activeAuthor->doctor_id,
            'content' => 'Correction to older note.',
            'corrects_update_id' => $older->update_id,
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);

        $newest = ClinicalUpdate::factory()->create([
            'patient_id' => $patientB->patient_id,
            'doctor_id' => $activeAuthor->doctor_id,
            'content' => 'Newest note on Beta.',
            'created_at' => now()->subMinutes(10),
            'updated_at' => now()->subMinutes(10),
        ]);

        $deactivatedAuthor->delete();

        $token = $viewer->createToken('test-device')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/updates/recent');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', null)
            ->assertJsonCount(3, 'data')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    '*' => [
                        'update_id',
                        'patient_id',
                        'patient' => ['patient_id', 'full_name'],
                        'content',
                        'author' => ['doctor_id', 'full_name', 'is_deactivated'],
                        'corrects_update_id',
                        'created_at',
                        'corrections_count',
                    ],
                ],
                'meta' => [
                    'per_page',
                    'next_cursor',
                    'prev_cursor',
                    'has_more',
                ],
            ]);

        $items = $response->json('data');

        // Ordered newest first
        $this->assertSame($newest->update_id, $items[0]['update_id']);
        $this->assertSame('PAT-REC-B', $items[0]['patient']['patient_id']);
        $this->assertSame('Patient Beta', $items[0]['patient']['full_name']);
        $this->assertSame(0, $items[0]['corrections_count']);

        $this->assertSame($correction->update_id, $items[1]['update_id']);
        $this->assertSame($older->update_id, $items[1]['corrects_update_id']);

        $this->assertSame($older->update_id, $items[2]['update_id']);
        $this->assertTrue($items[2]['author']['is_deactivated']);
        $this->assertSame(1, $items[2]['corrections_count']);

        // Ensure no sensitive fields leak on patient or author
        foreach ($items as $item) {
            $this->assertSame(['patient_id', 'full_name'], array_keys($item['patient']));
            $this->assertSame(['doctor_id', 'full_name', 'is_deactivated'], array_keys($item['author']));
        }
    }

    public function test_cursor_pagination_and_filters_work_correctly(): void
    {
        $doctorA = Doctor::factory()->create(['doctor_id' => 'DOC-FLT-A']);
        $doctorB = Doctor::factory()->create(['doctor_id' => 'DOC-FLT-B']);
        $patient1 = Patient::factory()->create(['patient_id' => 'PAT-FLT-1']);
        $patient2 = Patient::factory()->create(['patient_id' => 'PAT-FLT-2']);

        $baseTime = now()->subHours(5);

        $u1 = ClinicalUpdate::factory()->create([
            'patient_id' => $patient1->patient_id,
            'doctor_id' => $doctorA->doctor_id,
            'created_at' => $baseTime->copy()->addMinutes(10),
        ]);
        $u2 = ClinicalUpdate::factory()->create([
            'patient_id' => $patient2->patient_id,
            'doctor_id' => $doctorB->doctor_id,
            'created_at' => $baseTime->copy()->addMinutes(20),
        ]);
        $u3 = ClinicalUpdate::factory()->create([
            'patient_id' => $patient1->patient_id,
            'doctor_id' => $doctorA->doctor_id,
            'created_at' => $baseTime->copy()->addMinutes(30),
        ]);

        $token = $doctorA->createToken('test-device')->plainTextToken;

        // Cursor pagination with per_page=2
        $page1 = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/updates/recent?per_page=2');

        $page1->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.has_more', true);

        $cursor = (string) $page1->json('meta.next_cursor');
        $this->assertNotEmpty($cursor);

        $page2 = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/updates/recent?per_page=2&cursor=' . urlencode($cursor));

        $page2->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.has_more', false);

        $allIds = array_merge(
            array_column($page1->json('data'), 'update_id'),
            array_column($page2->json('data'), 'update_id')
        );
        $this->assertSame([$u3->update_id, $u2->update_id, $u1->update_id], $allIds);

        // Filter by doctor_id
        $byDoctor = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/updates/recent?doctor_id=DOC-FLT-A');

        $byDoctor->assertStatus(200)->assertJsonCount(2, 'data');
        $this->assertSame([$u3->update_id, $u1->update_id], array_column($byDoctor->json('data'), 'update_id'));

        // Filter by since
        $sinceIso = $baseTime->copy()->addMinutes(15)->toIso8601ZuluString();
        $sinceResp = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/updates/recent?since=' . urlencode((string) $sinceIso));

        $sinceResp->assertStatus(200)->assertJsonCount(2, 'data');
        $this->assertSame([$u3->update_id, $u2->update_id], array_column($sinceResp->json('data'), 'update_id'));

        // Validation errors
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/updates/recent?per_page=51&doctor_id=bad%20id!&since=not-a-date')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_query_count_remains_constant_without_n_plus_one(): void
    {
        $viewer = Doctor::factory()->create();

        $doctors = Doctor::factory()->count(4)->create();
        $patients = Patient::factory()->count(6)->create();

        // Seed 2 updates across 2 patients and 2 doctors
        ClinicalUpdate::factory()->create([
            'patient_id' => $patients[0]->patient_id,
            'doctor_id' => $doctors[0]->doctor_id,
        ]);
        ClinicalUpdate::factory()->create([
            'patient_id' => $patients[1]->patient_id,
            'doctor_id' => $doctors[1]->doctor_id,
        ]);

        // Measure endpoint queries (clinical_updates + eager-loaded doctors + eager-loaded patients)
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/v1/updates/recent?per_page=20')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
        $smallQueryCount = count(DB::getQueryLog());

        // Seed 10 more updates across 6 patients and 4 doctors
        for ($i = 0; $i < 10; $i++) {
            ClinicalUpdate::factory()->create([
                'patient_id' => $patients[$i % 6]->patient_id,
                'doctor_id' => $doctors[$i % 4]->doctor_id,
            ]);
        }

        DB::flushQueryLog();
        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/v1/updates/recent?per_page=20')
            ->assertStatus(200)
            ->assertJsonCount(12, 'data');
        $largeQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(
            $smallQueryCount,
            $largeQueryCount,
            "Expected constant query count without N+1 queries (2 rows: {$smallQueryCount}, 12 rows: {$largeQueryCount})."
        );
        // 4 constant queries: clinical_updates + doctors + patients + clinical_observations (no N+1)
        $this->assertLessThanOrEqual(4, $largeQueryCount);
    }
}
