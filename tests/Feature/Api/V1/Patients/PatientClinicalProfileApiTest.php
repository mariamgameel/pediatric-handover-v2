<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Patients;

use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientClinicalProfileEvent;
use App\Services\PatientService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class PatientClinicalProfileApiTest extends TestCase
{
    use RefreshDatabase;

    protected Doctor $doctor;

    protected Doctor $otherDoctor;

    protected Doctor $admin;

    protected string $doctorToken;

    protected string $otherDoctorToken;

    protected string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->doctor = Doctor::factory()->create([
            'doctor_id' => 'DOC-CP-01',
            'full_name' => 'Dr. Amira Saleh',
            'email' => 'amira.secret@hospital.local',
            'phone_number' => '+201011112222',
            'is_admin' => false,
        ]);
        $this->doctorToken = $this->doctor->createToken('doc1', ['doctor'])->plainTextToken;

        $this->otherDoctor = Doctor::factory()->create([
            'doctor_id' => 'DOC-CP-02',
            'full_name' => 'Dr. Karim Nabil',
            'is_admin' => false,
        ]);
        $this->otherDoctorToken = $this->otherDoctor->createToken('doc2', ['doctor'])->plainTextToken;

        $this->admin = Doctor::factory()->admin()->create([
            'doctor_id' => 'DOC-CP-ADMIN',
            'full_name' => 'Dr. Admin Lead',
        ]);
        $this->adminToken = $this->admin->createToken('admin', ['doctor', 'admin'])->plainTextToken;
    }

    public function test_patients_table_has_no_weight_column(): void
    {
        $this->assertFalse(Schema::hasColumn('patients', 'weight'));
    }

    public function test_legacy_create_without_clinical_fields_sets_defaults_and_writes_no_history_event(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->postJson('/api/v1/patients', [
                'patient_id' => 'PAT-LEGACY-01',
                'full_name' => 'Baby Legacy',
                'date_of_birth' => '2025-05-01',
                'gender' => 'male',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.patient.file_number', null)
            ->assertJsonPath('data.patient.bed_number', null)
            ->assertJsonPath('data.patient.main_diagnosis', null)
            ->assertJsonPath('data.patient.associated_diagnoses', [])
            ->assertJsonPath('data.patient.allergy_status', 'unknown')
            ->assertJsonPath('data.patient.allergies', [])
            ->assertJsonPath('data.patient.responsible_doctor_id', null)
            ->assertJsonPath('data.patient.responsible_doctor', null)
            ->assertJsonPath('data.patient.latest_weight', null)
            ->assertJsonPath('data.patient.clinical_profile_last_event_id', null);

        $this->assertDatabaseCount('patient_clinical_profile_events', 0);

        // Sending only explicit defaults (allergy_status=unknown, empty lists) also writes no history event
        $defaultRes = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->postJson('/api/v1/patients', [
                'patient_id' => 'PAT-LEGACY-02',
                'full_name' => 'Baby Defaults Only',
                'date_of_birth' => '2025-05-01',
                'gender' => 'female',
                'allergy_status' => 'unknown',
                'associated_diagnoses' => [],
                'allergies' => [],
            ]);

        $defaultRes->assertStatus(201)
            ->assertJsonPath('data.patient.clinical_profile_last_event_id', null);
        $this->assertDatabaseCount('patient_clinical_profile_events', 0);

        // Such a patient can still be deleted by admin
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->deleteJson('/api/v1/admin/patients/PAT-LEGACY-02')
            ->assertStatus(200);
    }

    public function test_create_with_non_default_clinical_values_writes_initial_event_and_protects_from_deletion(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->postJson('/api/v1/patients', [
                'patient_id' => 'PAT-CLIN-INIT-01',
                'full_name' => 'Baby Nour',
                'date_of_birth' => '2025-02-10',
                'gender' => 'female',
                'file_number' => 'FILE-2026-101',
                'bed_number' => 'PICU-04',
                'main_diagnosis' => 'Acute bronchiolitis',
                'associated_diagnoses' => ['Prematurity', 'prematurity', 'Mild anemia'],
                'allergy_status' => 'has_allergies',
                'allergies' => ['Penicillin', 'Peanuts'],
                'responsible_doctor_id' => $this->doctor->doctor_id,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.patient.file_number', 'FILE-2026-101')
            ->assertJsonPath('data.patient.bed_number', 'PICU-04')
            ->assertJsonPath('data.patient.main_diagnosis', 'Acute bronchiolitis')
            ->assertJsonPath('data.patient.associated_diagnoses', ['Prematurity', 'Mild anemia'])
            ->assertJsonPath('data.patient.allergy_status', 'has_allergies')
            ->assertJsonPath('data.patient.allergies', ['Penicillin', 'Peanuts'])
            ->assertJsonPath('data.patient.responsible_doctor_id', 'DOC-CP-01');

        // responsible_doctor must strictly expose ONLY doctor_id, full_name, is_active (no email or phone)
        $respDoc = $response->json('data.patient.responsible_doctor');
        $this->assertSame(['doctor_id', 'full_name', 'is_active'], array_keys($respDoc));
        $this->assertSame('DOC-CP-01', $respDoc['doctor_id']);
        $this->assertSame('Dr. Amira Saleh', $respDoc['full_name']);
        $this->assertTrue($respDoc['is_active']);
        $this->assertArrayNotHasKey('email', $respDoc);
        $this->assertArrayNotHasKey('phone_number', $respDoc);

        $eventId = $response->json('data.patient.clinical_profile_last_event_id');
        $this->assertNotNull($eventId);

        $event = PatientClinicalProfileEvent::find($eventId);
        $this->assertNotNull($event);
        $this->assertSame('DOC-CP-01', $event->changed_by_doctor_id);
        $this->assertSame(
            ['file_number', 'bed_number', 'main_diagnosis', 'associated_diagnoses', 'allergy_status', 'allergies', 'responsible_doctor_id'],
            $event->changed_fields
        );
        $this->assertSame('unknown', $event->old_values['allergy_status']);
        $this->assertSame('has_allergies', $event->new_values['allergy_status']);

        // Protected from admin deletion because clinical profile history exists
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->deleteJson('/api/v1/admin/patients/PAT-CLIN-INIT-01')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'patient_has_clinical_updates');
        $this->assertDatabaseHas('patients', ['patient_id' => 'PAT-CLIN-INIT-01']);
    }

    public function test_create_service_rejects_non_default_clinical_values_without_actor(): void
    {
        $service = app(PatientService::class);

        $this->expectException(InvalidArgumentException::class);
        $service->create([
            'patient_id' => 'PAT-NO-ACTOR',
            'full_name' => 'Baby No Actor',
            'date_of_birth' => '2025-05-01',
            'gender' => 'male',
            'bed_number' => 'B-1',
        ], null);
    }

    public function test_any_active_doctor_can_edit_clinical_profile_while_demographics_stay_admin_only(): void
    {
        $patient = Patient::factory()->create([
            'patient_id' => 'PAT-EDIT-01',
            'full_name' => 'Original Child Name',
        ]);

        // Unauthenticated -> 401
        $this->patchJson('/api/v1/patients/PAT-EDIT-01/clinical-profile', [
            'last_event_id' => null,
            'bed_number' => 'B-1',
        ])->assertStatus(401);

        // Pending doctor -> 403
        $pending = Doctor::factory()->pending()->create(['doctor_id' => 'DOC-CP-PEND']);
        $pendingToken = $pending->createToken('p', ['doctor'])->plainTextToken;
        $this->withHeader('Authorization', 'Bearer ' . $pendingToken)
            ->patchJson('/api/v1/patients/PAT-EDIT-01/clinical-profile', [
                'last_event_id' => null,
                'bed_number' => 'B-1',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'account_pending_approval');

        $this->app['auth']->forgetGuards();

        // Demographics rejected on clinical-profile endpoint (422 prohibited)
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-EDIT-01/clinical-profile', [
                'last_event_id' => null,
                'full_name' => 'Sneaky Rename',
                'bed_number' => 'B-1',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('full_name');

        // Non-admin doctor still blocked on admin demographic PUT (403)
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->putJson('/api/v1/admin/patients/PAT-EDIT-01', [
                'full_name' => 'Sneaky Rename',
                'date_of_birth' => $patient->date_of_birth->format('Y-m-d'),
                'gender' => $patient->gender,
            ])
            ->assertStatus(403);

        // Active non-admin doctor edits clinical profile successfully
        $patchRes = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-EDIT-01/clinical-profile', [
                'last_event_id' => null,
                'file_number' => 'FILE-777',
                'bed_number' => 'WARD-A2',
                'main_diagnosis' => 'Pneumonia',
                'associated_diagnoses' => ['Asthma'],
                'allergy_status' => 'has_allergies',
                'allergies' => ['Amoxicillin'],
                'responsible_doctor_id' => $this->otherDoctor->doctor_id,
            ]);

        $patchRes->assertStatus(200)
            ->assertJsonPath('data.patient.file_number', 'FILE-777')
            ->assertJsonPath('data.patient.bed_number', 'WARD-A2')
            ->assertJsonPath('data.patient.main_diagnosis', 'Pneumonia')
            ->assertJsonPath('data.patient.associated_diagnoses', ['Asthma'])
            ->assertJsonPath('data.patient.allergy_status', 'has_allergies')
            ->assertJsonPath('data.patient.allergies', ['Amoxicillin'])
            ->assertJsonPath('data.patient.responsible_doctor.doctor_id', 'DOC-CP-02')
            ->assertJsonPath('data.patient.responsible_doctor.is_active', true)
            ->assertJsonPath('data.event.changed_by.doctor_id', 'DOC-CP-01');

        $eventId = (string) $patchRes->json('data.event.event_id');
        $this->assertSame($eventId, $patchRes->json('data.patient.clinical_profile_last_event_id'));

        // Audit log records ONLY event_id and changed_fields (never clinical values!)
        $audit = AuditLog::where('event', 'patient.clinical_profile.updated')
            ->where('target_id', 'PAT-EDIT-01')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('DOC-CP-01', $audit->actor_doctor_id);
        $this->assertSame(['event_id', 'changed_fields'], array_keys($audit->metadata ?? []));
        $this->assertSame($eventId, $audit->metadata['event_id']);
        $serializedAudit = json_encode($audit->metadata) ?: '';
        $this->assertStringNotContainsString('Pneumonia', $serializedAudit);
        $this->assertStringNotContainsString('Amoxicillin', $serializedAudit);
        $this->assertStringNotContainsString('FILE-777', $serializedAudit);
        $this->assertStringNotContainsString('WARD-A2', $serializedAudit);

        // History endpoint returns full old and new values
        $historyRes = $this->withHeader('Authorization', 'Bearer ' . $this->otherDoctorToken)
            ->getJson('/api/v1/patients/PAT-EDIT-01/clinical-profile-history');
        $historyRes->assertStatus(200)
            ->assertJsonPath('meta.total_events', 1)
            ->assertJsonPath('data.0.event_id', $eventId)
            ->assertJsonPath('data.0.old_values.main_diagnosis', null)
            ->assertJsonPath('data.0.new_values.main_diagnosis', 'Pneumonia')
            ->assertJsonPath('data.0.old_values.allergy_status', 'unknown')
            ->assertJsonPath('data.0.new_values.allergies', ['Amoxicillin']);
    }

    public function test_concurrent_edit_requires_last_event_id_and_returns_409_when_stale(): void
    {
        Patient::factory()->create(['patient_id' => 'PAT-CONC-01']);

        // Missing last_event_id -> 422
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-CONC-01/clinical-profile', [
                'bed_number' => 'B-1',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('last_event_id');

        // Doctor A succeeds with last_event_id = null
        $first = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-CONC-01/clinical-profile', [
                'last_event_id' => null,
                'bed_number' => 'B-1',
            ]);
        $first->assertStatus(200);
        $event1Id = (string) $first->json('data.event.event_id');

        $this->app['auth']->forgetGuards();

        // Doctor B submits stale last_event_id = null -> 409 clinical_profile_conflict
        $stale = $this->withHeader('Authorization', 'Bearer ' . $this->otherDoctorToken)
            ->patchJson('/api/v1/patients/PAT-CONC-01/clinical-profile', [
                'last_event_id' => null,
                'bed_number' => 'B-2',
            ]);
        $stale->assertStatus(409)
            ->assertJsonPath('error.code', 'clinical_profile_conflict')
            ->assertJsonPath('meta.current_last_event_id', $event1Id);

        // Bed number was NOT overwritten
        $this->assertSame('B-1', Patient::findOrFail('PAT-CONC-01')->bed_number);

        // Doctor B reloads and submits with current last_event_id -> 200
        $retry = $this->withHeader('Authorization', 'Bearer ' . $this->otherDoctorToken)
            ->patchJson('/api/v1/patients/PAT-CONC-01/clinical-profile', [
                'last_event_id' => $event1Id,
                'bed_number' => 'B-2',
            ]);
        $retry->assertStatus(200)
            ->assertJsonPath('data.patient.bed_number', 'B-2');

        // Stale client even on allergy status change gets 409 (not misleading 422)
        $this->withHeader('Authorization', 'Bearer ' . $this->otherDoctorToken)
            ->patchJson('/api/v1/patients/PAT-CONC-01/clinical-profile', [
                'last_event_id' => $retry->json('data.event.event_id'),
                'allergy_status' => 'has_allergies',
                'allergies' => ['Latex'],
            ])->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-CONC-01/clinical-profile', [
                'last_event_id' => $event1Id,
                'allergy_status' => 'none_known',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'clinical_profile_conflict');
    }

    public function test_allergies_require_explicit_empty_list_when_leaving_has_allergies_and_never_auto_clear(): void
    {
        Patient::factory()->create(['patient_id' => 'PAT-ALG-01']);

        // Setting has_allergies without allergies -> 422
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-ALG-01/clinical-profile', [
                'last_event_id' => null,
                'allergy_status' => 'has_allergies',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('allergies');

        // Setting allergies while status stays unknown -> 422
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-ALG-01/clinical-profile', [
                'last_event_id' => null,
                'allergies' => ['Penicillin'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('allergies');

        // Valid transition to has_allergies
        $setRes = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-ALG-01/clinical-profile', [
                'last_event_id' => null,
                'allergy_status' => 'has_allergies',
                'allergies' => ['Penicillin', 'Peanuts'],
            ]);
        $setRes->assertStatus(200);
        $eventId = (string) $setRes->json('data.event.event_id');

        // Moving to none_known WITHOUT explicit allergies: [] -> 422 (never auto-cleared!)
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-ALG-01/clinical-profile', [
                'last_event_id' => $eventId,
                'allergy_status' => 'none_known',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('allergies');

        // Moving to unknown with allergies: null -> 422
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-ALG-01/clinical-profile', [
                'last_event_id' => $eventId,
                'allergy_status' => 'unknown',
                'allergies' => null,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('allergies');

        // Allergies remain intact in DB
        $fresh = Patient::findOrFail('PAT-ALG-01');
        $this->assertSame('has_allergies', $fresh->allergy_status);
        $this->assertSame(['Penicillin', 'Peanuts'], $fresh->allergies);

        // Moving to none_known WITH explicit allergies: [] -> 200
        $clearRes = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-ALG-01/clinical-profile', [
                'last_event_id' => $eventId,
                'allergy_status' => 'none_known',
                'allergies' => [],
            ]);
        $clearRes->assertStatus(200)
            ->assertJsonPath('data.patient.allergy_status', 'none_known')
            ->assertJsonPath('data.patient.allergies', []);
    }

    public function test_file_number_uniqueness_and_active_responsible_doctor_enforcement(): void
    {
        Patient::factory()->create(['patient_id' => 'PAT-UNIQ-01', 'file_number' => 'FN-100']);
        Patient::factory()->create(['patient_id' => 'PAT-UNIQ-02', 'file_number' => null]);

        // Duplicate file_number rejected on PATCH
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-UNIQ-02/clinical-profile', [
                'last_event_id' => null,
                'file_number' => 'FN-100',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file_number');

        // Keeping own file_number on PAT-UNIQ-01 succeeds (no-op returns event: null)
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-UNIQ-01/clinical-profile', [
                'last_event_id' => null,
                'file_number' => 'FN-100',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.event', null);

        // Pending or deactivated doctor rejected for responsible_doctor_id
        $pending = Doctor::factory()->pending()->create(['doctor_id' => 'DOC-INACTIVE-P']);
        $deactivated = Doctor::factory()->create(['doctor_id' => 'DOC-INACTIVE-D']);
        $deactivated->delete();

        foreach ([$pending->doctor_id, $deactivated->doctor_id, 'DOC-NON-EXISTENT'] as $badId) {
            $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
                ->patchJson('/api/v1/patients/PAT-UNIQ-02/clinical-profile', [
                    'last_event_id' => null,
                    'responsible_doctor_id' => $badId,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('responsible_doctor_id');
        }

        // Assign active doctor, then later deactivate them -> profile exposes is_active: false
        $assignRes = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson('/api/v1/patients/PAT-UNIQ-02/clinical-profile', [
                'last_event_id' => null,
                'responsible_doctor_id' => $this->otherDoctor->doctor_id,
            ]);
        $assignRes->assertStatus(200)
            ->assertJsonPath('data.patient.responsible_doctor.is_active', true);

        $this->otherDoctor->delete();

        $showRes = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->getJson('/api/v1/patients/PAT-UNIQ-02');
        $showRes->assertStatus(200)
            ->assertJsonPath('data.patient.responsible_doctor.doctor_id', 'DOC-CP-02')
            ->assertJsonPath('data.patient.responsible_doctor.full_name', 'Dr. Karim Nabil')
            ->assertJsonPath('data.patient.responsible_doctor.is_active', false);

        // Directory active_only=true excludes deactivated doctors
        $dirActive = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->getJson('/api/v1/doctors/directory?active_only=true');
        $dirActive->assertStatus(200);
        $activeIds = collect($dirActive->json('data'))->pluck('doctor_id')->all();
        $this->assertNotContains('DOC-CP-02', $activeIds);
        $this->assertContains('DOC-CP-01', $activeIds);
    }

    public function test_latest_weight_with_correction_containing_weight_never_returns_original(): void
    {
        Patient::factory()->create(['patient_id' => 'PAT-WT-01']);

        // Original update with accidentally wrong weight (and even later observed_at)
        $origRes = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->postJson('/api/v1/patients/PAT-WT-01/updates', [
                'content' => 'Initial admission vitals',
                'observations' => [
                    [
                        'type' => 'weight',
                        'value' => 18.5,
                        'unit' => 'kg',
                        'observed_at' => '2026-12-20T10:00:00Z',
                    ],
                ],
            ]);
        $origRes->assertStatus(201);
        $origUpdateId = (string) $origRes->json('data.update.update_id');

        // Correction with corrected weight (even with earlier observed_at)
        $corrRes = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->postJson('/api/v1/patients/PAT-WT-01/updates', [
                'corrects_update_id' => $origUpdateId,
                'content' => 'Corrected scale reading',
                'observations' => [
                    [
                        'type' => 'weight',
                        'value' => 8.5,
                        'unit' => 'kg',
                        'observed_at' => '2026-12-20T09:50:00Z',
                    ],
                ],
            ]);
        $corrRes->assertStatus(201);
        $corrUpdateId = (string) $corrRes->json('data.update.update_id');

        $show = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->getJson('/api/v1/patients/PAT-WT-01');

        $show->assertStatus(200)
            ->assertJsonPath('data.patient.latest_weight.update_id', $corrUpdateId)
            ->assertJsonPath('data.patient.latest_weight.value', 8.5)
            ->assertJsonPath('data.patient.latest_weight.unit', 'kg')
            ->assertJsonPath('data.patient.latest_weight.observed_at', '2026-12-20T09:50:00Z')
            ->assertJsonPath('data.patient.latest_weight.source_corrected', false);
    }

    public function test_latest_weight_when_correction_has_no_weight_sets_source_corrected_true(): void
    {
        Patient::factory()->create(['patient_id' => 'PAT-WT-02']);

        $origRes = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->postJson('/api/v1/patients/PAT-WT-02/updates', [
                'content' => 'Weighed on ward scale',
                'observations' => [
                    [
                        'type' => 'weight',
                        'value' => 9.25,
                        'unit' => 'kg',
                        'observed_at' => '2026-12-20T08:00:00Z',
                    ],
                ],
            ]);
        $origRes->assertStatus(201);
        $origUpdateId = (string) $origRes->json('data.update.update_id');

        // Correction with text only (no weight observation)
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->postJson('/api/v1/patients/PAT-WT-02/updates', [
                'corrects_update_id' => $origUpdateId,
                'content' => 'Clarified feeding plan in note.',
            ])
            ->assertStatus(201);

        $show = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->getJson('/api/v1/patients/PAT-WT-02');

        $show->assertStatus(200)
            ->assertJsonPath('data.patient.latest_weight.update_id', $origUpdateId)
            ->assertJsonPath('data.patient.latest_weight.value', 9.25)
            ->assertJsonPath('data.patient.latest_weight.unit', 'kg')
            ->assertJsonPath('data.patient.latest_weight.observed_at', '2026-12-20T08:00:00Z')
            ->assertJsonPath('data.patient.latest_weight.source_corrected', true);
    }

    public function test_late_correction_of_old_weight_copies_observed_at_and_does_not_override_newer_weight_and_supports_idempotent_retry(): void
    {
        Patient::factory()->create(['patient_id' => 'PAT-WT-03']);

        Carbon::setTestNow(Carbon::parse('2026-12-20T08:00:00Z'));
        try {
            // Day 1 weight update
            $oldRes = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
                ->postJson('/api/v1/patients/PAT-WT-03/updates', [
                    'observations' => [
                        [
                            'type' => 'weight',
                            'value' => 7.0,
                            'unit' => 'kg',
                            'observed_at' => '2026-12-20T08:00:00Z',
                        ],
                    ],
                ]);
            $oldRes->assertStatus(201);
            $oldUpdateId = (string) $oldRes->json('data.update.update_id');

            // Day 2 newer weight update
            Carbon::setTestNow(Carbon::parse('2026-12-21T08:00:00Z'));
            $newerRes = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
                ->postJson('/api/v1/patients/PAT-WT-03/updates', [
                    'observations' => [
                        [
                            'type' => 'weight',
                            'value' => 7.4,
                            'unit' => 'kg',
                            'observed_at' => '2026-12-21T08:00:00Z',
                        ],
                    ],
                ]);
            $newerRes->assertStatus(201);
            $newerUpdateId = (string) $newerRes->json('data.update.update_id');

            // Day 3: late correction of Day 1's weight WITHOUT observed_at -> must copy 2026-12-20T08:00:00Z
            Carbon::setTestNow(Carbon::parse('2026-12-22T12:00:00Z'));
            $idemKey = 'wt-corr-idem-key-001';
            $corrPayload = [
                'corrects_update_id' => $oldUpdateId,
                'content' => 'Fixing Day 1 scale typo',
                'observations' => [
                    [
                        'type' => 'weight',
                        'value' => 7.1,
                        'unit' => 'kg',
                    ],
                ],
            ];

            $lateCorr = $this->withHeaders([
                'Authorization' => 'Bearer ' . $this->doctorToken,
                'Idempotency-Key' => $idemKey,
            ])->postJson('/api/v1/patients/PAT-WT-03/updates', $corrPayload);

            $lateCorr->assertStatus(201)
                ->assertJsonPath('data.update.observations.0.observed_at', '2026-12-20T08:00:00Z');

            // Retrying the exact same idempotent correction must replay 200 (NOT 409 conflict!)
            $replay = $this->withHeaders([
                'Authorization' => 'Bearer ' . $this->doctorToken,
                'Idempotency-Key' => $idemKey,
            ])->postJson('/api/v1/patients/PAT-WT-03/updates', $corrPayload);

            $replay->assertStatus(200)
                ->assertHeader('Idempotent-Replayed', 'true')
                ->assertJsonPath('data.update.update_id', $lateCorr->json('data.update.update_id'));

            // Profile latest_weight must STILL be Day 2's newer weight (7.4 kg), NOT the late correction of Day 1!
            $show = $this->flushHeaders()
                ->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
                ->getJson('/api/v1/patients/PAT-WT-03');

            $show->assertStatus(200)
                ->assertJsonPath('data.patient.latest_weight.update_id', $newerUpdateId)
                ->assertJsonPath('data.patient.latest_weight.value', 7.4)
                ->assertJsonPath('data.patient.latest_weight.observed_at', '2026-12-21T08:00:00Z')
                ->assertJsonPath('data.patient.latest_weight.source_corrected', false);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_multiple_weight_corrections_only_most_recently_created_is_eligible(): void
    {
        Patient::factory()->create(['patient_id' => 'PAT-WT-04']);

        Carbon::setTestNow(Carbon::parse('2026-12-20T08:00:00Z'));
        try {
            $origRes = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
                ->postJson('/api/v1/patients/PAT-WT-04/updates', [
                    'observations' => [
                        ['type' => 'weight', 'value' => 10.0, 'unit' => 'kg', 'observed_at' => '2026-12-20T08:00:00Z'],
                    ],
                ]);
            $origRes->assertStatus(201);
            $origUpdateId = (string) $origRes->json('data.update.update_id');

            // First correction (created at 09:00, mistakenly given a later observed_at 11:00)
            Carbon::setTestNow(Carbon::parse('2026-12-20T09:00:00Z'));
            $corr1 = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
                ->postJson('/api/v1/patients/PAT-WT-04/updates', [
                    'corrects_update_id' => $origUpdateId,
                    'observations' => [
                        ['type' => 'weight', 'value' => 10.5, 'unit' => 'kg', 'observed_at' => '2026-12-20T09:00:00Z'],
                    ],
                ]);
            $corr1->assertStatus(201);

            // Second correction (created later at 10:00, with earlier observed_at 08:00) -> ONLY this one is eligible!
            Carbon::setTestNow(Carbon::parse('2026-12-20T10:00:00Z'));
            $corr2 = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
                ->postJson('/api/v1/patients/PAT-WT-04/updates', [
                    'corrects_update_id' => $origUpdateId,
                    'observations' => [
                        ['type' => 'weight', 'value' => 9.8, 'unit' => 'kg', 'observed_at' => '2026-12-20T08:00:00Z'],
                    ],
                ]);
            $corr2->assertStatus(201);
            $corr2Id = (string) $corr2->json('data.update.update_id');

            $show = $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
                ->getJson('/api/v1/patients/PAT-WT-04');

            $show->assertStatus(200)
                ->assertJsonPath('data.patient.latest_weight.update_id', $corr2Id)
                ->assertJsonPath('data.patient.latest_weight.value', 9.8)
                ->assertJsonPath('data.patient.latest_weight.observed_at', '2026-12-20T08:00:00Z')
                ->assertJsonPath('data.patient.latest_weight.source_corrected', false);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_clinical_profile_events_are_immutable_in_eloquent_and_database(): void
    {
        $patient = Patient::factory()->create(['patient_id' => 'PAT-IMM-CP']);

        $event = PatientClinicalProfileEvent::create([
            'patient_id' => $patient->patient_id,
            'changed_by_doctor_id' => $this->doctor->doctor_id,
            'changed_fields' => ['bed_number'],
            'old_values' => ['bed_number' => null],
            'new_values' => ['bed_number' => 'B-1'],
            'created_at' => now()->utc(),
        ]);

        try {
            $event->update(['changed_fields' => ['file_number']]);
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

        try {
            DB::statement('UPDATE patient_clinical_profile_events SET changed_by_doctor_id = ? WHERE event_id = ?', ['DOC-X', $event->event_id]);
            $this->fail('Expected QueryException on DB UPDATE trigger');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        $this->expectException(QueryException::class);
        DB::statement('DELETE FROM patient_clinical_profile_events WHERE event_id = ?', [$event->event_id]);
    }

    public function test_patient_search_matches_file_number_and_bed_number(): void
    {
        Patient::factory()->create([
            'patient_id' => 'PAT-SRCH-FN',
            'full_name' => 'Alpha Baby',
            'file_number' => 'MED-9988',
            'bed_number' => 'NICU-12',
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->getJson('/api/v1/patients?search=MED-9988')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.patient_id', 'PAT-SRCH-FN');

        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->getJson('/api/v1/patients?search=NICU-12')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.patient_id', 'PAT-SRCH-FN');
    }
}
