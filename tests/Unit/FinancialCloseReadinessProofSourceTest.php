<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\FinancialCloseEvidenceDiagnostic;
use App\Services\FinancialCloseReadinessProofSource;
use DomainException;
use Tests\TestCase;

final class FinancialCloseReadinessProofSourceTest extends TestCase
{
    private function proof(): FinancialCloseReadinessProofSource
    {
        config(['financial_candidate.allow_synthetic_close_certification' => false]);

        return new FinancialCloseReadinessProofSource(app(FinancialCloseEvidenceDiagnostic::class));
    }

    private function certifiedInventory(): array
    {
        return [
            'raw_sql_exclusivity_verified' => true,
            'exclusive_entrypoints_verified' => true,
            'complete_writer_coverage_verified' => true,
            // These two proofs are deliberately absent before the challenge.
            'runtime_privileges_verified' => false,
            'closure_authorized' => false,
            'operation_write_surface' => [
                'observed' => true,
                'unclassified' => [],
                'financial_direct_rights' => 0,
            ],
            'writers' => [['family' => 'cash_receipt', 'exclusive_entrypoints_verified' => true]],
            'direct_writers' => [['family' => 'held_cash_payout', 'exclusive_entrypoints_verified' => true]],
            'known_operational_gaps' => [
                'held_cash_release' => ['status' => 'accepted'],
                'signed_cash_refund' => ['status' => 'accepted'],
            ],
        ];
    }

    private function assertRejected(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected incomplete writer certification to be rejected.');
        } catch (DomainException $error) {
            $this->assertSame('close_readiness_unverified:writer_exclusivity_unverified', $error->getMessage());
        }
    }

    public function test_inventory_can_be_certified_before_runtime_challenge_is_consumed(): void
    {
        $coverage = $this->certifiedInventory();

        $this->proof()->assertWriterCoverageInventoryCertified($coverage);
    }

    public function test_inventory_gate_rejects_missing_sql_entrypoint_or_complete_writer_proof(): void
    {
        foreach (['raw_sql_exclusivity_verified', 'exclusive_entrypoints_verified',
            'complete_writer_coverage_verified'] as $flag) {
            $coverage = $this->certifiedInventory();
            $coverage[$flag] = false;

            $this->assertRejected(fn () => $this->proof()->assertWriterCoverageInventoryCertified($coverage));
        }

        $coverage = $this->certifiedInventory();
        $coverage['operation_write_surface']['unclassified'] = [['table' => 'unknown_financial_table']];
        $this->assertRejected(fn () => $this->proof()->assertWriterCoverageInventoryCertified($coverage));

        $coverage = $this->certifiedInventory();
        $coverage['direct_writers'][0]['exclusive_entrypoints_verified'] = false;
        $this->assertRejected(fn () => $this->proof()->assertWriterCoverageInventoryCertified($coverage));

        $coverage = $this->certifiedInventory();
        $coverage['known_operational_gaps']['signed_cash_refund']['status'] = 'target_restricted_execution_unverified';
        $this->assertRejected(fn () => $this->proof()->assertWriterCoverageInventoryCertified($coverage));
    }

    public function test_final_gate_rejects_missing_runtime_privilege_attestation(): void
    {
        $coverage = $this->certifiedInventory();
        $coverage['closure_authorized'] = true;

        $this->assertRejected(fn () => $this->proof()->assertWriterCoverageCertified($coverage));
    }

    public function test_final_gate_rejects_missing_period_close_authorization(): void
    {
        $coverage = $this->certifiedInventory();
        $coverage['runtime_privileges_verified'] = true;

        $this->assertRejected(fn () => $this->proof()->assertWriterCoverageCertified($coverage));
    }

    public function test_final_gate_accepts_only_complete_inventory_privilege_and_close_proofs(): void
    {
        $coverage = $this->certifiedInventory();
        $coverage['runtime_privileges_verified'] = true;
        $coverage['closure_authorized'] = true;

        $this->proof()->assertWriterCoverageCertified($coverage);

        $this->assertTrue($coverage['raw_sql_exclusivity_verified']);
        $this->assertTrue($coverage['exclusive_entrypoints_verified']);
        $this->assertTrue($coverage['complete_writer_coverage_verified']);
    }
}
