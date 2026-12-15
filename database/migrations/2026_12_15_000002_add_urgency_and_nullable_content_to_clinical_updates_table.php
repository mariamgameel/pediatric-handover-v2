<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * Makes `clinical_updates.content` nullable so observation-only updates can be
     * stored truthfully without fabricating placeholder clinical text, and adds
     * explicit urgency marker columns protected by the table's existing immutability triggers.
     */
    public function up(): void
    {
        Schema::table('clinical_updates', function (Blueprint $table): void {
            $table->text('content')->nullable()->change();
            $table->boolean('is_urgent')->default(false)->after('corrects_update_id');
            $table->string('urgency_reason', 500)->nullable()->after('is_urgent');

            $table->index(['is_urgent', 'created_at'], 'idx_clinical_updates_urgent_created');
            $table->index(['patient_id', 'is_urgent', 'created_at'], 'idx_clinical_updates_patient_urgent_created');
        });
    }

    /**
     * Reverse the migrations.
     *
     * Rollback note: reverting `content` to NOT NULL requires that no observation-only
     * rows with NULL content exist in `clinical_updates`.
     */
    public function down(): void
    {
        Schema::table('clinical_updates', function (Blueprint $table): void {
            $table->dropIndex('idx_clinical_updates_urgent_created');
            $table->dropIndex('idx_clinical_updates_patient_urgent_created');
            $table->dropColumn(['is_urgent', 'urgency_reason']);
            $table->text('content')->nullable(false)->change();
        });
    }
};
