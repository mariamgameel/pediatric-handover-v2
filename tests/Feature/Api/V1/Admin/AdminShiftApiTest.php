<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\DoctorShift;
use App\Services\AdminAccountService;
use App\Support\HospitalShiftTime;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class AdminShiftApiTest extends TestCase
{
    use RefreshDatabase;

    protected Doctor $admin;

    protected Doctor $doctorA;

    protected Doctor $doctorB;

    protected string $adminToken;

    protected string $doctorToken;

    protected function setUp(): void
    {
        parent::setUp();

        config(['hospital.timezone' => 'Africa/Cairo']);

        $this->admin = Doctor::factory()->admin()->create([
            'doctor_id' => 'DOC-ADMIN-SHIFT',
            'full_name' => 'Dr. Shift Admin',
        ]);
        $this->adminToken = $this->admin->createToken('admin-device', ['doctor', 'admin'])->plainTextToken;

        $this->doctorA = Doctor::factory()->create([
            'doctor_id' => 'DOC-SHIFT-A',
            'full_name' => 'Dr. Amina Alpha',
        ]);
        $this->doctorToken = $this->doctorA->createToken('doctor-device', ['doctor'])->plainTextToken;

        $this->doctorB = Doctor::factory()->create([
            'doctor_id' => 'DOC-SHIFT-B',
            'full_name' => 'Dr. Bassem Beta',
        ]);
    }

    // ==========================================
    // ACCESS CONTROL (STRICT ADMIN ONLY)
    // ==========================================

    public function test_unauthenticated_and_non_admin_requests_are_blocked_on_all_shift_endpoints(): void
    {
        $shift = DoctorShift::factory()->create([
            'doctor_id' => $this->doctorA->doctor_id,
            'created_by' => $this->admin->doctor_id,
        ]);

        // Unauthenticated -> 401
        $this->getJson('/api/v1/admin/shifts?from=2026-12-01&to=2026-12-07')->assertStatus(401);
        $this->postJson('/api/v1/admin/shifts', [])->assertStatus(401);
        $this->patchJson("/api/v1/admin/shifts/{$shift->id}", [])->assertStatus(401);
        $this->deleteJson("/api/v1/admin/shifts/{$shift->id}")->assertStatus(401);

        // Regular non-admin doctor -> 403
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->getJson('/api/v1/admin/shifts?from=2026-12-01&to=2026-12-07')
            ->assertStatus(403)
            ->assertJson(['success' => false, 'error' => ['code' => 'forbidden']]);

        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'morning',
                'date' => '2026-12-20',
            ])
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->patchJson("/api/v1/admin/shifts/{$shift->id}", ['notes' => 'Unauthorized'])
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->deleteJson("/api/v1/admin/shifts/{$shift->id}")
            ->assertStatus(403);
    }

    // ==========================================
    // CRUD, VALIDATION, OVERLAPS, AND AUDIT LOGS
    // ==========================================

    public function test_admin_can_create_update_and_delete_shifts_with_old_and_new_audit_logs(): void
    {
        // Create morning preset shift (Cairo UTC+2 in December: 08:00-16:00 = 06:00Z-14:00Z)
        $createResp = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'morning',
                'date' => '2026-12-20',
                'notes' => 'NICU primary',
            ]);

        $createResp->assertStatus(201)
            ->assertJsonPath('data.shift.doctor_id', 'DOC-SHIFT-A')
            ->assertJsonPath('data.shift.type', 'morning')
            ->assertJsonPath('data.shift.starts_at', '2026-12-20T06:00:00Z')
            ->assertJsonPath('data.shift.ends_at', '2026-12-20T14:00:00Z')
            ->assertJsonPath('data.shift.duration_minutes', 480)
            ->assertJsonPath('data.shift.notes', 'NICU primary');

        $shiftId = (string) $createResp->json('data.shift.id');

        $createdAudit = AuditLog::query()
            ->where('event', 'admin.shift.created')
            ->where('target_id', $shiftId)
            ->first();
        $this->assertNotNull($createdAudit);
        $this->assertSame('DOC-SHIFT-A', $createdAudit->metadata['new']['doctor_id']);
        $this->assertSame('NICU primary', $createdAudit->metadata['new']['notes']);

        // Update shift: reassign to doctorB + switch to evening preset + update notes
        $updateResp = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->patchJson("/api/v1/admin/shifts/{$shiftId}", [
                'doctor_id' => $this->doctorB->doctor_id,
                'type' => 'evening',
                'date' => '2026-12-20',
                'notes' => 'Reassigned to evening',
            ]);

        $updateResp->assertStatus(200)
            ->assertJsonPath('data.shift.doctor_id', 'DOC-SHIFT-B')
            ->assertJsonPath('data.shift.type', 'evening')
            ->assertJsonPath('data.shift.starts_at', '2026-12-20T14:00:00Z')
            ->assertJsonPath('data.shift.ends_at', '2026-12-20T22:00:00Z')
            ->assertJsonPath('data.shift.notes', 'Reassigned to evening');

        $updatedAudit = AuditLog::query()
            ->where('event', 'admin.shift.updated')
            ->where('target_id', $shiftId)
            ->first();
        $this->assertNotNull($updatedAudit);
        $this->assertSame('DOC-SHIFT-A', $updatedAudit->metadata['old']['doctor_id']);
        $this->assertSame('morning', $updatedAudit->metadata['old']['type']);
        $this->assertSame('NICU primary', $updatedAudit->metadata['old']['notes']);
        $this->assertSame('DOC-SHIFT-B', $updatedAudit->metadata['new']['doctor_id']);
        $this->assertSame('evening', $updatedAudit->metadata['new']['type']);
        $this->assertSame('Reassigned to evening', $updatedAudit->metadata['new']['notes']);

        // Delete shift
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->deleteJson("/api/v1/admin/shifts/{$shiftId}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('doctor_shifts', ['id' => $shiftId]);

        $deletedAudit = AuditLog::query()
            ->where('event', 'admin.shift.deleted')
            ->where('target_id', $shiftId)
            ->first();
        $this->assertNotNull($deletedAudit);
        $this->assertSame('DOC-SHIFT-B', $deletedAudit->metadata['old']['doctor_id']);
        $this->assertSame('Reassigned to evening', $deletedAudit->metadata['old']['notes']);
        $this->assertNull($deletedAudit->metadata['new']);
    }

    public function test_overlap_is_rejected_while_back_to_back_and_shared_doctor_shifts_are_allowed(): void
    {
        // Doctor A: 2026-12-20 morning (06:00Z - 14:00Z)
        $first = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'morning',
                'date' => '2026-12-20',
            ])->assertStatus(201);

        $firstId = (string) $first->json('data.shift.id');

        // Same doctor overlapping custom shift (10:00Z - 18:00Z) -> 409 shift_overlap
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'custom',
                'starts_at' => '2026-12-20T10:00:00Z',
                'ends_at' => '2026-12-20T18:00:00Z',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'shift_overlap')
            ->assertJsonPath('meta.conflicts.0.id', $firstId);

        // Same doctor back-to-back evening shift (14:00Z - 22:00Z) -> ALLOWED (201)
        $second = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'evening',
                'date' => '2026-12-20',
            ])->assertStatus(201);

        // Different doctor sharing the exact same morning shift -> ALLOWED (201)
        $shared = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorB->doctor_id,
                'type' => 'morning',
                'date' => '2026-12-20',
            ])->assertStatus(201);

        // Reassigning doctorB's morning shift to doctorA (who already has morning) -> 409 shift_overlap
        $sharedId = (string) $shared->json('data.shift.id');
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->patchJson("/api/v1/admin/shifts/{$sharedId}", [
                'doctor_id' => $this->doctorA->doctor_id,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'shift_overlap');

        // Updating doctorA's own evening shift notes does NOT conflict with itself -> 200
        $secondId = (string) $second->json('data.shift.id');
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->patchJson("/api/v1/admin/shifts/{$secondId}", [
                'notes' => 'Back-to-back confirmed',
            ])
            ->assertStatus(200);
    }

    public function test_duration_limits_doctor_eligibility_and_query_range_cap_are_enforced(): void
    {
        $pendingDoctor = Doctor::factory()->pending()->create(['doctor_id' => 'DOC-PEND-SHIFT']);
        $deletedDoctor = Doctor::factory()->create(['doctor_id' => 'DOC-DEL-SHIFT']);
        $deletedDoctor->delete();

        // > 24 hours rejected
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'custom',
                'starts_at' => '2026-12-20T00:00:00Z',
                'ends_at' => '2026-12-21T00:01:00Z',
            ])->assertStatus(422)->assertJsonValidationErrors(['ends_at']);

        // Exact 24 hours allowed
        $exact24 = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'custom',
                'starts_at' => '2026-12-20T00:00:00Z',
                'ends_at' => '2026-12-21T00:00:00Z',
            ])->assertStatus(201);

        // ends_at <= starts_at rejected
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorB->doctor_id,
                'type' => 'custom',
                'starts_at' => '2026-12-20T12:00:00Z',
                'ends_at' => '2026-12-20T12:00:00Z',
            ])->assertStatus(422)->assertJsonValidationErrors(['ends_at']);

        // Missing timezone offset rejected
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorB->doctor_id,
                'type' => 'custom',
                'starts_at' => '2026-12-20T08:00:00',
                'ends_at' => '2026-12-20T16:00:00',
            ])->assertStatus(422)->assertJsonValidationErrors(['starts_at', 'ends_at']);

        // Pending or deactivated doctor rejected on POST and PATCH
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $pendingDoctor->doctor_id,
                'type' => 'morning',
                'date' => '2026-12-22',
            ])->assertStatus(422)->assertJsonValidationErrors(['doctor_id']);

        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $deletedDoctor->doctor_id,
                'type' => 'morning',
                'date' => '2026-12-22',
            ])->assertStatus(422)->assertJsonValidationErrors(['doctor_id']);

        $shiftId = (string) $exact24->json('data.shift.id');
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->patchJson("/api/v1/admin/shifts/{$shiftId}", [
                'doctor_id' => $deletedDoctor->doctor_id,
            ])->assertStatus(422)->assertJsonValidationErrors(['doctor_id']);

        // Query range > 62 days rejected
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->getJson('/api/v1/admin/shifts?from=2026-01-01&to=2026-04-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['to']);
    }

    // ==========================================
    // OVERLAPPING RANGE & COVERAGE GAPS (REFINEMENT #1)
    // ==========================================

    public function test_get_shifts_includes_overnight_shifts_started_before_from_and_computes_24h_coverage_gaps(): void
    {
        // Overnight custom shift starting Dec 19 20:00 Cairo (18:00Z) -> Dec 20 08:00 Cairo (06:00Z)
        $overnight = DoctorShift::factory()->create([
            'doctor_id' => $this->doctorA->doctor_id,
            'type' => 'custom',
            'starts_at' => Carbon::parse('2026-12-19T18:00:00Z'),
            'ends_at' => Carbon::parse('2026-12-20T06:00:00Z'),
            'created_by' => $this->admin->doctor_id,
        ]);

        // Morning shift on Dec 20: 08:00-16:00 Cairo (06:00Z-14:00Z) by Doctor B
        $morning = DoctorShift::factory()->create([
            'doctor_id' => $this->doctorB->doctor_id,
            'type' => 'morning',
            'starts_at' => Carbon::parse('2026-12-20T06:00:00Z'),
            'ends_at' => Carbon::parse('2026-12-20T14:00:00Z'),
            'created_by' => $this->admin->doctor_id,
        ]);

        // Query ONLY Dec 20 (Cairo 00:00 = 2026-12-19T22:00:00Z to 2026-12-20T22:00:00Z)
        $resp = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->getJson('/api/v1/admin/shifts?from=2026-12-20&to=2026-12-20')
            ->assertStatus(200);

        // BOTH the overnight shift started before `from` AND morning shift are returned
        $shiftIds = array_column($resp->json('data.shifts'), 'id');
        $this->assertSame([$overnight->id, $morning->id], $shiftIds);

        // Coverage gap should ONLY be 16:00-24:00 Cairo (14:00Z-22:00Z = 480 minutes), NOT 00:00-08:00!
        $gaps = $resp->json('data.coverage_gaps');
        $this->assertCount(1, $gaps);
        $this->assertSame('2026-12-20T14:00:00Z', $gaps[0]['starts_at']);
        $this->assertSame('2026-12-20T22:00:00Z', $gaps[0]['ends_at']);
        $this->assertSame(480, $gaps[0]['duration_minutes']);

        // Filtering by doctorA narrows `shifts` to only doctorA, while hospital-wide `coverage_gaps` still accounts for doctorB
        $filteredResp = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->getJson('/api/v1/admin/shifts?from=2026-12-20&to=2026-12-20&doctor_id=' . $this->doctorA->doctor_id)
            ->assertStatus(200);

        $this->assertCount(1, $filteredResp->json('data.shifts'));
        $this->assertSame($overnight->id, $filteredResp->json('data.shifts.0.id'));
        $this->assertCount(1, $filteredResp->json('data.coverage_gaps'));
        $this->assertSame('2026-12-20T14:00:00Z', $filteredResp->json('data.coverage_gaps.0.starts_at'));
    }

    // ==========================================
    // DAYLIGHT SAVING TIME (REFINEMENT #3)
    // ==========================================

    public function test_cairo_spring_forward_dst_nonexistent_midnight_and_custom_gap_times(): void
    {
        // In Africa/Cairo, 2026-04-24 00:00-00:59 does NOT exist (clocks jump at 2026-04-23T22:00:00Z from +02 to +03).
        // 1. Evening preset on 2026-04-23 (16:00-00:00) -> 14:00Z to 22:00Z (8h)
        $evening = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'evening',
                'date' => '2026-04-23',
            ])->assertStatus(201);

        $evening->assertJsonPath('data.shift.starts_at', '2026-04-23T14:00:00Z')
            ->assertJsonPath('data.shift.ends_at', '2026-04-23T22:00:00Z')
            ->assertJsonPath('data.shift.duration_minutes', 480);

        // 2. Night preset on 2026-04-24 (00:00-08:00) snaps start to 01:00+03:00 (22:00Z) -> 05:00Z (7h)
        // Must be contiguous back-to-back with evening (zero overlap, zero gap)!
        $night = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'night',
                'date' => '2026-04-24',
            ])->assertStatus(201);

        $night->assertJsonPath('data.shift.starts_at', '2026-04-23T22:00:00Z')
            ->assertJsonPath('data.shift.ends_at', '2026-04-24T05:00:00Z')
            ->assertJsonPath('data.shift.duration_minutes', 420);
        $this->assertNotNull($night->json('meta.dst_note'));

        // 3. Morning + Evening on 2026-04-24 to complete full 23-hour spring-forward day -> ZERO coverage gaps
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorB->doctor_id,
                'type' => 'morning',
                'date' => '2026-04-24',
            ])->assertStatus(201);

        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorB->doctor_id,
                'type' => 'evening',
                'date' => '2026-04-24',
            ])->assertStatus(201);

        $dayCheck = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->getJson('/api/v1/admin/shifts?from=2026-04-24&to=2026-04-24')
            ->assertStatus(200);
        $this->assertSame([], $dayCheck->json('data.coverage_gaps'));

        // 4. Custom shift starting inside nonexistent 00:30 gap snaps to 01:00+03:00 (22:00Z)
        $customSnap = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->admin->doctor_id,
                'type' => 'custom',
                'local_starts_at' => '2026-04-24T00:30',
                'local_ends_at' => '2026-04-24T04:00',
            ])->assertStatus(201);
        $customSnap->assertJsonPath('data.shift.starts_at', '2026-04-23T22:00:00Z')
            ->assertJsonPath('data.shift.ends_at', '2026-04-24T01:00:00Z')
            ->assertJsonPath('data.shift.duration_minutes', 180);

        // 5. Custom shift with both start and end inside nonexistent gap (00:15 -> 00:45) collapses to equal timestamps -> 422
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorB->doctor_id,
                'type' => 'custom',
                'local_starts_at' => '2026-04-24T00:15',
                'local_ends_at' => '2026-04-24T00:45',
            ])->assertStatus(422)->assertJsonValidationErrors(['ends_at']);
    }

    public function test_cairo_fall_back_dst_ambiguous_hour_and_midnight_fallback_timezone(): void
    {
        // In Africa/Cairo, 2026-10-29 23:00-23:59 occurs TWICE (first +03:00 = 20:00Z, second +02:00 = 21:00Z).
        // 1. Evening preset on 2026-10-29 (16:00-00:00) spans the extra hour: 13:00Z -> 22:00Z (9h = 540 min)
        $evening = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'evening',
                'date' => '2026-10-29',
            ])->assertStatus(201);
        $evening->assertJsonPath('data.shift.starts_at', '2026-10-29T13:00:00Z')
            ->assertJsonPath('data.shift.ends_at', '2026-10-29T22:00:00Z')
            ->assertJsonPath('data.shift.duration_minutes', 540);

        // 2. Night preset on 2026-10-30 (00:00-08:00) starts at 22:00Z -> 06:00Z (8h = 480 min) — back-to-back!
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'night',
                'date' => '2026-10-30',
            ])->assertStatus(201)
            ->assertJsonPath('data.shift.starts_at', '2026-10-29T22:00:00Z')
            ->assertJsonPath('data.shift.ends_at', '2026-10-30T06:00:00Z')
            ->assertJsonPath('data.shift.duration_minutes', 480);

        // 3. Ambiguous custom shift 23:30 -> 23:30 on 2026-10-29 resolves start to first (+03:00 = 20:30Z)
        // and end to second (+02:00 = 21:30Z) = 60 minutes!
        $ambiguousSpan = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorB->doctor_id,
                'type' => 'custom',
                'local_starts_at' => '2026-10-29T23:30',
                'local_ends_at' => '2026-10-29T23:30',
            ])->assertStatus(201);
        $ambiguousSpan->assertJsonPath('data.shift.starts_at', '2026-10-29T20:30:00Z')
            ->assertJsonPath('data.shift.ends_at', '2026-10-29T21:30:00Z')
            ->assertJsonPath('data.shift.duration_minutes', 60);

        // 4. Midnight fall-back timezone (America/Havana, 2026-11-01 00:00 occurs twice: -04:00 = 04:00Z and -05:00 = 05:00Z)
        $havanaEvening = HospitalShiftTime::resolvePresetForDate('2026-10-31', 'evening', 'America/Havana');
        $havanaNight = HospitalShiftTime::resolvePresetForDate('2026-11-01', 'night', 'America/Havana');
        $this->assertSame('2026-10-31T20:00:00Z', $havanaEvening['starts_at']->toIso8601ZuluString());
        $this->assertSame('2026-11-01T04:00:00Z', $havanaEvening['ends_at']->toIso8601ZuluString());
        $this->assertSame('2026-11-01T04:00:00Z', $havanaNight['starts_at']->toIso8601ZuluString());
        $this->assertSame('2026-11-01T13:00:00Z', $havanaNight['ends_at']->toIso8601ZuluString());
    }

    // ==========================================
    // DOCTOR DELETION & COVERAGE GAP (REFINEMENT #2)
    // ==========================================

    public function test_deleting_doctor_removes_future_shifts_keeps_history_and_counts_remaining_in_progress_time_as_coverage_gap(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20T10:00:00Z'));

        try {
            $freshAdminToken = $this->admin->createToken('admin-dst-del', ['doctor', 'admin'])->plainTextToken;

            // 1. Past shift (already ended: 2026-12-19 06:00Z - 14:00Z) -> MUST STAY as history
            $pastShift = DoctorShift::factory()->create([
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'morning',
                'starts_at' => Carbon::parse('2026-12-19T06:00:00Z'),
                'ends_at' => Carbon::parse('2026-12-19T14:00:00Z'),
                'created_by' => $this->admin->doctor_id,
            ]);

            // 2. In-progress shift (06:00Z - 14:00Z, now is 10:00Z) -> MUST STAY as history,
            //    but 10:00Z - 14:00Z MUST count as a coverage gap after deletion!
            $inProgressShift = DoctorShift::factory()->create([
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'morning',
                'starts_at' => Carbon::parse('2026-12-20T06:00:00Z'),
                'ends_at' => Carbon::parse('2026-12-20T14:00:00Z'),
                'created_by' => $this->admin->doctor_id,
            ]);

            // 3. Future shift (starts at 14:00Z > now 10:00Z) -> MUST BE REMOVED
            $futureShift = DoctorShift::factory()->create([
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'evening',
                'starts_at' => Carbon::parse('2026-12-20T14:00:00Z'),
                'ends_at' => Carbon::parse('2026-12-20T22:00:00Z'),
                'created_by' => $this->admin->doctor_id,
            ]);

            // Delete doctorA via admin service (same path as DELETE /api/v1/admin/doctors/{id})
            app(AdminAccountService::class)->deleteDoctor($this->doctorA);

            $this->assertDatabaseHas('doctor_shifts', ['id' => $pastShift->id]);
            $this->assertDatabaseHas('doctor_shifts', ['id' => $inProgressShift->id]);
            $this->assertDatabaseMissing('doctor_shifts', ['id' => $futureShift->id]);

            // Check coverage gaps across 06:00Z - 14:00Z:
            // [06:00Z, 10:00Z) was covered before deletion; [10:00Z, 14:00Z) MUST be a coverage gap!
            $resp = $this->withHeader('Authorization', 'Bearer ' . $freshAdminToken)
                ->getJson('/api/v1/admin/shifts?from=2026-12-20T06:00:00Z&to=2026-12-20T14:00:00Z')
                ->assertStatus(200);

            $this->assertCount(1, $resp->json('data.shifts'));
            $this->assertSame($inProgressShift->id, $resp->json('data.shifts.0.id'));
            $this->assertTrue($resp->json('data.shifts.0.doctor.is_deactivated'));

            $gaps = $resp->json('data.coverage_gaps');
            $this->assertCount(1, $gaps);
            $this->assertSame('2026-12-20T10:00:00Z', $gaps[0]['starts_at']);
            $this->assertSame('2026-12-20T14:00:00Z', $gaps[0]['ends_at']);
            $this->assertSame(240, $gaps[0]['duration_minutes']);

            // Restoring doctorA MUST NOT bring back the removed future shift
            app(AdminAccountService::class)->restoreDoctor($this->doctorA);
            $this->assertDatabaseMissing('doctor_shifts', ['id' => $futureShift->id]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_editing_only_notes_or_doctor_keeps_stored_times_even_after_presets_change(): void
    {
        // Create morning shift under original preset (08:00-16:00 Cairo = 06:00Z-14:00Z in December)
        $created = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'morning',
                'date' => '2026-12-20',
                'notes' => 'Original note',
            ])->assertStatus(201);

        $shiftId = (string) $created->json('data.shift.id');
        $originalStartsAt = '2026-12-20T06:00:00Z';
        $originalEndsAt = '2026-12-20T14:00:00Z';

        // Change morning preset in config/hospital.php to 07:00-15:00 (05:00Z-13:00Z)
        config([
            'hospital.shift_presets.morning' => ['start' => '07:00', 'end' => '15:00'],
        ]);

        // 1. Edit ONLY notes -> stored times must NOT change
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->patchJson("/api/v1/admin/shifts/{$shiftId}", [
                'notes' => 'Updated note only',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.shift.starts_at', $originalStartsAt)
            ->assertJsonPath('data.shift.ends_at', $originalEndsAt)
            ->assertJsonPath('data.shift.notes', 'Updated note only');

        // 2. Edit ONLY doctor (even if client also echoes unchanged type and date) -> stored times must NOT change
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->patchJson("/api/v1/admin/shifts/{$shiftId}", [
                'doctor_id' => $this->doctorB->doctor_id,
                'type' => 'morning',
                'date' => '2026-12-20',
                'notes' => 'Reassigned doctor only',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.shift.doctor_id', $this->doctorB->doctor_id)
            ->assertJsonPath('data.shift.starts_at', $originalStartsAt)
            ->assertJsonPath('data.shift.ends_at', $originalEndsAt);

        // 3. Explicitly changing the date DOES recalculate using the new preset (07:00-15:00 = 05:00Z-13:00Z)
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->patchJson("/api/v1/admin/shifts/{$shiftId}", [
                'type' => 'morning',
                'date' => '2026-12-21',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.shift.starts_at', '2026-12-21T05:00:00Z')
            ->assertJsonPath('data.shift.ends_at', '2026-12-21T13:00:00Z');
    }

    public function test_deleting_doctor_mid_shift_truncates_ends_at_in_same_transaction_audits_old_value_and_restore_does_not_extend_it(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20T10:00:00Z'));

        $baselineTransactionLevel = DB::transactionLevel();
        $observedTransactionLevel = 0;
        Event::listen('eloquent.updating: ' . DoctorShift::class, function () use (&$observedTransactionLevel): void {
            $observedTransactionLevel = DB::transactionLevel();
        });

        try {
            $freshAdminToken = $this->admin->createToken('admin-truncate-del', ['doctor', 'admin'])->plainTextToken;

            $inProgressShift = DoctorShift::factory()->create([
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'morning',
                'starts_at' => Carbon::parse('2026-12-20T06:00:00Z'),
                'ends_at' => Carbon::parse('2026-12-20T14:00:00Z'),
                'created_by' => $this->admin->doctor_id,
            ]);

            $this->withHeader('Authorization', 'Bearer ' . $freshAdminToken)
                ->deleteJson('/api/v1/admin/doctors/' . $this->doctorA->doctor_id)
                ->assertStatus(200);

            // Truncation happened inside the doctor-deletion transaction (strictly deeper than test baseline)
            $this->assertGreaterThan($baselineTransactionLevel, $observedTransactionLevel);

            $inProgressShift->refresh();
            $this->assertSame('2026-12-20T10:00:00Z', $inProgressShift->ends_at->copy()->utc()->toIso8601ZuluString());

            // Audit log records the old ends_at and the truncated new ends_at
            $audit = AuditLog::query()
                ->where('event', 'admin.shift.updated')
                ->where('target_type', 'doctor_shift')
                ->where('target_id', $inProgressShift->id)
                ->latest('created_at')
                ->first();

            $this->assertNotNull($audit);
            $this->assertSame($this->admin->doctor_id, $audit->actor_doctor_id);
            $this->assertSame('doctor_deactivated', $audit->metadata['reason']);
            $this->assertSame('2026-12-20T14:00:00Z', $audit->metadata['old']['ends_at']);
            $this->assertSame('2026-12-20T10:00:00Z', $audit->metadata['new']['ends_at']);

            // Restoring the doctor must NOT extend the shift back to 14:00Z
            $this->withHeader('Authorization', 'Bearer ' . $freshAdminToken)
                ->postJson('/api/v1/admin/doctors/' . $this->doctorA->doctor_id . '/restore')
                ->assertStatus(200);

            $inProgressShift->refresh();
            $this->assertSame('2026-12-20T10:00:00Z', $inProgressShift->ends_at->copy()->utc()->toIso8601ZuluString());

            // Coverage gap after 10:00Z still exists after restore
            $shiftsResp = $this->withHeader('Authorization', 'Bearer ' . $freshAdminToken)
                ->getJson('/api/v1/admin/shifts?from=2026-12-20T06:00:00Z&to=2026-12-20T14:00:00Z')
                ->assertStatus(200);

            $gaps = $shiftsResp->json('data.coverage_gaps');
            $this->assertCount(1, $gaps);
            $this->assertSame('2026-12-20T10:00:00Z', $gaps[0]['starts_at']);
            $this->assertSame('2026-12-20T14:00:00Z', $gaps[0]['ends_at']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
