<?php

use App\Services\RegistryOperationEnvelopeProtection;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(RegistryOperationEnvelopeProtection::class)->install();
    }

    public function down(): void
    {
        throw new \LogicException('Registry envelope protection requires reviewed recovery.');
    }
};
