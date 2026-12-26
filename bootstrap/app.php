<?php

declare(strict_types=1);

use App\Http\Middleware\AddRequestContext;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\EnsureDoctorIsActive;
use App\Http\Middleware\EnsureDoctorIsAdmin;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => null);

        $trustedProxies = env('TRUSTED_PROXIES');
        if (is_string($trustedProxies) && trim($trustedProxies) !== '') {
            $proxies = trim($trustedProxies) === '*'
                ? '*'
                : array_values(array_filter(array_map('trim', explode(',', $trustedProxies))));

            if ($proxies !== []) {
                $middleware->trustProxies(at: $proxies);
            }
        }

        $middleware->append([
            AddRequestContext::class,
            AddSecurityHeaders::class,
        ]);

        $middleware->alias([
            'doctor.active' => EnsureDoctorIsActive::class,
            'admin' => EnsureDoctorIsAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => true,
        );

        $exceptions->render(function (Throwable $e, Request $request) {
            if ($e instanceof ValidationException) {
                return ApiResponse::error('Validation failed.', 'validation_failed', 422, $e->errors());
            }

            if ($e instanceof AuthenticationException) {
                return ApiResponse::error('Unauthenticated.', 'unauthenticated', 401);
            }

            if ($e instanceof \App\Exceptions\EmailChangeNotAllowedException) {
                return ApiResponse::error(
                    $e->getMessage(),
                    'email_change_not_allowed',
                    403
                );
            }

            if ($e instanceof \App\Exceptions\PasswordChangeNotAllowedException) {
                return ApiResponse::error(
                    $e->getMessage(),
                    'password_change_not_allowed',
                    403
                );
            }

            if ($e instanceof \App\Exceptions\CannotDeletePatientWithUpdatesException) {
                return ApiResponse::error(
                    $e->getMessage() ?: 'Cannot delete patient because clinical updates exist.',
                    'patient_has_clinical_updates',
                    409
                );
            }

            if ($e instanceof \App\Exceptions\IdempotencyKeyConflictException) {
                return ApiResponse::error(
                    $e->getMessage(),
                    'idempotency_key_conflict',
                    409
                );
            }

            if ($e instanceof \App\Exceptions\ShiftOverlapException) {
                return ApiResponse::error(
                    $e->getMessage(),
                    'shift_overlap',
                    409,
                    null,
                    $e->conflicts !== [] ? ['conflicts' => $e->conflicts] : null
                );
            }

            if ($e instanceof \App\Exceptions\ClinicalProfileConflictException) {
                return ApiResponse::error(
                    $e->getMessage(),
                    'clinical_profile_conflict',
                    409,
                    null,
                    ['current_last_event_id' => $e->currentLastEventId]
                );
            }

            if ($e instanceof AuthorizationException || $e instanceof AccessDeniedHttpException) {
                return ApiResponse::error('This action is unauthorized.', 'forbidden', 403);
            }

            if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
                return ApiResponse::error('Resource not found.', 'not_found', 404);
            }

            if ($e instanceof MethodNotAllowedHttpException) {
                return ApiResponse::error('Method not allowed.', 'method_not_allowed', 405)
                    ->withHeaders($e->getHeaders());
            }

            if ($e instanceof ThrottleRequestsException) {
                Log::channel('audit')->warning('rate_limit.exceeded', [
                    'doctor_id' => $request->user()?->doctor_id,
                    'method' => $request->method(),
                    'path' => $request->path(),
                    'ip' => $request->ip(),
                ]);

                return ApiResponse::error('Too many requests.', 'too_many_requests', 429)
                    ->withHeaders($e->getHeaders());
            }

            if ($e instanceof ConflictHttpException) {
                return ApiResponse::error($e->getMessage() ?: 'Conflict.', 'conflict', 409)
                    ->withHeaders($e->getHeaders());
            }

            if ($e instanceof HttpExceptionInterface) {
                $statusCode = $e->getStatusCode();

                if ($statusCode >= 500) {
                    report($e);

                    $defaultMessage = $statusCode === 503
                        ? 'Service unavailable.'
                        : 'Internal server error.';
                    $errorCode = $statusCode === 503 ? 'service_unavailable' : 'server_error';
                    $message = config('app.debug') && $e->getMessage() !== ''
                        ? $e->getMessage()
                        : $defaultMessage;

                    return ApiResponse::error($message, $errorCode, $statusCode)
                        ->withHeaders($e->getHeaders());
                }

                return ApiResponse::error(
                    $e->getMessage() ?: 'HTTP error occurred.',
                    'http_error',
                    $statusCode
                )->withHeaders($e->getHeaders());
            }

            report($e);

            $message = config('app.debug') ? $e->getMessage() : 'Internal server error.';

            return ApiResponse::error($message, 'server_error', 500);
        });
    })->create();
