<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Doctors;

use App\Models\Doctor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DoctorDirectoryApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_request_returns_401(): void
    {
        $response = $this->getJson('/api/v1/doctors/directory');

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
            ->getJson('/api/v1/doctors/directory');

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
            ->getJson('/api/v1/doctors/directory');

        $response->assertStatus(401)
            ->assertJson([
                'success' => false,
                'error' => ['code' => 'unauthenticated'],
            ]);
    }

    public function test_returns_only_minimal_fields_for_approved_and_deactivated_doctors_excluding_pending(): void
    {
        $viewer = Doctor::factory()->create([
            'doctor_id' => 'DOC-DIR-02',
            'full_name' => 'Dr. Mona Zaki',
            'email' => 'mona@hospital.local',
            'phone_number' => '+201001111111',
            'is_admin' => false,
        ]);

        $admin = Doctor::factory()->admin()->create([
            'doctor_id' => 'DOC-DIR-01',
            'full_name' => 'Dr. Ahmed Hassan',
            'email' => 'ahmed@hospital.local',
            'phone_number' => '+201002222222',
        ]);

        $deactivated = Doctor::factory()->create([
            'doctor_id' => 'DOC-DIR-03',
            'full_name' => 'Dr. Tariq Former',
            'email' => 'tariq@hospital.local',
        ]);
        $deactivated->delete();

        // Pending (unapproved) doctors — must be excluded whether active or soft-deleted
        Doctor::factory()->pending()->create([
            'doctor_id' => 'DOC-PEND-01',
            'full_name' => 'Dr. Aaa Pending',
        ]);

        $deletedPending = Doctor::factory()->pending()->create([
            'doctor_id' => 'DOC-PEND-02',
            'full_name' => 'Dr. Bbb Deleted Pending',
        ]);
        $deletedPending->delete();

        $token = $viewer->createToken('test-device')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/doctors/directory');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', null)
            ->assertJsonCount(3, 'data')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    '*' => ['doctor_id', 'full_name', 'is_deactivated'],
                ],
                'meta' => [
                    'current_page',
                    'per_page',
                    'total',
                    'last_page',
                ],
            ]);

        $items = $response->json('data');

        // Ordered by full_name ASC
        $this->assertSame([
            [
                'doctor_id' => $admin->doctor_id,
                'full_name' => 'Dr. Ahmed Hassan',
                'is_deactivated' => false,
            ],
            [
                'doctor_id' => $viewer->doctor_id,
                'full_name' => 'Dr. Mona Zaki',
                'is_deactivated' => false,
            ],
            [
                'doctor_id' => $deactivated->doctor_id,
                'full_name' => 'Dr. Tariq Former',
                'is_deactivated' => true,
            ],
        ], $items);

        // Strictly no sensitive fields
        foreach ($items as $item) {
            $this->assertSame(['doctor_id', 'full_name', 'is_deactivated'], array_keys($item));
            $this->assertArrayNotHasKey('email', $item);
            $this->assertArrayNotHasKey('phone_number', $item);
            $this->assertArrayNotHasKey('is_admin', $item);
            $this->assertArrayNotHasKey('is_approved', $item);
            $this->assertArrayNotHasKey('approved_at', $item);
        }
    }

    public function test_search_and_page_pagination_work_and_do_not_search_email(): void
    {
        $viewer = Doctor::factory()->create([
            'doctor_id' => 'DOC-SRC-01',
            'full_name' => 'Dr. Alice',
            'email' => 'unique-secret-email@hospital.local',
        ]);
        Doctor::factory()->create([
            'doctor_id' => 'DOC-SRC-02',
            'full_name' => 'Dr. Bob',
        ]);
        Doctor::factory()->create([
            'doctor_id' => 'DOC-SRC-03',
            'full_name' => 'Dr. Charlie',
        ]);

        $token = $viewer->createToken('test-device')->plainTextToken;

        // Search by name
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/doctors/directory?search=Bob')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.doctor_id', 'DOC-SRC-02');

        // Search by doctor_id
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/doctors/directory?search=DOC-SRC-03')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.doctor_id', 'DOC-SRC-03');

        // Search must NOT match email
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/doctors/directory?search=unique-secret-email')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // Pagination
        $page1 = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/doctors/directory?per_page=2&page=1');

        $page1->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);

        $page2 = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/doctors/directory?per_page=2&page=2');

        $page2->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('data.0.doctor_id', 'DOC-SRC-03');

        // Validation
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/doctors/directory?per_page=51')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
    }
}
