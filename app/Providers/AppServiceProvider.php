<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\FcmNotificationSender;
use App\Contracts\GoogleIdTokenVerifier;
use App\Models\AuditLog;
use App\Models\ClinicalUpdate;
use App\Models\Doctor;
use App\Models\DoctorShift;
use App\Models\Patient;
use App\Policies\AuditLogPolicy;
use App\Policies\ClinicalUpdatePolicy;
use App\Policies\DoctorPolicy;
use App\Policies\DoctorShiftPolicy;
use App\Policies\PatientPolicy;
use App\Services\Firebase\FcmHttpV1Sender;
use App\Services\Google\JwtGoogleIdTokenVerifier;
use App\Support\OpenApiDocumentEnricher;
use Dedoc\Scramble\Scramble;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        config(['sanctum.routes' => false]);

        $this->app->bind(GoogleIdTokenVerifier::class, JwtGoogleIdTokenVerifier::class);
        $this->app->bind(FcmNotificationSender::class, FcmHttpV1Sender::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Patient::class, PatientPolicy::class);
        Gate::policy(Doctor::class, DoctorPolicy::class);
        Gate::policy(ClinicalUpdate::class, ClinicalUpdatePolicy::class);
        Gate::policy(AuditLog::class, AuditLogPolicy::class);
        Gate::policy(DoctorShift::class, DoctorShiftPolicy::class);

        Scramble::configure()
            ->withDocumentTransformers([
                OpenApiDocumentEnricher::class,
            ]);

        Gate::define('viewApiDocs', function (?Doctor $user = null): bool {
            if (! (bool) config('hospital.api_docs_enabled', false)) {
                return false;
            }

            if ($this->app->environment(['local', 'testing']) || (bool) config('hospital.api_docs_public', false)) {
                return true;
            }

            return $user !== null && $user->isAdmin();
        });

        Password::defaults(function () {
            return Password::min(10)->mixedCase()->numbers();
        });

        RateLimiter::for('api-login', function (Request $request): array {
            $rawEmail = $request->input('email');
            $email = is_string($rawEmail) ? strtolower(trim($rawEmail)) : '';
            $ip = (string) $request->ip();

            $limits = [
                Limit::perMinute(5)->by($ip . '|' . $email),
                Limit::perMinute(20)->by('ip:' . $ip),
            ];

            if ($email !== '') {
                $limits[] = Limit::perMinute(10)->by('email:' . $email);
            }

            return $limits;
        });

        RateLimiter::for('api-auth-session', function (Request $request) {
            $doctorId = (string) ($request->user()?->doctor_id ?: $request->ip());

            return Limit::perMinute(60)->by($doctorId);
        });

        RateLimiter::for('api-register', function (Request $request) {
            return Limit::perMinute(10)->by((string) $request->ip());
        });

        RateLimiter::for('api-google', function (Request $request) {
            return Limit::perMinute(10)->by((string) $request->ip());
        });

        RateLimiter::for('api-forgot-password', function (Request $request): array {
            $rawEmail = $request->input('email');
            $email = is_string($rawEmail) ? strtolower(trim($rawEmail)) : '';
            $ip = (string) $request->ip();

            $limits = [
                Limit::perMinute(3)->by('fp:' . $ip . '|' . $email),
                Limit::perMinute(10)->by('fp-ip:' . $ip),
            ];

            if ($email !== '') {
                $limits[] = Limit::perMinute(3)->by('fp-email:' . $email);
            }

            return $limits;
        });

        RateLimiter::for('api-reset-password', function (Request $request): array {
            $rawEmail = $request->input('email');
            $email = is_string($rawEmail) ? strtolower(trim($rawEmail)) : '';
            $ip = (string) $request->ip();

            $limits = [
                Limit::perMinute(5)->by('rp:' . $ip . '|' . $email),
                Limit::perMinute(15)->by('rp-ip:' . $ip),
            ];

            if ($email !== '') {
                $limits[] = Limit::perMinute(5)->by('rp-email:' . $email);
            }

            return $limits;
        });

        RateLimiter::for('api-profile', function (Request $request) {
            $doctorId = (string) ($request->user()?->doctor_id ?: $request->ip());

            return Limit::perMinute(10)->by($doctorId);
        });

        RateLimiter::for('api-password-change', function (Request $request) {
            $doctorId = (string) ($request->user()?->doctor_id ?: $request->ip());

            return Limit::perMinute(5)->by($doctorId);
        });

        RateLimiter::for('api-patients-read', function (Request $request) {
            $doctorId = (string) ($request->user()?->doctor_id ?: $request->ip());
            return Limit::perMinute(120)->by($doctorId);
        });

        RateLimiter::for('api-admin-read', function (Request $request) {
            $doctorId = (string) ($request->user()?->doctor_id ?: $request->ip());
            return Limit::perMinute(120)->by($doctorId);
        });

        RateLimiter::for('api-admin-write', function (Request $request) {
            $doctorId = (string) ($request->user()?->doctor_id ?: $request->ip());
            return Limit::perMinute(30)->by($doctorId);
        });

        RateLimiter::for('api-updates-create', function (Request $request) {
            $doctorId = (string) ($request->user()?->doctor_id ?: $request->ip());
            return Limit::perMinute(30)->by($doctorId);
        });
    }
}
