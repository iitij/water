<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class LegacyMeterMigrationSafetyTest extends TestCase
{
    private string $originalDefault;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalDefault = DB::getDefaultConnection();
        config(['database.connections.migration_safety' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::purge('migration_safety');
        DB::setDefaultConnection('migration_safety');

        Schema::create('meters', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('subscriber_id');
            $table->timestamp('removed_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->originalDefault);
        DB::purge('migration_safety');
        parent::tearDown();
    }

    private function apply(string $migration): void
    {
        $instance = require database_path('migrations/'.$migration.'.php');
        $instance->up();
    }

    public function test_duplicate_current_meters_block_first_migration_without_deleting_rows(): void
    {
        DB::table('meters')->insert([
            ['id' => 1, 'subscriber_id' => 10, 'removed_at' => null, 'deleted_at' => null],
            ['id' => 2, 'subscriber_id' => 10, 'removed_at' => null, 'deleted_at' => null],
        ]);

        try {
            $this->apply('2026_11_12_230000_enforce_one_current_meter_per_subscriber');
            $this->fail('Duplicate current meters must block migration before any schema or data change.');
        } catch (RuntimeException $error) {
            $this->assertSame(
                'single_current_meter_migration_blocked:duplicate_current_rows; no data was changed.',
                $error->getMessage()
            );
        }

        $this->assertSame([1, 2], DB::table('meters')->orderBy('id')->pluck('id')->all());
        $this->assertSame(2, DB::table('meters')->count());
        $this->assertFalse(Schema::hasColumn('meters', 'current_subscriber_id'));
    }

    public function test_historical_meter_blocks_second_migration_without_deleting_or_reactivating_rows(): void
    {
        DB::table('meters')->insert([
            ['id' => 1, 'subscriber_id' => 20, 'removed_at' => null, 'deleted_at' => null],
            ['id' => 2, 'subscriber_id' => 20, 'removed_at' => '2026-10-01 00:00:00', 'deleted_at' => null],
        ]);

        $this->apply('2026_11_12_230000_enforce_one_current_meter_per_subscriber');

        try {
            $this->apply('2026_11_14_010000_enforce_one_meter_record_per_subscriber');
            $this->fail('Historical meter rows must block physical uniqueness migration without cleanup.');
        } catch (RuntimeException $error) {
            $this->assertSame(
                'single_meter_physical_uniqueness_blocked:historical_rows_present; no data was changed.',
                $error->getMessage()
            );
        }

        $rows = DB::table('meters')->orderBy('id')->get(['id', 'subscriber_id', 'removed_at', 'deleted_at']);
        $this->assertCount(2, $rows);
        $this->assertNull($rows[0]->removed_at);
        $this->assertSame('2026-10-01 00:00:00', $rows[1]->removed_at);
        $this->assertNull($rows[1]->deleted_at);
        $this->assertTrue(Schema::hasColumn('meters', 'current_subscriber_id'));
    }

    public function test_clean_single_meter_schema_migrates_and_keeps_database_uniqueness(): void
    {
        DB::table('meters')->insert([
            'id' => 1, 'subscriber_id' => 30, 'removed_at' => null, 'deleted_at' => null,
        ]);

        $this->apply('2026_11_12_230000_enforce_one_current_meter_per_subscriber');
        $this->apply('2026_11_14_010000_enforce_one_meter_record_per_subscriber');

        $this->assertSame(1, DB::table('meters')->count());
        $this->assertFalse(Schema::hasColumn('meters', 'current_subscriber_id'));

        try {
            DB::table('meters')->insert([
                'id' => 2, 'subscriber_id' => 30, 'removed_at' => null, 'deleted_at' => null,
            ]);
            $this->fail('The final physical uniqueness index must reject a second meter.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('meters')->count());
        }
    }
}
