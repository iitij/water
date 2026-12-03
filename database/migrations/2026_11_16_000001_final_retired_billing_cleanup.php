<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Compatibility marker for the retired tanker/service-request feature.
 *
 * The application no longer exposes this feature, but existing tables,
 * columns, settings, templates, permissions, and migration-ledger rows are
 * retained untouched. Deployment must not delete or rewrite historical data.
 * Fresh installations do not create the retired schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Intentionally no-op: preserve every existing row and schema object.
    }

    public function down(): void
    {
        // Intentionally no-op: this compatibility marker changes no schema.
    }
};
