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
        Schema::table('doctors', function (Blueprint $table): void {
            $table->dateTime('approved_at')->nullable()->index()->after('last_login_at');
        });

        DB::table('doctors')
            ->whereNull('approved_at')
            ->update([
                'approved_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)'),
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('doctors', function (Blueprint $table): void {
            $table->dropIndex(['approved_at']);
            $table->dropColumn('approved_at');
        });
    }
};
