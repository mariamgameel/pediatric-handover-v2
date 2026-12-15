<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ClinicalObservation;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientStatusEvent;
use App\Services\AuditService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class FiveFeaturesTest extends TestCase
{
    use RefreshDatabase;

    public function test_any_active_doctor_can_record_patient_status_transitions_and_view_history(): void
    {
        $doctor = Doctor::factory()->create(['doctor_id' => 'DOC-STAT-01', 'is_admin' => false]);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;

        $patient = Patient::factory()->create(['patient_id' => 'PAT-STAT-01']);
        $this->assertSame('admitted', $patient->status);

        // Transferred without destination -> 422
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-STAT-01/status', [
                'status' => 'transferred',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('transfer_destination');

        // Future effective_at -> 422
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-STAT-01/status', [
                'status' => 'discharged',
                'effective_at' => now()->addDay()->toIso8601ZuluString(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('effective_at');

        // Valid transfer transition
        $transferRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-STAT-01/status', [
                'status' => 'transferred',
                'transfer_destination' => 'PICU Bed 3',
                'status_note' => 'Moved for closer oxygen monitoring',
            ]);

        $transferRes->assertStatus(200)
            ->assertJsonPath('data.patient.status', 'transferred')
            ->assertJsonPath('data.patient.transfer_destination', 'PICU Bed 3')
            ->assertJsonPath('data.event.from_status', 'admitted')
            ->assertJsonPath('data.event.to_status', 'transferred')
            ->assertJsonPath('data.event.changed_by.doctor_id', 'DOC-STAT-01');

        // Filter patients by status
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/patients?status=transferred')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.patient_id', 'PAT-STAT-01');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/patients?status=discharged')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // History endpoint returns chronological events
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/patients/PAT-STAT-01/status-history')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.to_status', 'transferred');

        // Minimized audit log recorded without note/destination/name
        $audit = AuditLog::where('event', 'patient.status.changed')->first();
        $this->assertNotNull($audit);
        $this->assertSame('DOC-STAT-01', $audit->actor_doctor_id);
        $this->assertSame('PAT-STAT-01', $audit->target_id);
        $serializedMeta = json_encode($audit->metadata) ?: '';
        $this->assertStringNotContainsString('PICU Bed 3', $serializedMeta);
        $this->assertStringNotContainsString('closer oxygen monitoring', $serializedMeta);
    }

    public function test_patient_status_events_are_immutable_in_eloquent_and_database(): void
    {
        $doctor = Doctor::factory()->create();
        $patient = Patient::factory()->create();

        $event = PatientStatusEvent::create([
            'patient_id' => $patient->patient_id,
            'from_status' => 'admitted',
            'to_status' => 'discharged',
            'effective_at' => now()->utc(),
            'changed_by_doctor_id' => $doctor->doctor_id,
            'created_at' => now()->utc(),
        ]);

        try {
            $event->update(['to_status' => 'admitted']);
            $this->fail('Expected LogicException on Eloquent update');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        try {
            $event->delete();
            $this->fail('Expected LogicException on Eloquent delete');
        } catch (LogicException $e) {
            $this->assertStringContainsString('cannot be deleted', strtolower($e->getMessage()));
        }

        $this->expectException(QueryException::class);
        DB::statement('UPDATE patient_status_events SET to_status = ? WHERE event_id = ?', ['admitted', $event->event_id]);
    }

    public function test_observation_only_and_combined_updates_validate_ranges_units_and_idempotency(): void
    {
        $doctor = Doctor::factory()->create(['doctor_id' => 'DOC-OBS-01']);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;
        $patient = Patient::factory()->create(['patient_id' => 'PAT-OBS-01']);

        // Reject out-of-range temperature and wrong unit (no silent conversion)
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-OBS-01/updates', [
                'observations' => [
                    ['type' => 'temperature', 'value' => 98.6, 'unit' => '°F'],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['observations.0.unit', 'observations.0.value']);

        // Reject empty content AND empty observations
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-OBS-01/updates', [
                'content' => '   ',
                'observations' => [],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('content');

        // Valid observation-only update (content is null, never fabricated text)
        $idemKey = 'obs-only-key-12345';
        $payload = [
            'observations' => [
                ['type' => 'temperature', 'value' => 37.4, 'unit' => '°C'],
                ['type' => 'oxygen_saturation', 'value' => 98, 'unit' => '%'],
            ],
        ];

        $createRes = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => $idemKey,
        ])->postJson('/api/v1/patients/PAT-OBS-01/updates', $payload);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.update.content', null)
            ->assertJsonCount(2, 'data.update.observations')
            ->assertJsonPath('data.update.observations.0.type', 'temperature')
            ->assertJsonPath('data.update.observations.0.value', 37.4)
            ->assertJsonPath('data.update.observations.0.unit', '°C');

        $updateId = (string) $createRes->json('data.update.update_id');

        // Exact retry replays with 200 Idempotent-Replayed: true
        $replayRes = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => $idemKey,
        ])->postJson('/api/v1/patients/PAT-OBS-01/updates', $payload);

        $replayRes->assertStatus(200)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.update.update_id', $updateId);

        // Mutating an observation with same Idempotency-Key returns 409 conflict
        $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => $idemKey,
        ])->postJson('/api/v1/patients/PAT-OBS-01/updates', [
            'observations' => [
                ['type' => 'temperature', 'value' => 38.9, 'unit' => '°C'],
                ['type' => 'oxygen_saturation', 'value' => 98, 'unit' => '%'],
            ],
        ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'idempotency_key_conflict');

        // Corrections can carry corrected observations while original observations remain immutable
        $correctionRes = $this->flushHeaders()->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-OBS-01/updates', [
                'corrects_update_id' => $updateId,
                'content' => 'Corrected thermometer reading.',
                'observations' => [
                    ['type' => 'temperature', 'value' => 37.1, 'unit' => '°C'],
                ],
            ]);
        $correctionRes->assertStatus(201)
            ->assertJsonPath('data.update.corrects_update_id', $updateId);

        // DB trigger blocks mutating clinical_observations
        $obs = ClinicalObservation::firstOrFail();
        $this->expectException(QueryException::class);
        DB::statement('UPDATE clinical_observations SET value = 36.00 WHERE observation_id = ?', [$obs->observation_id]);
    }

    public function test_urgency_markers_validation_filtering_and_minimized_audit(): void
    {
        $doctor = Doctor::factory()->create(['doctor_id' => 'DOC-URG-01']);
        $token = $doctor->createToken('device', ['doctor'])->plainTextToken;
        $patient = Patient::factory()->create(['patient_id' => 'PAT-URG-01', 'full_name' => 'Secret Patient Name']);

        // Urgent without reason -> 422
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-URG-01/updates', [
                'content' => 'SpO2 dipping.',
                'is_urgent' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('urgency_reason');

        // Reason without is_urgent -> 422
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-URG-01/updates', [
                'content' => 'Routine note.',
                'is_urgent' => false,
                'urgency_reason' => 'Should not be accepted',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('urgency_reason');

        // Create one routine update and one urgent update
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-URG-01/updates', [
                'content' => 'Routine handover note.',
            ])->assertStatus(201);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/patients/PAT-URG-01/updates', [
                'content' => 'PRIVATE_CLINICAL_TEXT_DO_NOT_LOG',
                'is_urgent' => true,
                'urgency_reason' => 'Needs prompt senior review for tachypnea',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.update.is_urgent', true)
            ->assertJsonPath('data.update.urgency_reason', 'Needs prompt senior review for tachypnea');

        // urgent_only=true filters both patient timeline and recent activity
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/patients/PAT-URG-01/updates?urgent_only=true')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_urgent', true);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/updates/recent?urgent_only=true')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_urgent', true);

        // Audit record for clinical_update.flagged_urgent must NOT contain clinical content, reason, or patient name
        $urgentAudit = AuditLog::where('event', 'clinical_update.flagged_urgent')->first();
        $this->assertNotNull($urgentAudit);
        $serialized = json_encode($urgentAudit->toArray()) ?: '';
        $this->assertStringNotContainsString('PRIVATE_CLINICAL_TEXT_DO_NOT_LOG', $serialized);
        $this->assertStringNotContainsString('Needs prompt senior review', $serialized);
        $this->assertStringNotContainsString('Secret Patient Name', $serialized);
    }

    public function test_admin_audit_log_access_control_immutability_and_formula_safe_csv_export(): void
    {
        $doctor = Doctor::factory()->create(['doctor_id' => 'DOC-NONADMIN-01', 'is_admin' => false]);
        $doctorToken = $doctor->createToken('doc-dev', ['doctor'])->plainTextToken;

        $admin = Doctor::factory()->admin()->create(['doctor_id' => 'DOC-AUD-ADMIN']);
        $adminToken = $admin->createToken('adm-dev', ['doctor', 'admin'])->plainTextToken;

        // Ordinary doctors are forbidden from viewing or exporting audit logs
        $this->withHeader('Authorization', 'Bearer ' . $doctorToken)
            ->getJson('/api/v1/admin/audit-logs')
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer ' . $doctorToken)
            ->get('/api/v1/admin/audit-logs/export')
            ->assertStatus(403);

        // AuditService strips sensitive metadata keys and persists cleanly
        $auditService = app(AuditService::class);
        $entry = $auditService->record(
            event: 'admin.patient.created',
            actorDoctorId: 'DOC-AUD-ADMIN',
            targetType: 'patient',
            targetId: '=CMD|TEST',
            metadata: [
                'initial_status' => 'admitted',
                'content' => 'MUST_BE_STRIPPED',
                'password' => 'MUST_BE_STRIPPED',
                'patient_name' => 'MUST_BE_STRIPPED',
            ],
        );
        $this->assertNotNull($entry);
        $this->assertSame(['initial_status' => 'admitted'], $entry->metadata);

        // Admin can filter audit logs
        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->getJson('/api/v1/admin/audit-logs?event=admin.patient.created&actor_doctor_id=DOC-AUD-ADMIN')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.audit_id', $entry->audit_id);

        // CSV export neutralizes formula injection and logs a single export event without recursion
        $exportRes = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->get('/api/v1/admin/audit-logs/export?event=admin.patient.created');

        $exportRes->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $exportRes->headers->get('Content-Type'));
        $csv = (string) $exportRes->getContent();
        $this->assertStringContainsString("'=CMD|TEST", $csv);
        $this->assertStringNotContainsString('MUST_BE_STRIPPED', $csv);
        $this->assertSame(1, AuditLog::where('event', 'admin.audit.exported')->count());

        // Audit logs cannot be modified or deleted in Eloquent or raw SQL
        try {
            $entry->update(['event' => 'tampered']);
            $this->fail('Expected LogicException on AuditLog update');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        $this->expectException(QueryException::class);
        DB::statement('DELETE FROM audit_logs WHERE audit_id = ?', [$entry->audit_id]);
    }
}
