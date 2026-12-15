<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class EnsureDoctorIsActive
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $user->trashed()) {
            if (method_exists($user, 'currentAccessToken') && $user->currentAccessToken() !== null) {
                $user->currentAccessToken()->delete();
            }

            Log::channel('audit')->warning('auth.token.revoked_inactive', [
                'doctor_id' => $user->doctor_id,
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);

            return ApiResponse::error('Your doctor account is inactive.', 'unauthenticated', 401);
        }

        if ($user !== null && ! $user->isApproved()) {
            if (method_exists($user, 'currentAccessToken') && $user->currentAccessToken() !== null) {
                $user->currentAccessToken()->delete();
            }

            Log::channel('audit')->warning('auth.token.revoked_pending', [
                'doctor_id' => $user->doctor_id,
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);

            return ApiResponse::error('Your doctor account is pending administrator approval.', 'account_pending_approval', 403);
        }

        return $next($request);
    }
}
