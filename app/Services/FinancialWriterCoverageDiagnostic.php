<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Inventory actual runtime switches and installed protection. An enabled
 * candidate switch is not proof of exclusive entry-point coverage, privilege
 * isolation or concurrency. Never certify that by configuration alone.
 */
final class FinancialWriterCoverageDiagnostic
{
    private const FLAGS = [
        'invoices' => 'invoice_and_reading_approval',
        'cash_receipts' => 'cash_receipt',
        'collection_evidence' => 'collection_claim_submission_and_rejection',
        'cash_session_lifecycle' => 'cash_session_open_close_decision',
        'void_api' => 'receipt_void',
        'subscriber_transfers' => 'subscriber_transfer',
        'treasury_opening_funding' => 'treasury_opening_and_funding',
        'treasury_transfers' => 'treasury_dispatch_and_receipt',
        'cash_handovers' => 'collector_handover',
        'refunds' => 'refund',
        'completed_cash_refund' => 'completed_cash_refund',
        'bank_fees' => 'bank_fee',
        'bank_evidence' => 'bank_statement_and_manual_matching',
        'cash_count_adjustments' => 'cash_count_adjustment',
        'late_cash_settlements' => 'late_cash_and_counted_cash',
        'noncash_settlements' => 'noncash_settlement',
        'active_held_release' => 'held_cash_release',
    ];

    // Directly gated families are independent of optional candidate flags.
    // Guard presence is a prerequisite, not exclusive entry-point proof.
    private const SHORTAGE_SOURCE_GUARDS = [
        'financial_approval_audit', 'session_transfer_destinations', 'ledger',
        'registry', 'registry_source_identity', 'custody_shortage_recovery_proposals', 'custody_shortage_recoveries',
        'custody_shortage_decisions', 'custody_shortage_period',
    ];

    private const DIRECT = [
        'held_cash_assignment' => ['held_documents', 'held_cash_destinations', 'held_registry_links'],
        'held_cash_payout_authorization' => ['held_documents', 'held_cash_destinations', 'held_registry_links'],
        'held_cash_payout_cancellation' => ['held_documents', 'held_cash_destinations', 'held_registry_links'],
        'held_cash_payout' => ['held_documents', 'held_cash_destinations', 'held_registry_links'],
        'held_cash_credit' => ['held_documents', 'held_cash_destinations', 'held_registry_links', 'ledger', 'allocation_history'],
        'custody_shortage_recovery_proposal' => self::SHORTAGE_SOURCE_GUARDS,
        'custody_shortage_recovery_approval' => [...self::SHORTAGE_SOURCE_GUARDS, 'source_period', 'dated_source_destinations'],
        'custody_shortage_loss_proposal_and_approval' => self::SHORTAGE_SOURCE_GUARDS,
        'transit_carry_terms_proposal_and_approval' => ['carry_terms_documents', 'registry', 'registry_source_identity', 'session_transfer_destinations'],
        'custody_carry_terms_proposal_and_approval' => ['carry_terms_documents', 'registry', 'registry_source_identity', 'session_transfer_destinations', 'financial_approval_audit'],
        'held_carry_terms_proposal_and_approval' => ['carry_terms_documents', 'held_documents', 'held_cash_destinations', 'held_registry_links'],
        'custody_recoverable_proposal_and_approval' => ['custody_recoverable_documents', 'custody_shortage_decisions',
            'custody_shortage_period', 'custody_shortage_recovery_proposals', 'custody_shortage_recoveries', 'registry', 'registry_source_identity'],
    ];

    public function inspect(): array
    {
        if (DB::transactionLevel() !== 1) throw new DomainException('writer_coverage_requires_locked_transaction');
        DB::table('financial_scopes')->where('scope_key', 'water')->lockForUpdate()->sole();
        $writers = [];
        foreach (self::FLAGS as $flag => $family) {
            $writers[] = ['family' => $family, 'flag' => $flag,
                'candidate_enabled' => config('financial_candidate.'.$flag) === true,
                'exclusive_entrypoints_verified' => false];
        }
        $guards = app(FinancialGuardInventory::class)->inspect();
        $direct = $this->directWriterInventory($guards);
        $connectionPrivileges = $this->inspectConnectionPrivileges();
        // Unbound connection grants remain visible for diagnostics, but cannot
        // establish isolation or readiness for the configured runtime identity.
        $grantReport = $connectionPrivileges['observed_role'] === 'runtime_unbound'
            ? ['accepted' => false, 'issues' => ['runtime_identity_missing']]
            : $connectionPrivileges['runtime'];
        $surface = $grantReport['direct_dml_surface'] ?? ['observed' => false, 'writes' => [], 'issues' => ['runtime_grants_unverifiable']];
        $operationSurface = FinancialPostingSurface::classify($surface);
        $exclusivityBlocker = match (true) {
            ! $operationSurface['observed'] => 'runtime_grants_unverifiable',
            $operationSurface['unclassified'] !== [] => 'runtime_write_rights_unclassified',
            $operationSurface['financial_direct_rights'] > 0 => 'posting_identity_retains_direct_dml',
            default => 'routine_and_entrypoint_exclusivity_unverified',
        };
        return ['writers' => $writers, 'direct_writers' => $direct, 'guards' => $guards,
            'operation_write_surface' => $operationSurface,
            'listed_direct_writer_guards_active' => ! in_array(false, array_column($direct, 'listed_guards_active'), true),
            'all_candidate_switches_enabled' => ! in_array(false, array_column($writers, 'candidate_enabled'), true),
            'listed_guards_active' => ! in_array(false, $guards, true),
            'connection_privileges' => $connectionPrivileges,
            'runtime_grant_allowlist_accepted' => $grantReport['accepted'],
            'runtime_grant_issues' => $grantReport['issues'],
            'runtime_close_control_write_isolated' => $grantReport['close_control_write_isolated'] ?? false,
            'runtime_close_control_issues' => $grantReport['close_control_issues'] ?? ['runtime_grants_unverifiable'],
            'runtime_review_document_write_isolated' => $grantReport['review_document_write_isolated'] ?? false,
            'runtime_review_document_issues' => $grantReport['review_document_issues'] ?? ['runtime_grants_unverifiable'],
            'runtime_authority_write_isolated' => ($grantReport['authority_write_isolated'] ?? false) === true,
            'runtime_authority_issues' => $grantReport['authority_issues'] ?? $grantReport['issues'] ?? ['runtime_grants_unverifiable'],
            'runtime_append_only_write_isolated' => ($grantReport['append_only_write_isolated'] ?? false) === true,
            'runtime_append_only_issues' => $grantReport['append_only_issues'] ?? ['runtime_grants_unverifiable'],
            'runtime_posting_manifest_accepted' => ($grantReport['posting_manifest_accepted'] ?? false) === true,
            'runtime_posting_manifest_issues' => $grantReport['posting_manifest_issues'] ?? ['runtime_manifest_unobserved'],
            'runtime_direct_dml_surface' => $surface,
            // Absence of direct financial DML is not proof of exclusive
            // routine execution or that every supported workflow can complete.
            'known_operational_gaps' => [
                'held_cash_release' => [
                    'status' => 'restricted_writer_not_implemented',
                    'services' => ['HeldCashReleaseProposalService', 'HeldCashShadowReinstatement'],
                    'direct_write_tables' => ['held_cash_release_proposals', 'held_cash_release_withdrawals',
                        'held_cash_release_journal', 'held_cash_active_releases', 'held_cash_shadow_reinstatements', 'audit_events'],
                    'blocks' => ['active_held_release', 'completed_cash_refund'],
                ],
                'signed_cash_refund' => [
                    'status' => 'successful_restricted_end_to_end_execution_unverified',
                    'requires' => ['active_held_release', 'independent_verifier_transport', 'signed_source_and_batch_success'],
                ],
            ],
            'raw_sql_exclusivity_verified' => false,
            'raw_sql_exclusivity_blocker' => $exclusivityBlocker,
            'exclusive_entrypoints_verified' => false, 'runtime_privileges_verified' => false,
            'complete_writer_coverage_verified' => false, 'closure_authorized' => false];
    }

    /** Only the current process is inspected. Never attest another identity
     * using grants belonging to this PDO, or load another worker's credentials. */
    public function inspectConnectionPrivileges(): array
    {
        $unobserved = static fn (string $role): array => [
            'accepted' => false, 'issues' => [$role.'_account_not_observed'],
        ];
        $result = ['observed_role' => null, 'runtime' => $unobserved('runtime'),
            'review' => $unobserved('review'), 'close' => $unobserved('close')];
        $close = config('database.financial_close_worker') === true;
        $review = config('database.financial_review_worker') === true;
        if ($close && $review) {
            $result['observed_role'] = 'conflicting_worker_configuration';
            return $result;
        }
        $role = $close ? 'close' : ($review ? 'review' : 'runtime');
        $result['observed_role'] = $role;
        $runtimeIdentity = config('database.financial_runtime_identity');
        $reviewIdentity = config('database.financial_review_worker_identity');
        $closeIdentity = config('database.financial_close_worker_identity');
        try {
            if ($close) {
                if (! is_string($closeIdentity) || ! is_string($runtimeIdentity) || ! is_string($reviewIdentity)) {
                    $result['close'] = ['accepted' => false, 'issues' => ['close_worker_identity_missing']];
                } else {
                    $result['close'] = app(FinancialCloseWriterPrivileges::class)->inspect($closeIdentity, $runtimeIdentity, $reviewIdentity);
                }
            } elseif ($review) {
                if (! is_string($reviewIdentity) || ! is_string($runtimeIdentity)) {
                    $result['review'] = ['accepted' => false, 'issues' => ['review_worker_identity_missing']];
                } else {
                    $result['review'] = app(FinancialReviewWriterPrivileges::class)->inspect($reviewIdentity, $runtimeIdentity);
                }
            } else {
                // Retain the original unbound diagnostic for disposable fixtures,
                // but never confuse an explicitly configured runtime with another PDO.
                if (is_string($runtimeIdentity) && $runtimeIdentity !== '') {
                    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
                        || DB::connection()->getPdo()->query('SELECT CURRENT_USER()')->fetchColumn() !== $runtimeIdentity) {
                        $result['runtime'] = ['accepted' => false, 'issues' => ['runtime_identity_mismatch']];
                        return $result;
                    }
                } else {
                    $result['observed_role'] = 'runtime_unbound';
                }
                $result['runtime'] = app(RuntimeDatabasePrivileges::class)->inspect();
            }
        } catch (\Throwable) {
            $result[$role] = ['accepted' => false, 'issues' => [$role.'_grants_unverifiable']];
        }
        return $result;
    }

    /** Missing or non-boolean guard results fail closed. */
    public function directWriterInventory(array $guards): array
    {
        $rows = [];
        foreach (self::DIRECT as $family => $required) {
            $missing = array_values(array_filter($required, static fn ($guard) => ($guards[$guard] ?? false) !== true));
            $rows[] = ['family' => $family, 'gate_type' => 'direct_period_gate',
                'required_guards' => $required, 'missing_guards' => $missing,
                'listed_guards_active' => $missing === [],
                'exclusive_entrypoints_verified' => false];
        }
        return $rows;
    }
}
