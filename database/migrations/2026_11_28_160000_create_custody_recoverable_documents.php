<?php

use App\Services\CustodyRecoverableProtection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custody_recoverable_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('financial_periods')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('cash_session_id')->unique()->constrained()->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('count_approval_id')->constrained('audit_events')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('collector_id')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('proposed_by')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->unsignedBigInteger('amount_minor');
            $table->char('proposal_hash', 64)->unique();
            $table->longText('proposal_json');
            $table->date('proposed_on');
            $table->dateTime('recorded_at_utc');
        });
        Schema::create('custody_recoverable_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('financial_periods')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('proposal_id')->unique()->constrained('custody_recoverable_proposals')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->char('proposal_hash', 64);
            $table->date('approved_on');
            $table->dateTime('recorded_at_utc');
        });
        app(CustodyRecoverableProtection::class)->install();
    }

    public function down(): void
    {
        throw new \LogicException('Recoverable evidence requires reviewed recovery.');
    }
};
