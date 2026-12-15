<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * Note on legacy backfill:
     * Existing patients receive `status = 'admitted'` and `admitted_at = created_at`
     * as an approximate proxy date (NOT a verified clinical admission timestamp).
     */
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table): void {
            $table->string('status', 20)->default('admitted')->after('gender');
            $table->dateTime('admitted_at')->nullable()->after('status');
            $table->dateTime('status_changed_at')->nullable()->after('admitted_at');
            $table->string('transfer_destination', 255)->nullable()->after('status_changed_at');
            $table->string('status_note', 500)->nullable()->after('transfer_destination');

            $table->index('status');
        });

        // Approximate proxy backfill for pre-existing patient records
        DB::table('patients')
            ->whereNull('admitted_at')
            ->update([
                'status' => 'admitted',
                'admitted_at' => DB::raw('created_at'),
            ]);

        Schema::create('patient_status_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $patientIdLength = (int) config('hospital.patient_id_max_length', 64);
            $doctorIdLength = (int) config('hospital.doctor_id_max_length', 64);

            $table->ulid('event_id')->primary();
            $table->string('patient_id', $patientIdLength);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->dateTime('effective_at');
            $table->string('destination', 255)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('changed_by_doctor_id', $doctorIdLength);
            $table->dateTime('created_at');

            $table->foreign('patient_id')
                ->references('patient_id')
                ->on('patients')
                ->restrictOnDelete();

            $table->foreign('changed_by_doctor_id')
                ->references('doctor_id')
                ->on('doctors')
                ->restrictOnDelete();

            $table->index(['patient_id', 'effective_at']);
            $table->index(['patient_id', 'created_at']);
            $table->index('changed_by_doctor_id');
        });

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_patient_status_events_before_update
                BEFORE UPDATE ON patient_status_events
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Patient status events are immutable';
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_patient_status_events_before_delete
                BEFORE DELETE ON patient_status_events
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Patient status events are immutable';
                END;
            SQL);
        } elseif ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_patient_status_events_before_update
                BEFORE UPDATE ON patient_status_events
                BEGIN
                    SELECT RAISE(ABORT, 'Patient status events are immutable');
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_patient_status_events_before_delete
                BEFORE DELETE ON patient_status_events
                BEGIN
                    SELECT RAISE(ABORT, 'Patient status events are immutable');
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
            DB::unprepared('DROP TRIGGER IF EXISTS trg_patient_status_events_before_update;');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_patient_status_events_before_delete;');
        }

        Schema::dropIfExists('patient_status_events');

        Schema::table('patients', function (Blueprint $table): void {
            $table->dropIndex(['status']);
            $table->dropColumn([
                'status',
                'admitted_at',
                'status_changed_at',
                'transfer_destination',
                'status_note',
            ]);
        });
    }
};
