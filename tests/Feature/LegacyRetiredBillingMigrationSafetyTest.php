<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class LegacyRetiredBillingMigrationSafetyTest extends TestCase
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

        Schema::create('invoices', function (Blueprint $table): void {
            $table->id();
            $table->decimal('tanker_charges', 12, 2)->default(0);
            $table->string('invoice_type')->nullable();
            $table->decimal('subscription_installment', 12, 2)->default(0);
        });
        Schema::create('invoice_items', function (Blueprint $table): void {
            $table->id();
            $table->string('type');
        });
        Schema::create('meters', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_name')->nullable();
            $table->string('tenant_phone')->nullable();
        });
        Schema::create('service_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('subject');
        });
        Schema::create('subscription_fees', function (Blueprint $table): void {
            $table->id();
            $table->decimal('amount', 12, 2);
        });
        Schema::create('subscribers', function (Blueprint $table): void {
            $table->id();
            $table->decimal('initial_subscription_fee', 12, 2)->default(0);
            $table->decimal('subscription_fee_paid', 12, 2)->default(0);
            $table->boolean('is_subscription_fee_fully_paid')->default(false);
        });
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('permission_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('permission_id');
        });
        Schema::create('migrations', function (Blueprint $table): void {
            $table->id();
            $table->string('migration');
            $table->unsignedInteger('batch')->default(1);
        });

        DB::table('invoices')->insert([
            'id' => 1, 'tanker_charges' => 125.50, 'invoice_type' => 'tanker',
            'subscription_installment' => 50.00,
        ]);
        DB::table('invoice_items')->insert([
            ['id' => 1, 'type' => 'tanker'],
            ['id' => 2, 'type' => 'subscription'],
        ]);
        DB::table('meters')->insert([
            'id' => 1, 'tenant_name' => 'legacy tenant', 'tenant_phone' => 'legacy phone',
        ]);
        DB::table('service_requests')->insert(['id' => 1, 'subject' => 'legacy request']);
        DB::table('subscription_fees')->insert(['id' => 1, 'amount' => 50.00]);
        DB::table('subscribers')->insert([
            'id' => 1, 'initial_subscription_fee' => 50.00,
            'subscription_fee_paid' => 10.00, 'is_subscription_fee_fully_paid' => false,
        ]);
        DB::table('settings')->insert([
            ['id' => 1, 'key' => 'inv_show_tanker', 'value' => '1'],
            ['id' => 2, 'key' => 'whatsapp_subscription_message', 'value' => 'subscription_fee legacy'],
        ]);
        DB::table('permissions')->insert([
            ['id' => 1, 'name' => 'viewTanker'],
            ['id' => 2, 'name' => 'viewSubscriptionFee'],
        ]);
        DB::table('role_has_permissions')->insert(['id' => 1, 'permission_id' => 1]);
        DB::table('model_has_permissions')->insert(['id' => 1, 'permission_id' => 2]);
        DB::table('migrations')->insert([
            ['id' => 1, 'migration' => '2024_01_01_000005_create_service_requests_table', 'batch' => 1],
            ['id' => 2, 'migration' => '2024_01_01_000006_create_subscription_fees_table', 'batch' => 1],
        ]);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->originalDefault);
        DB::purge('migration_safety');
        parent::tearDown();
    }

    public function test_retired_billing_migrations_preserve_legacy_schema_rows_settings_permissions_and_ledger(): void
    {
        $first = require database_path('migrations/2026_11_16_000001_final_retired_billing_cleanup.php');
        $second = require database_path('migrations/2026_11_16_010000_final_subscription_fee_cleanup.php');

        $first->up();
        $second->up();

        foreach (['invoices', 'invoice_items', 'meters', 'service_requests', 'subscription_fees', 'subscribers', 'settings', 'permissions', 'role_has_permissions', 'model_has_permissions', 'migrations'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Legacy table {$table} must remain present.");
        }

        $this->assertTrue(Schema::hasColumn('invoices', 'tanker_charges'));
        $this->assertTrue(Schema::hasColumn('invoices', 'subscription_installment'));
        $this->assertTrue(Schema::hasColumn('meters', 'tenant_name'));
        $this->assertTrue(Schema::hasColumn('meters', 'tenant_phone'));
        $this->assertTrue(Schema::hasColumn('subscribers', 'initial_subscription_fee'));
        $this->assertTrue(Schema::hasColumn('subscribers', 'subscription_fee_paid'));
        $this->assertTrue(Schema::hasColumn('subscribers', 'is_subscription_fee_fully_paid'));

        $this->assertEquals(125.50, (float) DB::table('invoices')->value('tanker_charges'));
        $this->assertSame('tanker', DB::table('invoices')->value('invoice_type'));
        $this->assertEquals(50.00, (float) DB::table('invoices')->value('subscription_installment'));
        $this->assertSame(2, DB::table('invoice_items')->count());
        $this->assertSame('legacy tenant', DB::table('meters')->value('tenant_name'));
        $this->assertSame('legacy phone', DB::table('meters')->value('tenant_phone'));
        $this->assertSame('legacy request', DB::table('service_requests')->value('subject'));
        $this->assertEquals(50.00, (float) DB::table('subscription_fees')->value('amount'));
        $this->assertEquals(50.00, (float) DB::table('subscribers')->value('initial_subscription_fee'));
        $this->assertEquals(10.00, (float) DB::table('subscribers')->value('subscription_fee_paid'));
        $this->assertSame('1', DB::table('settings')->where('key', 'inv_show_tanker')->value('value'));
        $this->assertSame('subscription_fee legacy', DB::table('settings')->where('key', 'whatsapp_subscription_message')->value('value'));
        $this->assertSame(2, DB::table('permissions')->count());
        $this->assertSame(1, DB::table('role_has_permissions')->count());
        $this->assertSame(1, DB::table('model_has_permissions')->count());
        $this->assertSame([
            '2024_01_01_000005_create_service_requests_table',
            '2024_01_01_000006_create_subscription_fees_table',
        ], DB::table('migrations')->orderBy('id')->pluck('migration')->all());
    }
}
