<?php

declare(strict_types=1);

namespace App\Services\Firebase;

use App\Contracts\FcmNotificationSender;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class FcmHttpV1Sender implements FcmNotificationSender
{
    private const OAUTH_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const ACCESS_TOKEN_CACHE_KEY = 'firebase_fcm_oauth_access_token';

    private const ACCESS_TOKEN_TTL_SECONDS = 3000;

    /**
     * @var array{project_id: string, client_email: string, private_key: string, token_uri: string}|null
     */
    private ?array $cachedServiceAccount = null;

    public function isConfigured(): bool
    {
        if (! (bool) config('services.firebase.enabled', false)) {
            return false;
        }

        return $this->loadServiceAccount() !== null;
    }

    /**
     * Send a push notification via Firebase Cloud Messaging HTTP v1 API.
     *
     * @param  array<string, string>  $data
     */
    public function sendToToken(
        string $deviceToken,
        string $title,
        string $body,
        array $data = [],
    ): FcmSendResult {
        $deviceToken = trim($deviceToken);
        if ($deviceToken === '') {
            return FcmSendResult::failed('INVALID_ARGUMENT', 'Device token is empty.', true);
        }

        if (! (bool) config('services.firebase.enabled', false)) {
            return FcmSendResult::failed('FIREBASE_DISABLED', 'Firebase push notifications are disabled.');
        }

        $serviceAccount = $this->loadServiceAccount();
        if ($serviceAccount === null) {
            return FcmSendResult::failed('FIREBASE_NOT_CONFIGURED', 'Firebase service account credentials are missing or invalid.');
        }

        try {
            $accessToken = $this->getAccessToken($serviceAccount);
        } catch (Throwable $e) {
            Log::warning('Failed to obtain Firebase OAuth2 access token.', [
                'error' => $e->getMessage(),
            ]);

            return FcmSendResult::failed('OAUTH_TOKEN_ERROR', 'Unable to authenticate with Firebase.');
        }

        $stringData = [];
        foreach ($data as $key => $value) {
            $stringData[(string) $key] = (string) $value;
        }

        $payload = [
            'message' => [
                'token' => $deviceToken,
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'android' => [
                    'priority' => 'HIGH',
                ],
                'apns' => [
                    'headers' => [
                        'apns-priority' => '10',
                    ],
                    'payload' => [
                        'aps' => [
                            'sound' => 'default',
                        ],
                    ],
                ],
            ],
        ];

        if ($stringData !== []) {
            $payload['message']['data'] = $stringData;
        }

        $endpoint = sprintf(
            'https://fcm.googleapis.com/v1/projects/%s/messages:send',
            rawurlencode($serviceAccount['project_id'])
        );

        try {
            $response = Http::timeout(8)
                ->withToken($accessToken)
                ->acceptJson()
                ->post($endpoint, $payload);
        } catch (Throwable $e) {
            Log::warning('FCM HTTP v1 request failed due to network error.', [
                'token_hash' => hash('sha256', $deviceToken),
                'error' => $e->getMessage(),
            ]);

            return FcmSendResult::failed('NETWORK_ERROR', 'Failed to reach Firebase Cloud Messaging.');
        }

        if ($response->successful()) {
            $messageName = $response->json('name');

            return FcmSendResult::succeeded(is_string($messageName) ? $messageName : null);
        }

        $status = $response->status();
        $errorStatus = (string) ($response->json('error.status') ?? 'HTTP_' . $status);
        $errorMessage = (string) ($response->json('error.message') ?? 'FCM send failed.');
        $fcmErrorCode = $this->extractFcmErrorCode($response->json('error.details'));
        $resolvedCode = $fcmErrorCode ?? $errorStatus;

        $isTokenInvalid = $status === 404
            || in_array($resolvedCode, ['UNREGISTERED', 'SENDER_ID_MISMATCH'], true)
            || ($resolvedCode === 'INVALID_ARGUMENT' && str_contains(strtolower($errorMessage), 'registration token'));

        if ($status === 401) {
            Cache::forget($this->accessTokenCacheKey($serviceAccount));
        }

        Log::warning('FCM HTTP v1 send returned an error.', [
            'token_hash' => hash('sha256', $deviceToken),
            'http_status' => $status,
            'error_code' => $resolvedCode,
            'token_invalid' => $isTokenInvalid,
        ]);

        return FcmSendResult::failed($resolvedCode, $errorMessage, $isTokenInvalid);
    }

    /**
     * Obtain a cached Google OAuth2 access token signed with the Firebase service account private key.
     *
     * @param  array{project_id: string, client_email: string, private_key: string, token_uri: string}  $serviceAccount
     */
    private function getAccessToken(array $serviceAccount): string
    {
        $cacheKey = $this->accessTokenCacheKey($serviceAccount);

        /** @var string $token */
        $token = Cache::remember($cacheKey, self::ACCESS_TOKEN_TTL_SECONDS, function () use ($serviceAccount): string {
            $now = time();
            $assertion = JWT::encode([
                'iss' => $serviceAccount['client_email'],
                'sub' => $serviceAccount['client_email'],
                'aud' => $serviceAccount['token_uri'],
                'scope' => self::FCM_SCOPE,
                'iat' => $now,
                'exp' => $now + 3600,
            ], $serviceAccount['private_key'], 'RS256');

            $response = Http::timeout(8)
                ->asForm()
                ->post($serviceAccount['token_uri'], [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $assertion,
                ]);

            if (! $response->successful()) {
                throw new RuntimeException('Google OAuth2 token endpoint returned HTTP ' . $response->status() . '.');
            }

            $accessToken = $response->json('access_token');
            if (! is_string($accessToken) || trim($accessToken) === '') {
                throw new RuntimeException('Google OAuth2 response did not include an access_token.');
            }

            return $accessToken;
        });

        return $token;
    }

    /**
     * Load and validate the Firebase Service Account JSON file.
     *
     * @return array{project_id: string, client_email: string, private_key: string, token_uri: string}|null
     */
    private function loadServiceAccount(): ?array
    {
        if ($this->cachedServiceAccount !== null) {
            return $this->cachedServiceAccount;
        }

        $configuredPath = trim((string) config('services.firebase.credentials_path', ''));
        if ($configuredPath === '') {
            return null;
        }

        $resolvedPath = $this->resolveCredentialsPath($configuredPath);
        if (! is_file($resolvedPath) || ! is_readable($resolvedPath)) {
            return null;
        }

        $rawJson = file_get_contents($resolvedPath);
        if (! is_string($rawJson) || $rawJson === '') {
            return null;
        }

        $decoded = json_decode($rawJson, true);
        if (! is_array($decoded)) {
            return null;
        }

        $projectId = trim((string) config('services.firebase.project_id', ''));
        if ($projectId === '' && isset($decoded['project_id']) && is_string($decoded['project_id'])) {
            $projectId = trim($decoded['project_id']);
        }

        $clientEmail = isset($decoded['client_email']) && is_string($decoded['client_email'])
            ? trim($decoded['client_email'])
            : '';
        $privateKey = isset($decoded['private_key']) && is_string($decoded['private_key'])
            ? trim($decoded['private_key'])
            : '';
        $tokenUri = isset($decoded['token_uri']) && is_string($decoded['token_uri']) && trim($decoded['token_uri']) !== ''
            ? trim($decoded['token_uri'])
            : self::OAUTH_TOKEN_URL;

        if ($projectId === '' || $clientEmail === '' || $privateKey === '') {
            return null;
        }

        $this->cachedServiceAccount = [
            'project_id' => $projectId,
            'client_email' => $clientEmail,
            'private_key' => $privateKey,
            'token_uri' => $tokenUri,
        ];

        return $this->cachedServiceAccount;
    }

    private function resolveCredentialsPath(string $path): string
    {
        // Support absolute Unix paths (/...) and Windows paths (C:\... or C:/...)
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1) {
            return $path;
        }

        return base_path($path);
    }

    /**
     * @param  array{project_id: string, client_email: string, private_key: string, token_uri: string}  $serviceAccount
     */
    private function accessTokenCacheKey(array $serviceAccount): string
    {
        return self::ACCESS_TOKEN_CACHE_KEY . ':' . hash('sha256', $serviceAccount['project_id'] . '|' . $serviceAccount['client_email']);
    }

    private function extractFcmErrorCode(mixed $details): ?string
    {
        if (! is_array($details)) {
            return null;
        }

        foreach ($details as $detail) {
            if (is_array($detail) && isset($detail['errorCode']) && is_string($detail['errorCode']) && $detail['errorCode'] !== '') {
                return $detail['errorCode'];
            }
        }

        return null;
    }
}
