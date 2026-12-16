<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\DoctorShift;
use App\Services\AdminAccountService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminShiftPhase2ApiTest extends TestCase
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
            'doctor_id' => 'DOC-ADMIN-P2',
            'full_name' => 'Dr. Phase2 Admin',
        ]);
        $this->adminToken = $this->admin->createToken('admin-p2', ['doctor', 'admin'])->plainTextToken;

        $this->doctorA = Doctor::factory()->create([
            'doctor_id' => 'DOC-P2-A',
            'full_name' => 'Dr. Amina Alpha',
        ]);
        $this->doctorToken = $this->doctorA->createToken('doc-p2', ['doctor'])->plainTextToken;

        $this->doctorB = Doctor::factory()->create([
            'doctor_id' => 'DOC-P2-B',
            'full_name' => 'Dr. Bassem Beta',
        ]);
    }

    public function test_non_admin_and_unauthenticated_are_blocked_on_all_phase2_endpoints(): void
    {
        // Unauthenticated -> 401
        $this->getJson('/api/v1/admin/shifts/on-now')->assertStatus(401);
        $this->postJson('/api/v1/admin/shifts/repeat', [])->assertStatus(401);
        $this->postJson('/api/v1/admin/shifts/copy-week', [])->assertStatus(401);
        $this->postJson('/api/v1/admin/shifts/swap', [])->assertStatus(401);

        // Non-admin -> 403
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->getJson('/api/v1/admin/shifts/on-now')
            ->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->postJson('/api/v1/admin/shifts/repeat', [])
            ->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->postJson('/api/v1/admin/shifts/copy-week', [])
            ->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->postJson('/api/v1/admin/shifts/swap', [])
            ->assertStatus(403);
    }

    public function test_repeat_weekly_preview_commit_recheck_26_week_limit_dst_and_delete_following(): void
    {
        // 1. 27-week span exceeds 26-week limit -> 422
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts/repeat', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'morning',
                'start_date' => '2026-01-05',
                'until_date' => '2026-07-06', // 27 weekly occurrences
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['until_date']);

        // 2. Exact 26-week dry-run preview succeeds (26 occurrences) without saving
        $maxPreview = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts/repeat', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'morning',
                'start_date' => '2026-01-05',
                'until_date' => '2026-06-29', // exactly 26 occurrences
                'dry_run' => true,
            ])
            ->assertStatus(200);
        $maxPreview->assertJsonPath('data.dry_run', true)
            ->assertJsonPath('data.occurrences_count', 26)
            ->assertJsonCount(0, 'data.conflicts');
        $this->assertDatabaseCount('doctor_shifts', 0);

        // 3. Dry-run across Egypt spring-forward DST (2026-04-16, 2026-04-23, 2026-04-30, 2026-05-07)
        $payload = [
            'doctor_id' => $this->doctorA->doctor_id,
            'type' => 'evening',
            'start_date' => '2026-04-16',
            'until_date' => '2026-05-07',
            'notes' => 'Weekly Thursday evening',
        ];

        $cleanDryRun = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts/repeat', array_merge($payload, ['dry_run' => true]))
            ->assertStatus(200);
        $cleanDryRun->assertJsonPath('data.occurrences_count', 4)
            ->assertJsonCount(0, 'data.conflicts');

        // 4. Refinement #5: Insert a conflicting shift AFTER clean dry-run -> commit MUST re-check and roll back all-or-nothing!
        $blocker = DoctorShift::factory()->create([
            'doctor_id' => $this->doctorA->doctor_id,
            'type' => 'evening',
            'starts_at' => Carbon::parse('2026-04-30T13:00:00Z'), // 16:00+03:00 Cairo
            'ends_at' => Carbon::parse('2026-04-30T21:00:00Z'),
            'created_by' => $this->admin->doctor_id,
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts/repeat', array_merge($payload, ['dry_run' => false]))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'shift_overlap')
            ->assertJsonPath('meta.conflicts.0.id', $blocker->id);

        // Still only the 1 blocker shift in DB (all-or-nothing rollback verified)
        $this->assertDatabaseCount('doctor_shifts', 1);

        // Remove blocker, then commit succeeds and preserves DST wall-clock hours!
        $blocker->delete();

        $commitResp = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts/repeat', array_merge($payload, ['dry_run' => false]))
            ->assertStatus(201);

        $seriesId = (string) $commitResp->json('data.series_id');
        $this->assertNotEmpty($seriesId);
        $this->assertCount(4, $commitResp->json('data.shifts'));

        // Pre-DST (Apr 16: +02:00 -> 14:00Z-22:00Z) vs Post-DST (Apr 30: +03:00 -> 13:00Z-21:00Z)
        $commitResp->assertJsonPath('data.shifts.0.starts_at', '2026-04-16T14:00:00Z')
            ->assertJsonPath('data.shifts.0.ends_at', '2026-04-16T22:00:00Z')
            ->assertJsonPath('data.shifts.1.starts_at', '2026-04-23T14:00:00Z')
            ->assertJsonPath('data.shifts.1.ends_at', '2026-04-23T22:00:00Z')
            ->assertJsonPath('data.shifts.2.starts_at', '2026-04-30T13:00:00Z')
            ->assertJsonPath('data.shifts.2.ends_at', '2026-04-30T21:00:00Z');

        $this->assertDatabaseHas('audit_logs', [
            'event' => 'admin.shift.series_created',
            'target_id' => $seriesId,
        ]);

        // 5. Refinement #6 & #7: Delete "this and following shifts" from occurrence #2 (Apr 23)
        // Pin clock BEFORE Apr 23 so Apr 23, Apr 30, May 7 are all upcoming and deleted cleanly.
        Carbon::setTestNow(Carbon::parse('2026-04-20T00:00:00Z'));
        try {
            $firstShiftId = (string) $commitResp->json('data.shifts.0.id');
            $secondShiftId = (string) $commitResp->json('data.shifts.1.id');
            $thirdShiftId = (string) $commitResp->json('data.shifts.2.id');
            $fourthShiftId = (string) $commitResp->json('data.shifts.3.id');

            $deleteSeriesResp = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
                ->deleteJson("/api/v1/admin/shifts/{$secondShiftId}?scope=following")
                ->assertStatus(200);

            $deleteSeriesResp->assertJsonPath('data.deleted_count', 3)
                ->assertJsonPath('data.kept_started_count', 0)
                ->assertJsonPath('data.scope', 'following');

            $this->assertDatabaseHas('doctor_shifts', ['id' => $firstShiftId]);
            $this->assertDatabaseMissing('doctor_shifts', ['id' => $secondShiftId]);
            $this->assertDatabaseMissing('doctor_shifts', ['id' => $thirdShiftId]);
            $this->assertDatabaseMissing('doctor_shifts', ['id' => $fourthShiftId]);

            $deleteAudit = AuditLog::query()
                ->where('event', 'admin.shift.deleted')
                ->where('target_id', $secondShiftId)
                ->first();
            $this->assertNotNull($deleteAudit);
            $this->assertSame('following', $deleteAudit->metadata['scope']);
            $this->assertSame(3, $deleteAudit->metadata['deleted_count']);
            $this->assertSame(0, $deleteAudit->metadata['kept_started_count']);
            $this->assertCount(3, $deleteAudit->metadata['old']);
            $this->assertNull($deleteAudit->metadata['new']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_delete_following_never_deletes_already_started_shifts_and_reports_kept_count(): void
    {
        // Create 4-week series: Apr 16, Apr 23, Apr 30, May 7 (evening: starts 14:00Z pre-DST / 13:00Z post-DST)
        $seriesResp = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts/repeat', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'evening',
                'start_date' => '2026-04-16',
                'until_date' => '2026-05-07',
                'dry_run' => false,
            ])->assertStatus(201);

        $shiftIds = array_column($seriesResp->json('data.shifts'), 'id');

        // Pin time to Apr 23 15:00Z:
        // - shift[0] (Apr 16 14:00Z-22:00Z): PAST (already started) -> MUST BE KEPT
        // - shift[1] (Apr 23 14:00Z-22:00Z): IN PROGRESS (already started) -> MUST BE KEPT
        // - shift[2] (Apr 30 13:00Z-21:00Z): FUTURE -> MUST BE DELETED
        // - shift[3] (May 07 13:00Z-21:00Z): FUTURE -> MUST BE DELETED
        Carbon::setTestNow(Carbon::parse('2026-04-23T15:00:00Z'));
        try {
            $freshToken = $this->admin->createToken('admin-series-keep', ['doctor', 'admin'])->plainTextToken;

            $resp = $this->withHeader('Authorization', 'Bearer ' . $freshToken)
                ->deleteJson("/api/v1/admin/shifts/{$shiftIds[0]}?scope=following")
                ->assertStatus(200);

            $resp->assertJsonPath('data.deleted_count', 2)
                ->assertJsonPath('data.kept_started_count', 2)
                ->assertJsonPath('data.scope', 'following');
            $this->assertStringContainsString('2 already-started shift(s) were kept as history', (string) $resp->json('message'));

            // Past and in-progress shifts MUST remain in DB
            $this->assertDatabaseHas('doctor_shifts', ['id' => $shiftIds[0]]);
            $this->assertDatabaseHas('doctor_shifts', ['id' => $shiftIds[1]]);
            // Future shifts MUST be deleted
            $this->assertDatabaseMissing('doctor_shifts', ['id' => $shiftIds[2]]);
            $this->assertDatabaseMissing('doctor_shifts', ['id' => $shiftIds[3]]);

            // Audit log records kept_started_count and only the 2 actually deleted snapshots
            $audit = AuditLog::query()
                ->where('event', 'admin.shift.deleted')
                ->where('target_id', $shiftIds[0])
                ->first();
            $this->assertNotNull($audit);
            $this->assertSame(2, $audit->metadata['deleted_count']);
            $this->assertSame(2, $audit->metadata['kept_started_count']);
            $this->assertCount(2, $audit->metadata['old']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_copy_week_dry_run_skips_inactive_doctors_rechecks_on_commit_and_preserves_dst(): void
    {
        // Source week: Monday 2026-04-20 (pre-DST) -> Target week: Monday 2026-04-27 (post-DST)
        $inactiveDoc = Doctor::factory()->create(['doctor_id' => 'DOC-P2-INACTIVE']);

        // Active shift for Doctor A on Tue 2026-04-21 morning (06:00Z-14:00Z, +02:00)
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'morning',
                'date' => '2026-04-21',
            ])->assertStatus(201);

        // Active custom shift for Doctor B on Wed 2026-04-22 10:00-18:00 Cairo
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts', [
                'doctor_id' => $this->doctorB->doctor_id,
                'type' => 'custom',
                'local_starts_at' => '2026-04-22T10:00',
                'local_ends_at' => '2026-04-22T18:00',
            ])->assertStatus(201);

        // Past shift for inactiveDoc on Mon 2026-04-20 (then deactivate inactiveDoc)
        DoctorShift::factory()->create([
            'doctor_id' => $inactiveDoc->doctor_id,
            'type' => 'morning',
            'starts_at' => Carbon::parse('2026-04-20T06:00:00Z'),
            'ends_at' => Carbon::parse('2026-04-20T14:00:00Z'),
            'created_by' => $this->admin->doctor_id,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-04-20T15:00:00Z'));
        try {
            $inactiveDoc->delete();
        } finally {
            Carbon::setTestNow();
        }

        // 1. Dry-run preview: 2 active shifts planned, 1 inactive skipped, 0 conflicts
        $preview = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts/copy-week', [
                'source_week_start' => '2026-04-20',
                'target_week_start' => '2026-04-27',
                'dry_run' => true,
            ])->assertStatus(200);

        $preview->assertJsonPath('data.dry_run', true)
            ->assertJsonPath('data.copied_count', 2)
            ->assertJsonPath('data.skipped_inactive_count', 1)
            ->assertJsonCount(0, 'data.conflicts');

        // 2. Refinement #5: Insert conflict on target week AFTER clean dry-run -> commit rejects 409 all-or-nothing
        $blocker = DoctorShift::factory()->create([
            'doctor_id' => $this->doctorB->doctor_id,
            'type' => 'morning',
            'starts_at' => Carbon::parse('2026-04-29T05:00:00Z'), // Wed 08:00-16:00+03:00 overlaps 10:00-18:00
            'ends_at' => Carbon::parse('2026-04-29T13:00:00Z'),
            'created_by' => $this->admin->doctor_id,
        ]);

        $countBefore = DoctorShift::count();
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts/copy-week', [
                'source_week_start' => '2026-04-20',
                'target_week_start' => '2026-04-27',
                'dry_run' => false,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'shift_overlap');
        $this->assertSame($countBefore, DoctorShift::count());

        // 3. Remove blocker and commit -> both shifts created with post-DST (+03:00) wall-clock hours!
        $blocker->delete();

        $commit = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts/copy-week', [
                'source_week_start' => '2026-04-20',
                'target_week_start' => '2026-04-27',
                'dry_run' => false,
            ])->assertStatus(201);

        $commit->assertJsonPath('data.copied_count', 2)
            ->assertJsonPath('data.skipped_inactive_count', 1)
            // Tue 2026-04-28 08:00-16:00+03:00 = 05:00Z-13:00Z
            ->assertJsonPath('data.shifts.0.starts_at', '2026-04-28T05:00:00Z')
            ->assertJsonPath('data.shifts.0.ends_at', '2026-04-28T13:00:00Z')
            // Wed 2026-04-29 10:00-18:00+03:00 = 07:00Z-15:00Z
            ->assertJsonPath('data.shifts.1.starts_at', '2026-04-29T07:00:00Z')
            ->assertJsonPath('data.shifts.1.ends_at', '2026-04-29T15:00:00Z');

        $this->assertDatabaseHas('audit_logs', ['event' => 'admin.shift.week_copied']);
    }

    public function test_admin_swap_exchanges_doctors_atomically_and_rejects_overlaps(): void
    {
        $shiftA = DoctorShift::factory()->create([
            'doctor_id' => $this->doctorA->doctor_id,
            'type' => 'morning',
            'starts_at' => Carbon::parse('2026-12-21T06:00:00Z'),
            'ends_at' => Carbon::parse('2026-12-21T14:00:00Z'),
            'created_by' => $this->admin->doctor_id,
        ]);

        $shiftB = DoctorShift::factory()->create([
            'doctor_id' => $this->doctorB->doctor_id,
            'type' => 'evening',
            'starts_at' => Carbon::parse('2026-12-22T14:00:00Z'),
            'ends_at' => Carbon::parse('2026-12-22T22:00:00Z'),
            'created_by' => $this->admin->doctor_id,
        ]);

        // Give doctorB a conflicting shift on Dec 21 08:00Z-12:00Z -> swap must fail with 409 and leave both unchanged
        $conflictShift = DoctorShift::factory()->create([
            'doctor_id' => $this->doctorB->doctor_id,
            'type' => 'custom',
            'starts_at' => Carbon::parse('2026-12-21T08:00:00Z'),
            'ends_at' => Carbon::parse('2026-12-21T12:00:00Z'),
            'created_by' => $this->admin->doctor_id,
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts/swap', [
                'shift_a_id' => $shiftA->id,
                'shift_b_id' => $shiftB->id,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'shift_overlap');

        $this->assertSame('DOC-P2-A', $shiftA->fresh()->doctor_id);
        $this->assertSame('DOC-P2-B', $shiftB->fresh()->doctor_id);

        // Remove conflict -> swap succeeds atomically and logs old + new snapshots
        $conflictShift->delete();

        $swapResp = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->postJson('/api/v1/admin/shifts/swap', [
                'shift_a_id' => $shiftA->id,
                'shift_b_id' => $shiftB->id,
            ])
            ->assertStatus(200);

        $swapResp->assertJsonPath('data.shifts.0.doctor_id', 'DOC-P2-B')
            ->assertJsonPath('data.shifts.1.doctor_id', 'DOC-P2-A');

        $swapAudit = AuditLog::query()->where('event', 'admin.shift.swapped')->first();
        $this->assertNotNull($swapAudit);
        $this->assertSame('DOC-P2-A', $swapAudit->metadata['old']['shift_a']['doctor_id']);
        $this->assertSame('DOC-P2-B', $swapAudit->metadata['new']['shift_a']['doctor_id']);
        $this->assertSame('DOC-P2-B', $swapAudit->metadata['old']['shift_b']['doctor_id']);
        $this->assertSame('DOC-P2-A', $swapAudit->metadata['new']['shift_b']['doctor_id']);
    }

    public function test_on_now_returns_only_active_doctors_and_excludes_deleted_doctor_mid_shift(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20T10:00:00Z'));

        try {
            $freshAdminToken = $this->admin->createToken('admin-on-now', ['doctor', 'admin'])->plainTextToken;

            // Active doctorA currently on shift (06:00Z-14:00Z)
            $activeShiftA = DoctorShift::factory()->create([
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'morning',
                'starts_at' => Carbon::parse('2026-12-20T06:00:00Z'),
                'ends_at' => Carbon::parse('2026-12-20T14:00:00Z'),
                'created_by' => $this->admin->doctor_id,
            ]);

            // Active doctorB currently on shift (06:00Z-14:00Z)
            $activeShiftB = DoctorShift::factory()->create([
                'doctor_id' => $this->doctorB->doctor_id,
                'type' => 'morning',
                'starts_at' => Carbon::parse('2026-12-20T06:00:00Z'),
                'ends_at' => Carbon::parse('2026-12-20T14:00:00Z'),
                'created_by' => $this->admin->doctor_id,
            ]);

            // Future shift (starts at 14:00Z) -> must NOT be in on-now
            DoctorShift::factory()->create([
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'evening',
                'starts_at' => Carbon::parse('2026-12-20T14:00:00Z'),
                'ends_at' => Carbon::parse('2026-12-20T22:00:00Z'),
                'created_by' => $this->admin->doctor_id,
            ]);

            // Before deletion: both doctorA and doctorB are on now
            $before = $this->withHeader('Authorization', 'Bearer ' . $freshAdminToken)
                ->getJson('/api/v1/admin/shifts/on-now')
                ->assertStatus(200);
            $before->assertJsonPath('data.count', 2);

            // Refinement #2: Soft-delete doctorB mid-shift -> shift stays in history,
            // but doctorB is IMMEDIATELY excluded from "on now"!
            app(AdminAccountService::class)->deleteDoctor($this->doctorB);

            $this->assertDatabaseHas('doctor_shifts', ['id' => $activeShiftB->id]);

            $after = $this->withHeader('Authorization', 'Bearer ' . $freshAdminToken)
                ->getJson('/api/v1/admin/shifts/on-now')
                ->assertStatus(200);
            $after->assertJsonPath('data.count', 1)
                ->assertJsonPath('data.on_now.0.id', $activeShiftA->id)
                ->assertJsonPath('data.on_now.0.doctor_id', $this->doctorA->doctor_id);
        } finally {
            Carbon::setTestNow();
        }
    }
}
