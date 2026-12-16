<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('doctor_shifts', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $doctorIdLength = (int) config('hospital.doctor_id_max_length', 64);

            $table->ulid('id')->primary();
            $table->string('doctor_id', $doctorIdLength);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('type', 16);
            $table->text('notes')->nullable();
            $table->ulid('series_id')->nullable();
            $table->string('created_by', $doctorIdLength);
            $table->timestamps();

            $table->index(['doctor_id', 'starts_at', 'ends_at'], 'doctor_shifts_doctor_window_idx');
            $table->index(['starts_at', 'ends_at'], 'doctor_shifts_window_idx');
            $table->index('series_id', 'doctor_shifts_series_idx');

            $table->foreign('doctor_id')
                ->references('doctor_id')
                ->on('doctors')
                ->restrictOnDelete();

            $table->foreign('created_by')
                ->references('doctor_id')
                ->on('doctors')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('doctor_shifts');
    }
};
