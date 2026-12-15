<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('clinical_observations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $patientIdLength = (int) config('hospital.patient_id_max_length', 64);
            $doctorIdLength = (int) config('hospital.doctor_id_max_length', 64);

            $table->ulid('observation_id')->primary();
            $table->ulid('update_id');
            $table->string('patient_id', $patientIdLength);
            $table->string('doctor_id', $doctorIdLength);
            $table->string('type', 40);
            $table->decimal('value', 8, 2);
            $table->string('unit', 24);
            $table->dateTime('observed_at');
            $table->dateTime('created_at');

            $table->foreign('update_id')
                ->references('update_id')
                ->on('clinical_updates')
                ->restrictOnDelete();

            $table->foreign('patient_id')
                ->references('patient_id')
                ->on('patients')
                ->restrictOnDelete();

            $table->foreign('doctor_id')
                ->references('doctor_id')
                ->on('doctors')
                ->restrictOnDelete();

            $table->index('update_id');
            $table->index(['patient_id', 'observed_at']);
            $table->index('type');
        });

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_clinical_observations_before_update
                BEFORE UPDATE ON clinical_observations
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Clinical observations are immutable';
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_clinical_observations_before_delete
                BEFORE DELETE ON clinical_observations
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Clinical observations are immutable';
                END;
            SQL);
        } elseif ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_clinical_observations_before_update
                BEFORE UPDATE ON clinical_observations
                BEGIN
                    SELECT RAISE(ABORT, 'Clinical observations are immutable');
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_clinical_observations_before_delete
                BEFORE DELETE ON clinical_observations
                BEGIN
                    SELECT RAISE(ABORT, 'Clinical observations are immutable');
                END;
            SQL);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_clinical_observations_before_update;');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_clinical_observations_before_delete;');
        }

        Schema::dropIfExists('clinical_observations');
    }
};
