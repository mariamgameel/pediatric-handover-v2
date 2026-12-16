<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Contracts\FcmNotificationSender;
use App\Models\Doctor;
use App\Models\DoctorDeviceToken;
use App\Models\Patient;
use App\Services\Firebase\FcmHttpV1Sender;
use App\Services\Firebase\FcmSendResult;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

class FirebasePushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private ?string $tempCredentialsPath = null;

    protected function tearDown(): void
    {
        if ($this->tempCredentialsPath !== null && is_file($this->tempCredentialsPath)) {
            @unlink($this->tempCredentialsPath);
        }

        parent::tearDown();
    }

    /**
     * @return array{private_key: string, public_key: string, path: string}
     */
    private function createTemporaryServiceAccountFile(string $projectId = 'pd-app-30a4a'): array
    {
        $configArgs = [
            'digest_alg' => 'sha256',
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];

        $possiblePaths = [
            'C:/Program Files/Git/usr/ssl/openssl.cnf',
            'C:/Program Files/Git/mingw64/etc/ssl/openssl.cnf',
        ];
        foreach ($possiblePaths as $path) {
            if (file_exists($path)) {
                $configArgs['config'] = $path;
                break;
            }
        }

        $keyResource = openssl_pkey_new($configArgs);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $keyResource);

        $privateKey = '';
        openssl_pkey_export($keyResource, $privateKey, null, $configArgs);
        $details = openssl_pkey_get_details($keyResource);
        $publicKey = (string) ($details['key'] ?? '');

        $filePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'firebase_test_sa_' . uniqid('', true) . '.json';
        file_put_contents($filePath, json_encode([
            'type' => 'service_account',
            'project_id' => $projectId,
            'client_email' => 'firebase-adminsdk@pd-app-30a4a.iam.gserviceaccount.com',
            'private_key' => $privateKey,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], JSON_THROW_ON_ERROR));

        $this->tempCredentialsPath = $filePath;

        return [
            'private_key' => $privateKey,
            'public_key' => $publicKey,
            'path' => $filePath,
        ];
    }

    public function test_fcm_http_v1_sender_authenticates_and_sends_notification(): void
    {
        Cache::flush();
        $sa = $this->createTemporaryServiceAccountFile('pd-app-30a4a');

        config([
            'services.firebase.enabled' => true,
            'services.firebase.project_id' => 'pd-app-30a4a',
            'services.firebase.credentials_path' => $sa['path'],
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'ya29.test-fcm-access-token',
                'expires_in' => 3600,
                'token_type' => 'Bearer',
            ], 200),
            'https://fcm.googleapis.com/v1/projects/pd-app-30a4a/messages:send' => Http::response([
                'name' => 'projects/pd-app-30a4a/messages/0:123456',
            ], 200),
        ]);

        $sender = new FcmHttpV1Sender();
        $this->assertTrue($sender->isConfigured());

        $result = $sender->sendToToken(
            deviceToken: 'fcm_device_token_1234567890_abcdefghij',
            title: 'Urgent Clinical Update',
            body: 'An urgent clinical update was recorded for patient PAT-10001.',
            data: ['type' => 'urgent_clinical_update', 'patient_id' => 'PAT-10001'],
        );

        $this->assertTrue($result->success);
        $this->assertFalse($result->tokenInvalid);
        $this->assertSame('projects/pd-app-30a4a/messages/0:123456', $result->messageId);

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->url() === 'https://fcm.googleapis.com/v1/projects/pd-app-30a4a/messages:send'
                && $request->hasHeader('Authorization', 'Bearer ya29.test-fcm-access-token')
                && $request['message']['token'] === 'fcm_device_token_1234567890_abcdefghij'
                && $request['message']['notification']['title'] === 'Urgent Clinical Update'
                && $request['message']['data']['patient_id'] === 'PAT-10001';
        });
    }

    public function test_fcm_http_v1_sender_flags_unregistered_tokens_as_invalid(): void
    {
        Cache::flush();
        $sa = $this->createTemporaryServiceAccountFile('pd-app-30a4a');

        config([
            'services.firebase.enabled' => true,
            'services.firebase.project_id' => 'pd-app-30a4a',
            'services.firebase.credentials_path' => $sa['path'],
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'ya29.test-fcm-access-token',
                'expires_in' => 3600,
            ], 200),
            'https://fcm.googleapis.com/v1/projects/pd-app-30a4a/messages:send' => Http::response([
                'error' => [
                    'code' => 404,
                    'message' => 'Requested entity was not found.',
                    'status' => 'NOT_FOUND',
                    'details' => [
                        ['errorCode' => 'UNREGISTERED'],
                    ],
                ],
            ], 404),
        ]);

        $sender = new FcmHttpV1Sender();
        $result = $sender->sendToToken('fcm_stale_token_1234567890_abcdefghij', 'Title', 'Body');

        $this->assertFalse($result->success);
        $this->assertTrue($result->tokenInvalid);
        $this->assertSame('UNREGISTERED', $result->errorCode);
    }

    public function test_urgent_clinical_update_notifies_other_active_approved_doctors_without_phi_leak_and_prunes_stale_tokens(): void
    {
        $author = Doctor::factory()->create(['doctor_id' => 'DOC-AUTHOR-01']);
        $colleague = Doctor::factory()->create(['doctor_id' => 'DOC-PEER-01']);
        $pendingDoctor = Doctor::factory()->pending()->create(['doctor_id' => 'DOC-PENDING-01']);
        $deactivatedDoctor = Doctor::factory()->create(['doctor_id' => 'DOC-INACTIVE-01']);

        $patient = Patient::factory()->create([
            'patient_id' => 'PAT-URGENT-01',
            'full_name' => 'Secret Pediatric Patient Name',
        ]);

        // Author's own device (should NOT be notified)
        DoctorDeviceToken::factory()->create([
            'doctor_id' => $author->doctor_id,
            'token' => 'fcm_author_token_1234567890_abcdefghij',
            'token_hash' => DoctorDeviceToken::hashToken('fcm_author_token_1234567890_abcdefghij'),
            'platform' => 'android',
        ]);

        // Active colleague's valid device (SHOULD be notified)
        DoctorDeviceToken::factory()->create([
            'doctor_id' => $colleague->doctor_id,
            'token' => 'fcm_peer_valid_token_1234567890_abcdefgh',
            'token_hash' => DoctorDeviceToken::hashToken('fcm_peer_valid_token_1234567890_abcdefgh'),
            'platform' => 'ios',
        ]);

        // Active colleague's stale device (should be pruned when FCM says UNREGISTERED)
        DoctorDeviceToken::factory()->create([
            'doctor_id' => $colleague->doctor_id,
            'token' => 'fcm_peer_stale_token_1234567890_abcdefgh',
            'token_hash' => DoctorDeviceToken::hashToken('fcm_peer_stale_token_1234567890_abcdefgh'),
            'platform' => 'android',
        ]);

        // Pending doctor's device (should NOT be notified)
        DoctorDeviceToken::factory()->create([
            'doctor_id' => $pendingDoctor->doctor_id,
            'token' => 'fcm_pending_token_1234567890_abcdefghij',
            'token_hash' => DoctorDeviceToken::hashToken('fcm_pending_token_1234567890_abcdefghij'),
            'platform' => 'android',
        ]);

        // Soft-deleted doctor
        $deactivatedDoctor->delete();

        $sentMessages = [];
        $fakeSender = new class ($sentMessages) implements FcmNotificationSender {
            /** @param array<int, array<string, mixed>> $sentMessages */
            public function __construct(public array &$sentMessages)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function sendToToken(string $deviceToken, string $title, string $body, array $data = []): FcmSendResult
            {
                $this->sentMessages[] = [
                    'token' => $deviceToken,
                    'title' => $title,
                    'body' => $body,
                    'data' => $data,
                ];

                if (str_contains($deviceToken, 'stale')) {
                    return FcmSendResult::failed('UNREGISTERED', 'Stale token', true);
                }

                return FcmSendResult::succeeded('projects/pd-app-30a4a/messages/ok');
            }
        };

        $this->app->instance(FcmNotificationSender::class, $fakeSender);

        Sanctum::actingAs($author, ['doctor']);

        $response = $this->withHeader('Idempotency-Key', 'urgent-key-12345')
            ->postJson("/api/v1/patients/{$patient->patient_id}/updates", [
                'content' => 'Confidential clinical note: oxygen dropped to 84%',
                'is_urgent' => true,
                'urgency_reason' => 'Acute desaturation',
            ]);

        $response->assertStatus(201);

        // Only colleague's two devices were targeted (author and pending doctor excluded)
        $this->assertCount(2, $sentMessages);
        $targetedTokens = array_column($sentMessages, 'token');
        $this->assertContains('fcm_peer_valid_token_1234567890_abcdefgh', $targetedTokens);
        $this->assertContains('fcm_peer_stale_token_1234567890_abcdefgh', $targetedTokens);

        // PHI protection: neither patient full_name nor clinical note content appears in lock-screen text
        foreach ($sentMessages as $message) {
            $this->assertStringContainsString('PAT-URGENT-01', (string) $message['body']);
            $this->assertStringNotContainsString('Secret Pediatric Patient Name', (string) $message['body']);
            $this->assertStringNotContainsString('oxygen dropped', (string) $message['body']);
            $this->assertSame('urgent_clinical_update', $message['data']['type']);
        }

        // Stale token was automatically pruned from database
        $this->assertDatabaseMissing('doctor_device_tokens', [
            'token_hash' => DoctorDeviceToken::hashToken('fcm_peer_stale_token_1234567890_abcdefgh'),
        ]);
        $this->assertDatabaseHas('doctor_device_tokens', [
            'token_hash' => DoctorDeviceToken::hashToken('fcm_peer_valid_token_1234567890_abcdefgh'),
        ]);

        // Idempotent replay MUST NOT send duplicate push notifications
        $this->withHeader('Idempotency-Key', 'urgent-key-12345')
            ->postJson("/api/v1/patients/{$patient->patient_id}/updates", [
                'content' => 'Confidential clinical note: oxygen dropped to 84%',
                'is_urgent' => true,
                'urgency_reason' => 'Acute desaturation',
            ])->assertStatus(200);

        $this->assertCount(2, $sentMessages);

        // Non-urgent update MUST NOT send push notifications
        $this->withHeader('Idempotency-Key', 'routine-key-12345')
            ->postJson("/api/v1/patients/{$patient->patient_id}/updates", [
                'content' => 'Routine stable vitals check.',
                'is_urgent' => false,
            ])->assertStatus(201);

        $this->assertCount(2, $sentMessages);
    }

    public function test_admin_is_notified_on_registration_and_doctor_is_notified_on_approval(): void
    {
        $admin = Doctor::factory()->admin()->create(['doctor_id' => 'DOC-ADMIN-PUSH']);
        DoctorDeviceToken::factory()->create([
            'doctor_id' => $admin->doctor_id,
            'token' => 'fcm_admin_token_1234567890_abcdefghijk',
            'token_hash' => DoctorDeviceToken::hashToken('fcm_admin_token_1234567890_abcdefghijk'),
            'platform' => 'android',
        ]);

        $sentMessages = [];
        $fakeSender = new class ($sentMessages) implements FcmNotificationSender {
            /** @param array<int, array<string, mixed>> $sentMessages */
            public function __construct(public array &$sentMessages)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function sendToToken(string $deviceToken, string $title, string $body, array $data = []): FcmSendResult
            {
                $this->sentMessages[] = compact('deviceToken', 'title', 'body', 'data');

                return FcmSendResult::succeeded('projects/pd-app-30a4a/messages/ok');
            }
        };
        $this->app->instance(FcmNotificationSender::class, $fakeSender);

        // 1. New doctor registers -> admin receives notification
        $this->postJson('/api/v1/auth/register', [
            'doctor_id' => 'DOC-NEW-99',
            'full_name' => 'Dr. New Resident',
            'email' => 'new.resident@hospital.local',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ])->assertStatus(202);

        $this->assertCount(1, $sentMessages);
        $this->assertSame('doctor_registration_pending', $sentMessages[0]['data']['type']);
        $this->assertSame('DOC-NEW-99', $sentMessages[0]['data']['doctor_id']);

        // 2. Pending doctor has a device token and admin approves them -> doctor receives notification
        DoctorDeviceToken::factory()->create([
            'doctor_id' => 'DOC-NEW-99',
            'token' => 'fcm_newdoc_token_1234567890_abcdefghij',
            'token_hash' => DoctorDeviceToken::hashToken('fcm_newdoc_token_1234567890_abcdefghij'),
            'platform' => 'ios',
        ]);

        Sanctum::actingAs($admin, ['doctor', 'admin']);

        $this->postJson('/api/v1/admin/doctors/DOC-NEW-99/approve')
            ->assertStatus(200);

        $this->assertCount(2, $sentMessages);
        $this->assertSame('doctor_approved', $sentMessages[1]['data']['type']);
        $this->assertSame('fcm_newdoc_token_1234567890_abcdefghij', $sentMessages[1]['deviceToken']);
    }

    public function test_firebase_test_push_artisan_command_reports_status_cleanly(): void
    {
        $doctor = Doctor::factory()->create(['doctor_id' => 'DOC-CLI-01']);

        config(['services.firebase.enabled' => false]);
        $this->artisan('firebase:test-push', ['doctor_id' => 'DOC-CLI-01'])
            ->expectsOutputToContain('FIREBASE_PUSH_ENABLED is false')
            ->assertExitCode(1);

        config(['services.firebase.enabled' => true]);
        DoctorDeviceToken::factory()->create([
            'doctor_id' => $doctor->doctor_id,
            'token' => 'fcm_cli_token_1234567890_abcdefghijklm',
            'token_hash' => DoctorDeviceToken::hashToken('fcm_cli_token_1234567890_abcdefghijklm'),
            'platform' => 'android',
        ]);

        $this->app->instance(FcmNotificationSender::class, new class () implements FcmNotificationSender {
            public function isConfigured(): bool
            {
                return true;
            }

            public function sendToToken(string $deviceToken, string $title, string $body, array $data = []): FcmSendResult
            {
                return FcmSendResult::succeeded('projects/pd-app-30a4a/messages/cli-ok');
            }
        });

        $this->artisan('firebase:test-push', ['doctor_id' => 'DOC-CLI-01'])
            ->expectsOutputToContain('Sent: 1, Failed: 0, Invalid tokens removed: 0.')
            ->assertExitCode(0);
    }

    public function test_google_verifier_accepts_both_single_client_id_and_additional_mobile_client_ids(): void
    {
        Cache::forget('google_openid_jwks');
        $sa = $this->createTemporaryServiceAccountFile();
        $keyResource = openssl_pkey_get_private($sa['private_key']);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $keyResource);
        $details = openssl_pkey_get_details($keyResource);

        $jwks = [
            'keys' => [
                [
                    'kty' => 'RSA',
                    'alg' => 'RS256',
                    'use' => 'sig',
                    'kid' => 'multi-kid',
                    'n' => rtrim(strtr(base64_encode($details['rsa']['n']), '+/', '-_'), '='),
                    'e' => rtrim(strtr(base64_encode($details['rsa']['e']), '+/', '-_'), '='),
                ],
            ],
        ];

        Http::fake([
            'https://www.googleapis.com/oauth2/v3/certs' => Http::response($jwks, 200),
        ]);

        config([
            'services.google.client_id' => 'web-client-id.apps.googleusercontent.com',
            'services.google.client_ids' => ['ios-client-id.apps.googleusercontent.com'],
        ]);

        Doctor::factory()->create([
            'doctor_id' => 'DOC-MULTI-G1',
            'google_id' => 'google-sub-multi-01',
            'email' => 'multi@hospital.local',
        ]);

        $webToken = JWT::encode([
            'iss' => 'https://accounts.google.com',
            'aud' => 'web-client-id.apps.googleusercontent.com',
            'sub' => 'google-sub-multi-01',
            'email' => 'multi@hospital.local',
            'email_verified' => true,
            'name' => 'Dr. Multi',
            'exp' => time() + 3600,
            'iat' => time(),
        ], $sa['private_key'], 'RS256', 'multi-kid');

        $iosToken = JWT::encode([
            'iss' => 'https://accounts.google.com',
            'aud' => 'ios-client-id.apps.googleusercontent.com',
            'sub' => 'google-sub-multi-01',
            'email' => 'multi@hospital.local',
            'email_verified' => true,
            'name' => 'Dr. Multi',
            'exp' => time() + 3600,
            'iat' => time(),
        ], $sa['private_key'], 'RS256', 'multi-kid');

        $this->postJson('/api/v1/auth/google', ['id_token' => $webToken])->assertStatus(200);
        $this->postJson('/api/v1/auth/google', ['id_token' => $iosToken])->assertStatus(200);
    }
}
