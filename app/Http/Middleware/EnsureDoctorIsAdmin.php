<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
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
            return ApiResponse::error('Administrator access required.', 'forbidden', 403);
        }

        if ($user->currentAccessToken() !== null && ! $user->tokenCan('admin')) {
            return ApiResponse::error('Administrator access required.', 'forbidden', 403);
        }

        return $next($request);
    }
}
