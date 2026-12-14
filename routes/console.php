<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('sanctum:prune-expired --hours=24')->daily();

Schedule::call(function (): void {
    $table = (string) config('auth.passwords.doctors.table', 'doctor_password_reset_tokens');
    DB::table($table)->where('expires_at', '<', now())->delete();
})->daily()->name('prune-expired-password-reset-codes');
