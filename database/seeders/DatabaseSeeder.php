<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (app()->environment(['local', 'testing'])) {
            $this->call([
                AdminSeeder::class,
                PatientSeeder::class,
                DevDataSeeder::class,
            ]);

            return;
        }

        // In production/staging, never seed dev/sample data or default admins.
        // Create the first admin interactively with `php artisan admin:create`.
        $this->call([
            PatientSeeder::class,
        ]);
    }
}
