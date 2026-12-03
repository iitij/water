<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Compatibility marker for the retired subscription-fee feature.
 *
 * Existing fee records, invoice fields, subscriber fields, settings,
 * templates, permissions, and migration-ledger rows are retained untouched.
 * The application no longer exposes or uses the retired feature. Fresh
 * installations do not create its legacy schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Intentionally no-op: preserve all existing financial and audit data.
    }

    public function down(): void
    {
        // Intentionally no-op: this compatibility marker changes no schema.
    }
};
