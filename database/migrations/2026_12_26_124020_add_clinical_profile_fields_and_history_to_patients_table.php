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
        $patientIdLength = (int) config('hospital.patient_id_max_length', 64);
        $doctorIdLength = (int) config('hospital.doctor_id_max_length', 64);

        Schema::table('patients', function (Blueprint $table) use ($doctorIdLength): void {
            $table->string('file_number', 64)->nullable()->unique()->after('patient_id');
            $table->string('bed_number', 64)->nullable()->after('file_number');
            $table->string('main_diagnosis', 500)->nullable()->after('status_note');
            $table->json('associated_diagnoses')->nullable()->after('main_diagnosis');
            $table->string('allergy_status', 20)->default('unknown')->after('associated_diagnoses');
            $table->json('allergies')->nullable()->after('allergy_status');
            $table->string('responsible_doctor_id', $doctorIdLength)->nullable()->after('allergies');

            $table->foreign('responsible_doctor_id')
                ->references('doctor_id')
                ->on('doctors')
                ->restrictOnDelete();

            $table->index('bed_number');
            $table->index('allergy_status');
            $table->index('responsible_doctor_id');
        });

        Schema::table('clinical_observations', function (Blueprint $table): void {
            $table->index(['patient_id', 'type', 'observed_at'], 'clinical_observations_patient_type_observed_idx');
        });

        Schema::create('patient_clinical_profile_events', function (Blueprint $table) use ($patientIdLength, $doctorIdLength): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->ulid('event_id')->primary();
            $table->string('patient_id', $patientIdLength);
            $table->string('changed_by_doctor_id', $doctorIdLength);
            $table->json('changed_fields');
            $table->json('old_values');
            $table->json('new_values');
            $table->dateTime('created_at');

            $table->foreign('patient_id')
                ->references('patient_id')
                ->on('patients')
                ->restrictOnDelete();

            $table->foreign('changed_by_doctor_id')
                ->references('doctor_id')
                ->on('doctors')
                ->restrictOnDelete();

            $table->index(['patient_id', 'created_at']);
            $table->index(['patient_id', 'event_id']);
            $table->index('changed_by_doctor_id');
        });

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_patient_clinical_profile_events_before_update
                BEFORE UPDATE ON patient_clinical_profile_events
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Patient clinical profile events are immutable';
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_patient_clinical_profile_events_before_delete
                BEFORE DELETE ON patient_clinical_profile_events
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Patient clinical profile events are immutable';
                END;
            SQL);
        } elseif ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_patient_clinical_profile_events_before_update
                BEFORE UPDATE ON patient_clinical_profile_events
                BEGIN
                    SELECT RAISE(ABORT, 'Patient clinical profile events are immutable');
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_patient_clinical_profile_events_before_delete
                BEFORE DELETE ON patient_clinical_profile_events
                BEGIN
                    SELECT RAISE(ABORT, 'Patient clinical profile events are immutable');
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
            DB::unprepared('DROP TRIGGER IF EXISTS trg_patient_clinical_profile_events_before_update;');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_patient_clinical_profile_events_before_delete;');
        }

        Schema::dropIfExists('patient_clinical_profile_events');

        Schema::table('clinical_observations', function (Blueprint $table): void {
            $table->dropIndex('clinical_observations_patient_type_observed_idx');
        });

        Schema::table('patients', function (Blueprint $table): void {
            $table->dropForeign(['responsible_doctor_id']);
            $table->dropUnique(['file_number']);
            $table->dropIndex(['bed_number']);
            $table->dropIndex(['allergy_status']);
            $table->dropIndex(['responsible_doctor_id']);
            $table->dropColumn([
                'file_number',
                'bed_number',
                'main_diagnosis',
                'associated_diagnoses',
                'allergy_status',
                'allergies',
                'responsible_doctor_id',
            ]);
        });
    }
};
