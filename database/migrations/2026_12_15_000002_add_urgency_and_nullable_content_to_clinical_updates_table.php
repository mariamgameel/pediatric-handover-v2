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
     * SAFETY BOUNDARY: Once observation-only updates (`content IS NULL`) exist in
     * `clinical_updates`, this migration CANNOT be reversed safely through `migrate:rollback`.
     * Never coerce NULL content to an empty string or delete clinical records to force a rollback;
     * apply a forward fix instead. This pre-check aborts BEFORE dropping any index or column so
     * urgency data and schema remain completely intact.
     */
    public function down(): void
    {
        $nullContentCount = DB::table('clinical_updates')->whereNull('content')->count();

        if ($nullContentCount > 0) {
            throw new RuntimeException(
                "Cannot safely roll back migration 2026_12_15_000002: {$nullContentCount} observation-only clinical update(s) have NULL content. "
                . 'Do not coerce NULL to empty strings, discard urgency data, or delete clinical records; apply a forward fix instead.'
            );
        }

        Schema::table('clinical_updates', function (Blueprint $table): void {
            $table->dropIndex('idx_clinical_updates_urgent_created');
            $table->dropIndex('idx_clinical_updates_patient_urgent_created');
            $table->dropColumn(['is_urgent', 'urgency_reason']);
            $table->text('content')->nullable(false)->change();
        });
    }
};
