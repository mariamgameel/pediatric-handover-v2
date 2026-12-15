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
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $doctorIdLength = (int) config('hospital.doctor_id_max_length', 64);

            $table->ulid('audit_id')->primary();
            $table->string('event', 80);
            $table->string('actor_doctor_id', $doctorIdLength)->nullable();
            $table->string('target_type', 40)->nullable();
            $table->string('target_id', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->dateTime('created_at');

            $table->index('event');
            $table->index('actor_doctor_id');
            $table->index('target_type');
            $table->index('target_id');
            $table->index(['target_type', 'target_id']);
            $table->index('created_at');
        });

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_audit_logs_before_update
                BEFORE UPDATE ON audit_logs
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Audit logs are immutable';
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_audit_logs_before_delete
                BEFORE DELETE ON audit_logs
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Audit logs are immutable';
                END;
            SQL);
        } elseif ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_audit_logs_before_update
                BEFORE UPDATE ON audit_logs
                BEGIN
                    SELECT RAISE(ABORT, 'Audit logs are immutable');
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_audit_logs_before_delete
                BEFORE DELETE ON audit_logs
                BEGIN
                    SELECT RAISE(ABORT, 'Audit logs are immutable');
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
            DB::unprepared('DROP TRIGGER IF EXISTS trg_audit_logs_before_update;');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_audit_logs_before_delete;');
        }

        Schema::dropIfExists('audit_logs');
    }
};
