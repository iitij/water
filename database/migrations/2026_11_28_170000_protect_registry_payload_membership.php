<?php

use App\Services\RegistryPayloadMembershipProtection;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(RegistryPayloadMembershipProtection::class)->install();
    }

    public function down(): void
    {
        throw new \LogicException('Registry payload membership protection requires reviewed recovery.');
    }
};
