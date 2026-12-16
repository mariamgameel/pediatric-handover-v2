<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Contracts\FcmNotificationSender;
use App\Models\Doctor;
use App\Models\DoctorDeviceToken;
use App\Models\DoctorShift;
use App\Services\AdminAccountService;
use App\Services\Firebase\FcmSendResult;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminShiftPhase3ApiTest extends TestCase
{
    use RefreshDatabase;

    protected Doctor $admin;

    protected Doctor $doctorA;

    protected Doctor $doctorB;

    protected string $adminToken;

    protected string $doctorToken;

    /** @var list<array{token: string, title: string, body: string, data: array<string, string>}> */
    protected array $sentPushes = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['hospital.timezone' => 'Africa/Cairo']);

        $this->admin = Doctor::factory()->admin()->create([
            'doctor_id' => 'DOC-ADMIN-P3',
            'full_name' => 'Dr. Phase3 Admin',
        ]);
        $this->adminToken = $this->admin->createToken('admin-p3', ['doctor', 'admin'])->plainTextToken;

        $this->doctorA = Doctor::factory()->create([
            'doctor_id' => 'DOC-P3-A',
            'full_name' => 'Dr. Amina Alpha',
        ]);
        $this->doctorToken = $this->doctorA->createToken('doc-p3', ['doctor'])->plainTextToken;

        $this->doctorB = Doctor::factory()->create([
            'doctor_id' => 'DOC-P3-B',
            'full_name' => 'Dr. Bassem Beta',
        ]);

        // Register fake device tokens for both doctors (never hits real FCM)
        DoctorDeviceToken::factory()->create([
            'doctor_id' => $this->doctorA->doctor_id,
            'token' => 'fcm_fake_token_doctor_a_123456789012345',
            'token_hash' => DoctorDeviceToken::hashToken('fcm_fake_token_doctor_a_123456789012345'),
            'platform' => 'android',
        ]);
        DoctorDeviceToken::factory()->create([
            'doctor_id' => $this->doctorB->doctor_id,
            'token' => 'fcm_fake_token_doctor_b_123456789012345',
            'token_hash' => DoctorDeviceToken::hashToken('fcm_fake_token_doctor_b_123456789012345'),
            'platform' => 'ios',
        ]);

        $this->sentPushes = [];
        $sentPushesRef = &$this->sentPushes;
        $this->app->instance(FcmNotificationSender::class, new class ($sentPushesRef) implements FcmNotificationSender {
            /** @param list<array{token: string, title: string, body: string, data: array<string, string>}> $sent */
            public function __construct(public array &$sent)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function sendToToken(string $deviceToken, string $title, string $body, array $data = []): FcmSendResult
            {
                $this->sent[] = [
                    'token' => $deviceToken,
                    'title' => $title,
                    'body' => $body,
                    'data' => $data,
                ];

                return FcmSendResult::succeeded('projects/fake/messages/ok');
            }
        });
    }

    public function test_non_admin_and_unauthenticated_are_blocked_on_monthly_report_endpoints(): void
    {
        $this->getJson('/api/v1/admin/shifts/reports/monthly?month=2026-12')->assertStatus(401);
        $this->get('/api/v1/admin/shifts/reports/monthly/export?month=2026-12')->assertStatus(401);

        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->getJson('/api/v1/admin/shifts/reports/monthly?month=2026-12')
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer ' . $this->doctorToken)
            ->get('/api/v1/admin/shifts/reports/monthly/export?month=2026-12')
            ->assertStatus(403);
    }

    public function test_push_notifications_fire_after_commit_for_upcoming_shifts_and_skip_ended_shifts_and_rollbacks(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15T10:00:00Z'));

        try {
            $token = $this->admin->createToken('admin-push', ['doctor', 'admin'])->plainTextToken;

            // 1. Create an ALREADY-ENDED shift (2026-12-10) -> ZERO notifications!
            $endedResp = $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/admin/shifts', [
                    'doctor_id' => $this->doctorA->doctor_id,
                    'type' => 'morning',
                    'date' => '2026-12-10',
                ])->assertStatus(201);
            $endedId = (string) $endedResp->json('data.shift.id');
            $this->assertCount(0, $this->sentPushes);

            // Updating or deleting an already-ended shift -> still ZERO notifications!
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->patchJson("/api/v1/admin/shifts/{$endedId}", ['notes' => 'Historical note'])
                ->assertStatus(200);
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->deleteJson("/api/v1/admin/shifts/{$endedId}")
                ->assertStatus(200);
            $this->assertCount(0, $this->sentPushes);

            // 2. Create an UPCOMING shift (2026-12-20) -> 1 notification to Doctor A (zero patient data)
            $upcomingResp = $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/admin/shifts', [
                    'doctor_id' => $this->doctorA->doctor_id,
                    'type' => 'morning',
                    'date' => '2026-12-20',
                ])->assertStatus(201);
            $upcomingId = (string) $upcomingResp->json('data.shift.id');

            $this->assertCount(1, $this->sentPushes);
            $this->assertSame('fcm_fake_token_doctor_a_123456789012345', $this->sentPushes[0]['token']);
            $this->assertSame('shift_assigned', $this->sentPushes[0]['data']['type']);
            $this->assertStringNotContainsString('patient', strtolower($this->sentPushes[0]['body']));

            // 3. Reassign upcoming shift from Doctor A to Doctor B -> 1 removed to A + 1 assigned to B
            $this->sentPushes = [];
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->patchJson("/api/v1/admin/shifts/{$upcomingId}", [
                    'doctor_id' => $this->doctorB->doctor_id,
                ])->assertStatus(200);

            $this->assertCount(2, $this->sentPushes);
            $this->assertSame('shift_removed', $this->sentPushes[0]['data']['type']);
            $this->assertSame('fcm_fake_token_doctor_a_123456789012345', $this->sentPushes[0]['token']);
            $this->assertSame('shift_assigned', $this->sentPushes[1]['data']['type']);
            $this->assertSame('fcm_fake_token_doctor_b_123456789012345', $this->sentPushes[1]['token']);

            // 4. Bulk repeat (4 upcoming weeks for Doctor A) -> ONE summary notification (not 4!)
            $this->sentPushes = [];
            $repeatResp = $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/admin/shifts/repeat', [
                    'doctor_id' => $this->doctorA->doctor_id,
                    'type' => 'evening',
                    'start_date' => '2026-12-21',
                    'until_date' => '2027-01-11',
                    'dry_run' => false,
                ])->assertStatus(201);

            $this->assertCount(1, $this->sentPushes);
            $this->assertSame('shift_bulk_assigned', $this->sentPushes[0]['data']['type']);
            $this->assertSame('4', $this->sentPushes[0]['data']['count']);

            // 5. Rolled-back bulk repeat (409 conflict) -> ZERO notifications!
            $this->sentPushes = [];
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/admin/shifts/repeat', [
                    'doctor_id' => $this->doctorA->doctor_id,
                    'type' => 'evening',
                    'start_date' => '2026-12-21',
                    'until_date' => '2027-01-11',
                    'dry_run' => false,
                ])->assertStatus(409);
            $this->assertCount(0, $this->sentPushes);

            // 6. Bulk copy-week (Doctor B has 1 shift on Dec 20, Doctor A has 1 on Dec 21) -> 1 summary per affected doctor
            $this->sentPushes = [];
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/admin/shifts/copy-week', [
                    'source_week_start' => '2026-12-14',
                    'target_week_start' => '2026-12-28',
                    'dry_run' => false,
                ])->assertStatus(201);
            $this->assertCount(1, $this->sentPushes);
            $this->assertSame('fcm_fake_token_doctor_b_123456789012345', $this->sentPushes[0]['token']);
            $this->assertSame('shift_bulk_assigned', $this->sentPushes[0]['data']['type']);

            // 7. Delete series (scope=following) -> ONE summary notification
            $this->sentPushes = [];
            $firstRepeatId = (string) $repeatResp->json('data.shifts.0.id');
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->deleteJson("/api/v1/admin/shifts/{$firstRepeatId}?scope=following")
                ->assertStatus(200);
            $this->assertCount(1, $this->sentPushes);
            $this->assertSame('shift_bulk_removed', $this->sentPushes[0]['data']['type']);
            $this->assertSame('4', $this->sentPushes[0]['data']['count']);

            // 8. Swap -> 1 summary to each doctor
            $shiftA = DoctorShift::factory()->create([
                'doctor_id' => $this->doctorA->doctor_id,
                'type' => 'morning',
                'starts_at' => Carbon::parse('2026-12-22T06:00:00Z'),
                'ends_at' => Carbon::parse('2026-12-22T14:00:00Z'),
                'created_by' => $this->admin->doctor_id,
            ]);
            $this->sentPushes = [];
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/admin/shifts/swap', [
                    'shift_a_id' => $shiftA->id,
                    'shift_b_id' => $upcomingId,
                ])->assertStatus(200);
            $this->assertCount(2, $this->sentPushes);
            $this->assertSame('shift_bulk_swapped', $this->sentPushes[0]['data']['type']);
            $this->assertSame('shift_bulk_swapped', $this->sentPushes[1]['data']['type']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_monthly_scheduled_hours_splits_month_boundary_includes_deleted_doctor_capped_at_deletion_and_exports_safe_csv(): void
    {
        // Formula-injection doctor name to verify CSV sanitization
        $formulaDoctor = Doctor::factory()->create([
            'doctor_id' => 'DOC-P3-CSV',
            'full_name' => '=SUM(A1:A2)',
        ]);

        // 1. Month-boundary-crossing shift for Doctor A:
        //    2026-04-30 20:00+03:00 (17:00Z) -> 2026-05-01 08:00+03:00 (05:00Z)
        //    April gets 4.0h (240 min); May gets 8.0h (480 min)!
        DoctorShift::factory()->create([
            'doctor_id' => $this->doctorA->doctor_id,
            'type' => 'custom',
            'starts_at' => Carbon::parse('2026-04-30T17:00:00Z'),
            'ends_at' => Carbon::parse('2026-05-01T05:00:00Z'),
            'created_by' => $this->admin->doctor_id,
        ]);

        // 2. Cairo spring-forward DST night shift on 2026-04-24 (00:00-08:00 snaps to 01:00+03:00 = 22:00Z -> 05:00Z = 7.0h)
        DoctorShift::factory()->create([
            'doctor_id' => $formulaDoctor->doctor_id,
            'type' => 'night',
            'starts_at' => Carbon::parse('2026-04-23T22:00:00Z'),
            'ends_at' => Carbon::parse('2026-04-24T05:00:00Z'),
            'created_by' => $this->admin->doctor_id,
        ]);

        // 3. Doctor B deleted mid-shift on 2026-04-15:
        //    Shift 08:00-16:00+02:00 (06:00Z-14:00Z), deleted at 10:00Z -> credited ONLY 4.0h (240 min)!
        DoctorShift::factory()->create([
            'doctor_id' => $this->doctorB->doctor_id,
            'type' => 'morning',
            'starts_at' => Carbon::parse('2026-04-15T06:00:00Z'),
            'ends_at' => Carbon::parse('2026-04-15T14:00:00Z'),
            'created_by' => $this->admin->doctor_id,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-04-15T10:00:00Z'));
        try {
            app(AdminAccountService::class)->deleteDoctor($this->doctorB);
        } finally {
            Carbon::setTestNow();
        }

        // Verify April 2026 report
        $aprilResp = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->getJson('/api/v1/admin/shifts/reports/monthly?month=2026-04')
            ->assertStatus(200);

        $aprilResp->assertJsonPath('data.month', '2026-04')
            ->assertJsonPath('data.hours_basis', 'scheduled_hours_not_attendance')
            ->assertJsonPath('data.totals.doctors_count', 3)
            ->assertJsonPath('data.totals.scheduled_minutes', 240 + 420 + 240);

        $aprilById = collect($aprilResp->json('data.doctors'))->keyBy('doctor_id');

        // Doctor A: 4h (240 min) split portion in April
        $this->assertSame(240, $aprilById['DOC-P3-A']['scheduled_minutes']);
        $this->assertEquals(4.0, $aprilById['DOC-P3-A']['scheduled_hours']);

        // Doctor B (deactivated mid-shift): included, marked deactivated, credited 4h (240 min) up to deleted_at
        $this->assertTrue($aprilById['DOC-P3-B']['is_deactivated']);
        $this->assertSame(240, $aprilById['DOC-P3-B']['scheduled_minutes']);
        $this->assertEquals(4.0, $aprilById['DOC-P3-B']['scheduled_hours']);

        // Formula doctor: 7h (420 min) DST spring-forward night shift
        $this->assertSame(420, $aprilById['DOC-P3-CSV']['scheduled_minutes']);
        $this->assertEquals(7.0, $aprilById['DOC-P3-CSV']['scheduled_hours']);

        // Verify May 2026 report receives the remaining 8h (480 min) of Doctor A's month-crossing shift
        $mayResp = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->getJson('/api/v1/admin/shifts/reports/monthly?month=2026-05')
            ->assertStatus(200);

        $mayResp->assertJsonPath('data.totals.doctors_count', 1)
            ->assertJsonPath('data.doctors.0.doctor_id', 'DOC-P3-A')
            ->assertJsonPath('data.doctors.0.scheduled_minutes', 480)
            ->assertJsonPath('data.doctors.0.scheduled_hours', 8);

        // Verify CSV export protects against CSV formula injection and labels scheduled hours
        $csvResp = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->get('/api/v1/admin/shifts/reports/monthly/export?month=2026-04')
            ->assertStatus(200);

        $csv = (string) $csvResp->getContent();
        $this->assertStringContainsString('scheduled_hours', $csv);
        $this->assertStringContainsString('Scheduled hours (not attendance)', $csv);
        $this->assertStringContainsString("'=SUM(A1:A2)", $csv);
        $this->assertStringContainsString('deactivated', $csv);

        $this->assertDatabaseHas('audit_logs', [
            'event' => 'admin.shift.monthly_report_exported',
        ]);
    }

    public function test_monthly_csv_export_prepends_utf8_bom_for_arabic_doctor_names(): void
    {
        $arabicDoctor = Doctor::factory()->create([
            'doctor_id' => 'DOC-AR-CSV',
            'full_name' => 'د. سارة أحمد',
        ]);

        DoctorShift::factory()->create([
            'doctor_id' => $arabicDoctor->doctor_id,
            'type' => 'morning',
            'starts_at' => Carbon::parse('2026-06-10T05:00:00Z'),
            'ends_at' => Carbon::parse('2026-06-10T13:00:00Z'),
            'created_by' => $this->admin->doctor_id,
        ]);

        $csvResp = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken)
            ->get('/api/v1/admin/shifts/reports/monthly/export?month=2026-06')
            ->assertStatus(200);

        $csv = (string) $csvResp->getContent();
        $this->assertTrue(str_starts_with($csv, "\xEF\xBB\xBF"), 'CSV export must start with UTF-8 BOM.');
        $this->assertSame(1, substr_count($csv, "\xEF\xBB\xBF"), 'UTF-8 BOM must appear exactly once at the start.');
        $this->assertStringContainsString('د. سارة أحمد', $csv);
    }
}
