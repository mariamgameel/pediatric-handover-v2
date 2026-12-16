<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Devices\DeleteDeviceTokenRequest;
use App\Http\Requests\Api\Devices\StoreDeviceTokenRequest;
use App\Http\Resources\DeviceTokenResource;
use App\Models\Doctor;
use App\Services\AuditService;
use App\Services\PushNotificationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeviceTokenController extends Controller
{
    public function __construct(
        protected PushNotificationService $pushNotificationService,
        protected AuditService $auditService,
    ) {
    }

    /**
     * List the authenticated doctor's registered push notification devices.
     */
    public function index(Request $request): JsonResponse
    {
        /** @var Doctor $doctor */
        $doctor = $request->user();

        $devices = $this->pushNotificationService->listTokensForDoctor($doctor);

        /** @var list<array<string, mixed>> $items */
        $items = DeviceTokenResource::collection($devices)->resolve();

        return ApiResponse::success([
            'devices' => $items,
        ]);
    }

    /**
     * Register or refresh an FCM device token for push notifications.
     */
    public function store(StoreDeviceTokenRequest $request): JsonResponse
    {
        /** @var Doctor $doctor */
        $doctor = $request->user();
        $validated = $request->validated();

        $device = $this->pushNotificationService->registerToken(
            doctor: $doctor,
            token: (string) $validated['token'],
            platform: (string) $validated['platform'],
            deviceName: isset($validated['device_name']) ? (string) $validated['device_name'] : null,
        );

        $this->auditService->record(
            event: 'device.token.registered',
            actorDoctorId: $doctor->doctor_id,
            targetType: 'device_token',
            targetId: (string) $device->id,
            metadata: [
                'platform' => $device->platform,
            ],
            ipAddress: $request->ip(),
        );

        return ApiResponse::success([
            'device' => new DeviceTokenResource($device),
        ], 'Device registered for push notifications.');
    }

    /**
     * Unregister an FCM device token for the authenticated doctor.
     */
    public function destroy(DeleteDeviceTokenRequest $request): JsonResponse
    {
        /** @var Doctor $doctor */
        $doctor = $request->user();

        $removed = $this->pushNotificationService->unregisterToken(
            doctor: $doctor,
            token: (string) $request->validated('token'),
        );

        if ($removed) {
            $this->auditService->record(
                event: 'device.token.unregistered',
                actorDoctorId: $doctor->doctor_id,
                targetType: 'doctor',
                targetId: $doctor->doctor_id,
                ipAddress: $request->ip(),
            );
        }

        return ApiResponse::success(null, 'Device unregistered from push notifications.');
    }
}
