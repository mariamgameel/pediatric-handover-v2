<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::command('sanctum:prune-expired --hours=24')->daily();

Schedule::call(function (): void {
    $table = (string) config('auth.passwords.doctors.table', 'doctor_password_reset_tokens');
    DB::table($table)->where('expires_at', '<', now())->delete();
})->daily()->name('prune-expired-password-reset-codes');
