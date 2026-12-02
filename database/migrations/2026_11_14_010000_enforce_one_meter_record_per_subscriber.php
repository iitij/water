<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Enforce physical one-meter uniqueness only when the existing database
 * already contains no duplicate or retired/deleted meter rows.
 *
 * This migration deliberately refuses destructive cleanup. Historical rows
 * are preserved and require an explicit owner decision; no meter or reading
 * is deleted, rewritten, or reactivated during deployment.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('meters', 'current_subscriber_id')) {
            throw new RuntimeException(
                'single_meter_current_guard_missing; no data was changed.'
            );
        }

        if (DB::table('meters')->whereNotNull('removed_at')->orWhereNotNull('deleted_at')->exists()) {
            throw new RuntimeException(
                'single_meter_physical_uniqueness_blocked:historical_rows_present; no data was changed.'
            );
        }

        $conflict = DB::table('meters')
            ->select('subscriber_id')
            ->groupBy('subscriber_id')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('subscriber_id')
            ->first();

        if ($conflict !== null) {
            throw new RuntimeException(
                'single_meter_physical_uniqueness_blocked:duplicate_physical_rows; no data was changed.'
            );
        }

        Schema::table('meters', function (Blueprint $table): void {
            $table->dropUnique('meters_one_current_per_subscriber');
            $table->dropColumn('current_subscriber_id');
        });
        Schema::table('meters', function (Blueprint $table): void {
            $table->unique('subscriber_id', 'meters_one_per_subscriber');
        });
    }

    public function down(): void
    {
        // Do not silently weaken the physical uniqueness guarantee. A verified
        // schema snapshot is required for rollback planning.
        throw new RuntimeException(
            'This one-meter uniqueness migration is intentionally irreversible. '
            .'Restore a verified database snapshot instead of rollback.'
        );
    }
};
