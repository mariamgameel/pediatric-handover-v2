<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\AuditLogController as AdminAuditLogController;
use App\Http\Controllers\Api\V1\Admin\DoctorController as AdminDoctorController;
use App\Http\Controllers\Api\V1\Admin\PatientController as AdminPatientController;
use App\Http\Controllers\Api\V1\Admin\ShiftController as AdminShiftController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ClinicalUpdateController;
use App\Http\Controllers\Api\V1\DeviceTokenController;
use App\Http\Controllers\Api\V1\DoctorDirectoryController;
use App\Http\Controllers\Api\V1\PatientController;
use App\Http\Controllers\Api\V1\ProfileController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes - Version 1
|--------------------------------------------------------------------------
*/
Route::prefix('v1')->group(function (): void {
    // Public authentication routes
    Route::prefix('auth')->group(function (): void {
        Route::post('register', [AuthController::class, 'register'])
            ->middleware('throttle:api-register')
            ->name('api.v1.auth.register');

        Route::post('login', [AuthController::class, 'login'])
            ->middleware('throttle:api-login')
            ->name('api.v1.auth.login');

        Route::post('google', [AuthController::class, 'google'])
            ->middleware('throttle:api-google')
            ->name('api.v1.auth.google');

        Route::post('forgot-password', [AuthController::class, 'forgotPassword'])
            ->middleware('throttle:api-forgot-password')
            ->name('api.v1.auth.forgot-password');

        Route::post('reset-password', [AuthController::class, 'resetPassword'])
            ->middleware('throttle:api-reset-password')
            ->name('api.v1.auth.reset-password');
    });

    // Protected routes
    Route::middleware(['auth:sanctum', 'doctor.active'])->group(function (): void {
        Route::prefix('auth')->middleware('throttle:api-auth-session')->group(function (): void {
            Route::post('logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
            Route::post('logout-all', [AuthController::class, 'logoutAll'])->name('api.v1.auth.logout-all');
            Route::get('me', [AuthController::class, 'me'])->name('api.v1.auth.me');
        });

        Route::patch('profile', [ProfileController::class, 'update'])
            ->middleware('throttle:api-profile')
            ->name('api.v1.profile.update');

        Route::post('profile/link-google', [ProfileController::class, 'linkGoogle'])
            ->middleware('throttle:api-profile')
            ->name('api.v1.profile.link-google');

        Route::put('profile/password', [ProfileController::class, 'changePassword'])
            ->middleware('throttle:api-password-change')
            ->name('api.v1.profile.password.update');

        // Push notification device tokens (Android, iOS, Web FCM tokens)
        Route::prefix('devices')->middleware('throttle:api-profile')->group(function (): void {
            Route::get('tokens', [DeviceTokenController::class, 'index'])
                ->name('api.v1.devices.tokens.index');
            Route::post('tokens', [DeviceTokenController::class, 'store'])
                ->name('api.v1.devices.tokens.store');
            Route::delete('tokens', [DeviceTokenController::class, 'destroy'])
                ->name('api.v1.devices.tokens.destroy');
        });

        $patientIdPattern = trim(trim((string) config('hospital.patient_id_pattern', '/^[A-Za-z0-9\-_]+$/'), '/'), '^$');
        $doctorIdPattern = trim(trim((string) config('hospital.doctor_id_pattern', '/^[A-Za-z0-9\-_]+$/'), '/'), '^$');

        // Patients read routes
        Route::middleware('throttle:api-patients-read')->group(function () use ($patientIdPattern): void {
            Route::get('patients', [PatientController::class, 'index'])
                ->name('api.v1.patients.index');
            Route::get('patients/{patient_id}', [PatientController::class, 'show'])
                ->where('patient_id', $patientIdPattern)
                ->name('api.v1.patients.show');
            Route::get('patients/{patient_id}/status-history', [PatientController::class, 'statusHistory'])
                ->where('patient_id', $patientIdPattern)
                ->name('api.v1.patients.status-history');
            Route::get('patients/{patient_id}/clinical-profile-history', [PatientController::class, 'clinicalProfileHistory'])
                ->where('patient_id', $patientIdPattern)
                ->name('api.v1.patients.clinical-profile-history');
        });

        // Patient creation (any active approved doctor or admin)
        Route::post('patients', [PatientController::class, 'store'])
            ->middleware('throttle:api-updates-create')
            ->name('api.v1.patients.store');

        // Patient clinical profile edits (any active approved doctor or admin; demographics remain admin-only)
        Route::patch('patients/{patient_id}/clinical-profile', [PatientController::class, 'updateClinicalProfile'])
            ->where('patient_id', $patientIdPattern)
            ->middleware('throttle:api-updates-create')
            ->name('api.v1.patients.clinical-profile.update');

        // Patient admission status transitions (any active doctor or admin)
        Route::post('patients/{patient_id}/status', [PatientController::class, 'changeStatus'])
            ->where('patient_id', $patientIdPattern)
            ->middleware('throttle:api-updates-create')
            ->name('api.v1.patients.status.store');

        Route::get('doctors/directory', [DoctorDirectoryController::class, 'index'])
            ->middleware('throttle:api-patients-read')
            ->name('api.v1.doctors.directory');

        $ulidPattern = '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}';

        // Clinical Updates routes
        Route::post('patients/{patient_id}/updates', [ClinicalUpdateController::class, 'store'])
            ->where('patient_id', $patientIdPattern)
            ->middleware('throttle:api-updates-create')
            ->name('api.v1.patients.updates.store');

        Route::get('patients/{patient_id}/updates', [ClinicalUpdateController::class, 'index'])
            ->where('patient_id', $patientIdPattern)
            ->middleware('throttle:api-patients-read')
            ->name('api.v1.patients.updates.index');

        Route::get('updates/recent', [ClinicalUpdateController::class, 'recent'])
            ->middleware('throttle:api-patients-read')
            ->name('api.v1.updates.recent');

        Route::get('updates/{update_id}', [ClinicalUpdateController::class, 'show'])
            ->where('update_id', $ulidPattern)
            ->middleware('throttle:api-patients-read')
            ->name('api.v1.updates.show');

        // Admin routes
        Route::middleware('admin')->prefix('admin')->group(function () use ($patientIdPattern, $doctorIdPattern, $ulidPattern): void {
            // Patient write routes
            Route::middleware('throttle:api-admin-write')->group(function () use ($patientIdPattern): void {
                Route::post('patients', [AdminPatientController::class, 'store'])
                    ->name('api.v1.admin.patients.store');
                Route::put('patients/{patient_id}', [AdminPatientController::class, 'update'])
                    ->where('patient_id', $patientIdPattern)
                    ->name('api.v1.admin.patients.update');
                Route::delete('patients/{patient_id}', [AdminPatientController::class, 'destroy'])
                    ->where('patient_id', $patientIdPattern)
                    ->name('api.v1.admin.patients.destroy');
            });

            // Doctor read routes
            Route::middleware('throttle:api-admin-read')->group(function () use ($doctorIdPattern): void {
                Route::get('doctors', [AdminDoctorController::class, 'index'])
                    ->name('api.v1.admin.doctors.index');
                Route::get('doctors/{doctor_id}', [AdminDoctorController::class, 'show'])
                    ->where('doctor_id', $doctorIdPattern)
                    ->name('api.v1.admin.doctors.show');
            });

            // Doctor write routes
            Route::middleware('throttle:api-admin-write')->group(function () use ($doctorIdPattern): void {
                Route::delete('doctors/{doctor_id}', [AdminDoctorController::class, 'destroy'])
                    ->where('doctor_id', $doctorIdPattern)
                    ->name('api.v1.admin.doctors.destroy');
                Route::post('doctors/{doctor_id}/restore', [AdminDoctorController::class, 'restore'])
                    ->where('doctor_id', $doctorIdPattern)
                    ->name('api.v1.admin.doctors.restore');
                Route::post('doctors/{doctor_id}/approve', [AdminDoctorController::class, 'approve'])
                    ->where('doctor_id', $doctorIdPattern)
                    ->name('api.v1.admin.doctors.approve');
            });

            // Audit log review & CSV export (Admin only)
            Route::get('audit-logs', [AdminAuditLogController::class, 'index'])
                ->middleware('throttle:api-admin-read')
                ->name('api.v1.admin.audit-logs.index');
            Route::get('audit-logs/export', [AdminAuditLogController::class, 'export'])
                ->middleware('throttle:api-admin-write')
                ->name('api.v1.admin.audit-logs.export');

            // Doctor shift calendar (Admin only)
            Route::middleware('throttle:api-admin-read')->group(function (): void {
                Route::get('shifts', [AdminShiftController::class, 'index'])
                    ->name('api.v1.admin.shifts.index');
                Route::get('shifts/on-now', [AdminShiftController::class, 'onNow'])
                    ->name('api.v1.admin.shifts.on-now');
                Route::get('shifts/reports/monthly', [AdminShiftController::class, 'monthlyReport'])
                    ->name('api.v1.admin.shifts.reports.monthly');
            });

            Route::middleware('throttle:api-admin-write')->group(function () use ($ulidPattern): void {
                Route::get('shifts/reports/monthly/export', [AdminShiftController::class, 'exportMonthlyReport'])
                    ->name('api.v1.admin.shifts.reports.monthly.export');
                Route::post('shifts', [AdminShiftController::class, 'store'])
                    ->name('api.v1.admin.shifts.store');
                Route::post('shifts/repeat', [AdminShiftController::class, 'repeat'])
                    ->name('api.v1.admin.shifts.repeat');
                Route::post('shifts/copy-week', [AdminShiftController::class, 'copyWeek'])
                    ->name('api.v1.admin.shifts.copy-week');
                Route::post('shifts/swap', [AdminShiftController::class, 'swap'])
                    ->name('api.v1.admin.shifts.swap');
                Route::patch('shifts/{shift_id}', [AdminShiftController::class, 'update'])
                    ->where('shift_id', $ulidPattern)
                    ->name('api.v1.admin.shifts.update');
                Route::delete('shifts/{shift_id}', [AdminShiftController::class, 'destroy'])
                    ->where('shift_id', $ulidPattern)
                    ->name('api.v1.admin.shifts.destroy');
            });
        });
    });
});
