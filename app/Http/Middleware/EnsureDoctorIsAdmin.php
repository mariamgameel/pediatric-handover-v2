<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\AuditService;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureDoctorIsAdmin
{
    public function __construct(
        protected AuditService $auditService,
    ) {
    }
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isAdmin()) {
            $this->auditService->record(
                event: 'admin.access.denied',
                actorDoctorId: $user?->doctor_id,
                metadata: [
                    'reason' => 'not_admin',
                    'method' => $request->method(),
                    'path' => $request->path(),
                ],
                ipAddress: $request->ip(),
                level: 'warning',
            );

            return ApiResponse::error('Administrator access required.', 'forbidden', 403);
        }

        if ($user->currentAccessToken() !== null && ! $user->tokenCan('admin')) {
            $this->auditService->record(
                event: 'admin.access.denied',
                actorDoctorId: $user->doctor_id,
                metadata: [
                    'reason' => 'missing_admin_token_ability',
                    'method' => $request->method(),
                    'path' => $request->path(),
                ],
                ipAddress: $request->ip(),
                level: 'warning',
            );

            return ApiResponse::error('Administrator access required.', 'forbidden', 403);
        }

        return $next($request);
    }
}
