<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class EnsureDoctorIsAdmin
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isAdmin()) {
            Log::channel('audit')->warning('admin.access.denied', [
                'doctor_id' => $user?->doctor_id,
                'reason' => 'not_admin',
                'method' => $request->method(),
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);

            return ApiResponse::error('Administrator access required.', 'forbidden', 403);
        }

        if ($user->currentAccessToken() !== null && ! $user->tokenCan('admin')) {
            Log::channel('audit')->warning('admin.access.denied', [
                'doctor_id' => $user->doctor_id,
                'reason' => 'missing_admin_token_ability',
                'method' => $request->method(),
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);

            return ApiResponse::error('Administrator access required.', 'forbidden', 403);
        }

        return $next($request);
    }
}
