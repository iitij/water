<?php

use App\Services\FinancialCarryTermsProtection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_carry_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('financial_periods')->restrictOnDelete()->restrictOnUpdate();
            $table->string('source_key', 120);
            $table->unsignedBigInteger('amount_minor');
            $table->char('proposal_hash', 64)->unique();
            $table->longText('proposal_json');
            $table->foreignId('responsible_user_id')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('proposed_by')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->date('proposed_on');
            $table->dateTime('recorded_at_utc');
            $table->unique(['period_id', 'source_key'], 'fin_carry_period_source_unique');
        });
        Schema::create('financial_carry_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('financial_periods')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('proposal_id')->unique()->constrained('financial_carry_terms')->restrictOnDelete()->restrictOnUpdate();
            $table->char('proposal_hash', 64);
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->date('approved_on');
            $table->dateTime('recorded_at_utc');
        });
        app(FinancialCarryTermsProtection::class)->install();
    }

    public function down(): void
    {
        throw new \LogicException('Financial carry terms require reviewed recovery.');
    }
};
