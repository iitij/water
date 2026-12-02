<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A current meter has not been removed or soft-deleted.
     *
     * Deployment must never purge subscriber, meter, or reading rows. If
     * duplicate current meters exist, stop before changing the schema and
     * require an explicit owner decision outside this migration.
     */
    public function up(): void
    {
        $conflict = DB::table('meters')
            ->select('subscriber_id')
            ->whereNull('removed_at')
            ->whereNull('deleted_at')
            ->groupBy('subscriber_id')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('subscriber_id')
            ->first();

        if ($conflict !== null) {
            throw new RuntimeException(
                'single_current_meter_migration_blocked:duplicate_current_rows; no data was changed.'
            );
        }

        Schema::table('meters', function (Blueprint $table) {
            $table->unsignedBigInteger('current_subscriber_id')
                ->nullable()
                ->virtualAs(
                    'CASE WHEN removed_at IS NULL AND deleted_at IS NULL '
                    .'THEN subscriber_id ELSE NULL END'
                );
            $table->unique('current_subscriber_id', 'meters_one_current_per_subscriber');
        });
    }

    public function down(): void
    {
        Schema::table('meters', function (Blueprint $table) {
            $table->dropUnique('meters_one_current_per_subscriber');
            $table->dropColumn('current_subscriber_id');
        });
    }
};
