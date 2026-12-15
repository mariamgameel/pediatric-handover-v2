<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ClinicalObservation;
use App\Models\ClinicalUpdate;
use App\Models\Doctor;
use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class ProductionReadinessFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_observation_decimal_precision_validation_rejects_excess_decimals_without_rounding(): void
    {
        $doctor = Doctor::factory()->create(['doctor_id' => 'DOC-PREC-01']);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;
        Patient::factory()->create(['patient_id' => 'PAT-PREC-01']);

        // Reject >2 decimal places (JSON number and numeric string)
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-PREC-01/updates', [
                'observations' => [
                    ['type' => 'temperature', 'value' => 37.126, 'unit' => '°C'],
                    ['type' => 'weight', 'value' => '8.555', 'unit' => 'kg'],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['observations.0.value', 'observations.1.value']);

        // Reject scientific notation string
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-PREC-01/updates', [
                'observations' => [
                    ['type' => 'temperature', 'value' => '3.7e1', 'unit' => '°C'],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['observations.0.value']);

        // Ensure zero partial updates or observations were persisted
        $this->assertSame(0, DB::table('clinical_updates')->count());
        $this->assertSame(0, DB::table('clinical_observations')->count());

        // Accept valid 0, 1, and 2 decimal places without rounding
        $res = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-PREC-01/updates', [
                'observations' => [
                    ['type' => 'heart_rate', 'value' => 110, 'unit' => 'bpm'],
                    ['type' => 'temperature', 'value' => 37.4, 'unit' => '°C'],
                    ['type' => 'weight', 'value' => '8.25', 'unit' => 'kg'],
                ],
            ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.update.observations.0.value', 110)
            ->assertJsonPath('data.update.observations.1.value', 37.4)
            ->assertJsonPath('data.update.observations.2.value', 8.25);

        $storedValues = ClinicalObservation::query()
            ->orderBy('observation_id')
            ->get()
            ->pluck('value')
            ->all();

        $this->assertSame(['110.00', '37.40', '8.25'], $storedValues);
    }

    public function test_timestamps_require_explicit_timezone_offset_and_idempotent_retry_handles_milliseconds(): void
    {
        $admin = Doctor::factory()->admin()->create(['doctor_id' => 'DOC-TZ-01']);
        $token = $admin->createToken('device', ['doctor', 'admin'])->plainTextToken;
        Patient::factory()->create(['patient_id' => 'PAT-TZ-01']);

        // Timezone-free observed_at -> 422
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-TZ-01/updates', [
                'observations' => [
                    [
                        'type' => 'temperature',
                        'value' => 37.2,
                        'unit' => '°C',
                        'observed_at' => '2026-12-15 10:00:00',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('observations.0.observed_at');

        // Timezone-free status effective_at -> 422
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-TZ-01/status', [
                'status' => 'discharged',
                'effective_at' => '2026-12-15T10:00:00',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('effective_at');

        // Timezone-free admitted_at on admin create -> 422
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/patients', [
                'patient_id' => 'PAT-TZ-02',
                'full_name' => 'Baby Timezone Test',
                'date_of_birth' => '2025-01-01',
                'gender' => 'male',
                'admitted_at' => '2026-12-15 10:00:00',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('admitted_at');

        // Explicit Cairo +02:00 offset with non-zero milliseconds is normalized to UTC whole second
        $idemKey = 'obs-ms-retry-key-001';
        $payload = [
            'observations' => [
                [
                    'type' => 'temperature',
                    'value' => 37.2,
                    'unit' => '°C',
                    'observed_at' => '2026-12-15T12:00:00.427+02:00',
                ],
            ],
        ];

        $createRes = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => $idemKey,
        ])->postJson('/api/v1/patients/PAT-TZ-01/updates', $payload);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.update.observations.0.observed_at', '2026-12-15T10:00:00Z');

        $updateId = (string) $createRes->json('data.update.update_id');

        // Exact retry with the same milliseconds MUST replay 200 (not false 409)
        $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => $idemKey,
        ])->postJson('/api/v1/patients/PAT-TZ-01/updates', $payload)
            ->assertStatus(200)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.update.update_id', $updateId);

        // Changing the observed_at second with same key MUST still conflict 409
        $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => $idemKey,
        ])->postJson('/api/v1/patients/PAT-TZ-01/updates', [
            'observations' => [
                [
                    'type' => 'temperature',
                    'value' => 37.2,
                    'unit' => '°C',
                    'observed_at' => '2026-12-15T12:00:01.427+02:00',
                ],
            ],
        ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'idempotency_key_conflict');
    }

    public function test_client_capability_negotiation_protects_legacy_clients_on_observation_only_reads(): void
    {
        $doctor = Doctor::factory()->create(['doctor_id' => 'DOC-CAP-01']);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;
        Patient::factory()->create(['patient_id' => 'PAT-CAP-TEXT']);
        Patient::factory()->create(['patient_id' => 'PAT-CAP-OBS']);

        // Text-only update on PAT-CAP-TEXT
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-CAP-TEXT/updates', [
                'content' => 'Standard text handover.',
            ])
            ->assertStatus(201);

        // Observation-only update (content = null) on PAT-CAP-OBS
        $obsRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-CAP-OBS/updates', [
                'observations' => [
                    ['type' => 'oxygen_saturation', 'value' => 97, 'unit' => '%'],
                ],
            ])
            ->assertStatus(201);
        $obsUpdateId = (string) $obsRes->json('data.update.update_id');

        // Legacy client declaring X-Client-Schema-Version: 1 can still read text-only timeline
        $this->flushHeaders()->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'X-Client-Schema-Version' => '1',
        ])->getJson('/api/v1/patients/PAT-CAP-TEXT/updates')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Legacy client reading observation-only timeline / recent / show receives 426 client_upgrade_required
        foreach ([
            '/api/v1/patients/PAT-CAP-OBS/updates',
            '/api/v1/updates/recent',
            "/api/v1/updates/{$obsUpdateId}",
        ] as $endpoint) {
            $this->flushHeaders()->withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'X-Client-Schema-Version' => '1',
            ])->getJson($endpoint)
                ->assertStatus(426)
                ->assertHeader('X-Required-Client-Capabilities', 'observation-only-updates')
                ->assertJsonPath('error.code', 'client_upgrade_required');
        }

        // When strict capability enforcement config is enabled, headerless clients also get 426 on null-content reads
        config(['hospital.enforce_observation_only_client_capability' => true]);

        $this->flushHeaders()->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/patients/PAT-CAP-OBS/updates')
            ->assertStatus(426)
            ->assertJsonPath('error.code', 'client_upgrade_required');

        // Capable clients sending X-Client-Capabilities: observation-only-updates succeed with 200
        $this->flushHeaders()->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'X-Client-Capabilities' => 'observation-only-updates',
        ])->getJson('/api/v1/patients/PAT-CAP-OBS/updates')
            ->assertStatus(200)
            ->assertHeader('X-Contains-Observation-Only-Updates', 'true')
            ->assertJsonPath('data.0.content', null)
            ->assertJsonPath('data.0.observations.0.value', 97);
    }

    public function test_patient_status_history_api_includes_coverage_metadata_for_empty_and_populated_histories(): void
    {
        $doctor = Doctor::factory()->create(['doctor_id' => 'DOC-HIST-01']);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;
        Patient::factory()->create(['patient_id' => 'PAT-HIST-01']);

        // Empty history clearly explains tracking scope in meta
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/patients/PAT-HIST-01/status-history')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total_events', 0)
            ->assertJsonPath('meta.history_scope', 'recorded_transitions_only')
            ->assertJsonPath(
                'meta.coverage_note',
                'Status history includes transitions recorded since admission-status tracking began. An empty history does not indicate that no earlier admissions or transfers occurred.'
            );

        // Record one transition -> meta reflects 1 event with same coverage note
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-HIST-01/status', [
                'status' => 'discharged',
                'effective_at' => '2026-12-15T10:30:00Z',
            ])
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/patients/PAT-HIST-01/status-history')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total_events', 1)
            ->assertJsonPath('meta.history_scope', 'recorded_transitions_only');
    }

    public function test_migration_000002_down_aborts_before_schema_changes_when_null_content_exists_and_succeeds_otherwise(): void
    {
        $migration = require database_path('migrations/2026_12_15_000002_add_urgency_and_nullable_content_to_clinical_updates_table.php');

        $doctor = Doctor::factory()->create(['doctor_id' => 'DOC-MIG-01']);
        $patient = Patient::factory()->create(['patient_id' => 'PAT-MIG-01']);

        // 1. Safe rollback case (only non-null content rows exist)
        ClinicalUpdate::factory()->create([
            'patient_id' => $patient->patient_id,
            'doctor_id' => $doctor->doctor_id,
            'content' => 'Non-null update',
        ]);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('clinical_updates', 'is_urgent'));
        $this->assertFalse(Schema::hasColumn('clinical_updates', 'urgency_reason'));

        // Re-apply up() to restore schema
        $migration->up();
        $this->assertTrue(Schema::hasColumn('clinical_updates', 'is_urgent'));
        $this->assertTrue(Schema::hasColumn('clinical_updates', 'urgency_reason'));

        // 2. Blocked rollback case (an observation-only NULL content row exists)
        $nullUpdate = ClinicalUpdate::create([
            'patient_id' => $patient->patient_id,
            'doctor_id' => $doctor->doctor_id,
            'content' => null,
            'is_urgent' => true,
            'urgency_reason' => 'Tachycardia alert',
        ]);

        $threw = false;
        try {
            $migration->down();
        } catch (RuntimeException $e) {
            $threw = true;
            $this->assertStringContainsString('NULL content', $e->getMessage());
        }

        $this->assertTrue($threw, 'Expected migration down() to abort when NULL content rows exist.');

        // Verify schema and clinical row were NOT partially modified
        $this->assertTrue(Schema::hasColumn('clinical_updates', 'is_urgent'));
        $this->assertTrue(Schema::hasColumn('clinical_updates', 'urgency_reason'));

        $row = DB::table('clinical_updates')->where('update_id', $nullUpdate->update_id)->first();
        $this->assertNotNull($row);
        $this->assertNull($row->content);
        $this->assertSame(1, (int) $row->is_urgent);
        $this->assertSame('Tachycardia alert', $row->urgency_reason);
    }
}
