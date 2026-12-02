<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Certified readiness adapter for the dedicated close worker.
 * Verifies closed-predecessor continuity, full eight-sector reconciliation,
 * live guards, switches, and coordinator-verified worker privilege challenges
 * before permitting freeze, prepare, approve or approve replay.
 */
final class FinancialCloseReadinessProofSource implements FinancialCloseProofSource
{
    private const DIAGNOSTIC_ONLY_BLOCKERS = [
        'complete_writer_coverage_unverified',
        'independent_opening_source_unverified',
        'period_end_balances_unverified',
        'carry_source_evidence_unverified',
        'trusted_close_proof_not_bound',
        'runtime_grant_allowlist_unverified',
        'runtime_close_control_write_isolation_unverified',
        'runtime_review_document_write_isolation_unverified',
        'runtime_authority_write_isolation_unverified',
        'runtime_append_only_write_isolation_unverified',
    ];

    private ?array $verifiedContext = null;

    public function __construct(private readonly FinancialCloseEvidenceDiagnostic $diagnostic) {}

    /**
     * A diagnostic inventory is not a certification. Every non-abort close
     * transition requires proven raw-SQL and entrypoint exclusivity, observed
     * runtime privileges, complete writer coverage and no unresolved
     * operational gaps. The override is available only to disposable QA tests.
     */
    /**
     * Pre-challenge inventory gate. This proves the posting boundary is known
     * before asking the independent runtime/review/close workers to attest
     * their live grants. Runtime privilege proof cannot be required here:
     * the challenge issued after this gate is what obtains that proof.
     */
    public function assertWriterCoverageInventoryCertified(array $writerCoverage): void
    {
        if (app()->environment('testing')
            && config('financial_candidate.allow_synthetic_close_certification') === true) {
            return;
        }

        foreach ([
            'raw_sql_exclusivity_verified',
            'exclusive_entrypoints_verified',
            'complete_writer_coverage_verified',
        ] as $flag) {
            if (($writerCoverage[$flag] ?? false) !== true) {
                throw new DomainException('close_readiness_unverified:writer_exclusivity_unverified');
            }
        }

        $surface = $writerCoverage['operation_write_surface'] ?? null;
        if (! is_array($surface) || ($surface['observed'] ?? false) !== true
            || ($surface['unclassified'] ?? null) !== []
            || ($surface['financial_direct_rights'] ?? null) !== 0) {
            throw new DomainException('close_readiness_unverified:writer_exclusivity_unverified');
        }

        foreach (['writers', 'direct_writers'] as $inventoryKey) {
            $rows = $writerCoverage[$inventoryKey] ?? null;
            if (! is_array($rows) || $rows === []) {
                throw new DomainException('close_readiness_unverified:writer_exclusivity_unverified');
            }
            foreach ($rows as $row) {
                if (! is_array($row) || ($row['exclusive_entrypoints_verified'] ?? false) !== true) {
                    throw new DomainException('close_readiness_unverified:writer_exclusivity_unverified');
                }
            }
        }

        $gaps = $writerCoverage['known_operational_gaps'] ?? null;
        if (! is_array($gaps)) {
            throw new DomainException('close_readiness_unverified:writer_exclusivity_unverified');
        }
        foreach ($gaps as $gap) {
            if (! is_array($gap) || ($gap['status'] ?? null) !== 'accepted') {
                throw new DomainException('close_readiness_unverified:writer_exclusivity_unverified');
            }
        }
    }

    /**
     * Final transition gate. Runtime privilege proof is available only after
     * the three-role challenge has been consumed; close authorization is
     * derived only after the period-specific business evidence below matches.
     */
    public function assertWriterCoverageCertified(array $writerCoverage): void
    {
        if (app()->environment('testing')
            && config('financial_candidate.allow_synthetic_close_certification') === true) {
            return;
        }

        $this->assertWriterCoverageInventoryCertified($writerCoverage);
        foreach (['runtime_privileges_verified', 'closure_authorized'] as $flag) {
            if (($writerCoverage[$flag] ?? false) !== true) {
                throw new DomainException('close_readiness_unverified:writer_exclusivity_unverified');
            }
        }
    }

    /** Apply the final gate only after all action-specific business proofs pass. */
    private function assertFinalWriterCoverage(array $report): void
    {
        if (($this->verifiedContext['privileges_verified'] ?? false) !== true) {
            throw new DomainException('close_privilege_verification_required');
        }
        $writerCoverage = $report['writer_coverage'] ?? [];
        $writerCoverage['runtime_privileges_verified'] = true;
        $writerCoverage['closure_authorized'] = true;
        $this->assertWriterCoverageCertified($writerCoverage);
    }

    public function withVerifiedContext(int $periodId, string $action, int $actorId,
        DateTimeImmutable $now, bool $privilegesVerified, callable $callback): array
    {
        if ($this->verifiedContext !== null) {
            throw new DomainException('close_readiness_context');
        }
        $this->verifiedContext = [
            'period_id' => $periodId,
            'action' => $action,
            'actor_id' => $actorId,
            'now' => $now,
            'privileges_verified' => $privilegesVerified,
        ];
        try {
            return $callback();
        } finally {
            $this->verifiedContext = null;
        }
    }

    public function authorize(string $scope, string $capability, int $actorId): bool
    {
        return $this->lockedActor($scope, $capability, $actorId) !== null;
    }

    private function lockedActor(string $scope, string $capability, int $actorId): ?User
    {
        if (! app()->environment(['testing', 'staging']) || DB::transactionLevel() !== 1
            || $scope !== 'water' || $actorId <= 0
            || ! in_array($capability, ['request', 'prepare', 'approve', 'abort'], true)) {
            return null;
        }
        $authenticated = auth('sanctum')->user();
        if (! $authenticated instanceof User || (int) $authenticated->id !== $actorId
            || $authenticated->isDisabled()) return null;
        $gate = DB::table('financial_scopes')->where('scope_key', $scope)->lockForUpdate()->first();
        if (! $gate || $gate->mode !== 'ACTIVE' || $gate->currency !== 'YER'
            || $gate->timezone !== 'Asia/Aden' || (string) $gate->calendar_version !== '1') return null;
        if (! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()) return null;
        $actor = User::query()->lockForUpdate()->find($actorId);
        if (! $actor || $actor->isDisabled()) return null;
        $roles = $actor->roles()->lockForUpdate()->get();
        $actor->setRelation('roles', $roles);
        return $roles->contains(fn ($role) => $role->name === 'super_admin' && $role->guard_name === 'web')
            ? $actor : null;
    }

    public function evidence(string $action, array $period, int $actorId): array
    {
        $capability = match ($action) {
            'freeze' => 'request',
            'prepare', 'approve', 'abort' => $action,
            'approve_replay' => 'approve',
            default => throw new DomainException('close_action'),
        };
        $actor = $this->lockedActor($period['scope'] ?? '', $capability, $actorId);
        if ($actor === null) throw new DomainException('close_unauthorized');
        $row = DB::table('financial_periods')->where('scope_key', 'water')
            ->where('month', $period['month'] ?? '')->lockForUpdate()->first();
        if (! $row || $row->state !== ($period['state'] ?? null)
            || (string) $row->version !== (string) ($period['version'] ?? '')
            || $row->start_on !== ($period['start'] ?? null) || $row->next_on !== ($period['next'] ?? null)) {
            throw new DomainException('close_readiness_period_mismatch');
        }
        // Recovery is not a close certification. Permit only an independently
        // authorized abort of the exact, structurally verified active attempt,
        // using the dedicated close identity. Do not require unavailable
        // financial evidence to release an abandoned freeze.
        if ($action === 'abort') {
            $privileges = app(FinancialWriterCoverageDiagnostic::class)->inspectConnectionPrivileges();
            $gate = DB::table('financial_scopes')->where('scope_key', 'water')->lockForUpdate()->sole();
            $saved = app(FinancialCloseJournalReader::class)->inspect('water', (int) $row->id)['state'];
            $attempt = $saved['attempt'] ?? null;
            if ($privileges['observed_role'] !== 'close' || $privileges['close']['accepted'] !== true
                || $saved !== $period || $row->state !== 'FROZEN' || ! is_array($attempt)
                || $gate->active_freeze_uuid !== $attempt['uuid']
                || (string) $gate->fence_epoch !== (string) $attempt['epoch']) {
                throw new DomainException('close_abort_recovery_unverified');
            }
            if ($actorId === $attempt['requester'] || $actorId === ($attempt['prepared']['actor'] ?? null)) {
                throw new DomainException('self_approval');
            }
            return ['facts' => ['recovery_verified' => true, 'closure_authorized' => false]];
        }
        $privilegesVerified = in_array($action, ['freeze', 'prepare', 'approve'], true);
        if ($this->verifiedContext === null
            || ($this->verifiedContext['period_id'] ?? null) !== (int) $row->id
            || ($this->verifiedContext['action'] ?? null) !== $action
            || ($this->verifiedContext['actor_id'] ?? null) !== $actorId
            || ($privilegesVerified && ($this->verifiedContext['privileges_verified'] ?? false) !== true)) {
            throw new DomainException('close_privilege_verification_required');
        }
        $now = $this->verifiedContext['now'];
        $report = $this->diagnostic->inspectLocked($actor, (int) $row->id, $now);
        $remaining = $this->remainingCloseBlockers($report);
        if ($remaining !== []) {
            throw new DomainException('close_readiness_unverified:'.implode(',', $remaining));
        }

        $privileges = $report['writer_coverage']['connection_privileges'] ?? [];
        $predecessor = $report['predecessor_evidence'] ?? [];
        $predecessorHash = $predecessor['predecessor_hash'] ?? null;
        $openings = $report['predecessor_opening_reconciliation'] ?? [];
        $adjacent = $report['outstanding_period_evidence']['adjacent_carry'] ?? [];
        $manifest = $report['cutoff_evidence_manifest'] ?? [];
        $manifestHash = $manifest['manifest_hash'] ?? null;
        $combined = $report['combined_carry_evidence'] ?? [];

        if (config('financial_candidate.signed_collection_settlements') !== true
            || config('financial_candidate.independent_cash_receipts') !== true
            || ($report['writer_coverage']['all_candidate_switches_enabled'] ?? false) !== true) {
            throw new DomainException('close_readiness_unverified:candidate_writer_switches_incomplete');
        }

        if (DB::getDriverName() !== 'mysql'
            || ($privileges['observed_role'] ?? null) !== 'close'
            || ($privileges['close']['accepted'] ?? false) !== true
            || ($report['writer_coverage']['listed_guards_active'] ?? false) !== true
            || ($report['writer_coverage']['listed_direct_writer_guards_active'] ?? false) !== true
            || ($report['period_ended'] ?? false) !== true
            || ($predecessor['predecessor_journal_verified'] ?? false) !== true
            || ! is_string($predecessorHash) || preg_match('/\A[0-9a-f]{64}\z/', $predecessorHash) !== 1
            || ($openings['matched'] ?? false) !== true
            || ($openings['recoverable_candidate_openings_matched'] ?? false) !== true
            || ($adjacent['predecessor_period_id'] ?? null) === null
            || ($adjacent['recorded_adjacent_rollforward_verified'] ?? false) !== true
            || ($report['subscriber_period_evidence']['prior_accounts'] ?? null) !== []
            || ($manifest['all_listed_sectors_matched'] ?? false) !== true
            || ! is_string($manifestHash) || preg_match('/\A[0-9a-f]{64}\z/', $manifestHash) !== 1
            || ($combined['amount_inventory']['recorded_sources_matched'] ?? false) !== true
            || ($combined['term_inventory']['recorded_documents_matched'] ?? false) !== true) {
            throw new DomainException('close_readiness_unverified:close_certification_incomplete');
        }

        $candidate = app(FinancialCloseSnapshotCandidate::class)->inspect($report);
        if (($candidate['recorded_snapshot_matched'] ?? false) !== true
            || ! is_array($candidate['snapshot'] ?? null)
            || ($candidate['snapshot']['manifest_hash'] ?? null) !== $manifestHash) {
            throw new DomainException('close_readiness_unverified:candidate_snapshot_unverified');
        }

        if ($action === 'freeze') {
            $this->assertFinalWriterCoverage($report);
            return ['facts' => ['predecessor_verified' => true, 'predecessor_hash' => $predecessorHash, 'writers_drained' => true]];
        }
        if ($action === 'prepare') {
            $this->assertFinalWriterCoverage($report);
            return ['facts' => ['coverage_verified' => true, 'no_unexplained_variance' => true,
                'carry_evidence_verified' => true, 'manifest_hash' => $manifestHash],
                'snapshot' => $candidate['snapshot']];
        }

        $storedSnapshot = $action === 'approve'
            ? ($period['attempt']['prepared']['snapshot'] ?? null)
            : ($period['closure']['snapshot'] ?? null);
        $continuity = $report['snapshot_continuity'] ?? [];
        if (($report['stored_snapshot_comparison']['snapshot_rows_matched'] ?? false) !== true
            || ($report['stored_snapshot_comparison']['manifest_matched'] ?? false) !== true
            || ($report['stored_carry_comparison']['recorded_amounts_matched'] ?? false) !== true
            || ($report['stored_carry_terms_comparison']['recorded_terms_matched'] ?? false) !== true
            || ($continuity['adjacent_snapshots_match'] ?? false) !== true
            || (($continuity['carry_snapshots_unchanged'] ?? false) !== true
                && ($continuity['recorded_carry_transitions_matched'] ?? false) !== true)
            || ! is_array($storedSnapshot)
            || ($storedSnapshot['coverage'] ?? null) !== $candidate['snapshot']['coverage']) {
            throw new DomainException('close_readiness_unverified:stored_snapshot_source_mismatch');
        }
        if ($action === 'approve_replay') {
            if (($period['state'] ?? null) !== 'CLOSED') {
                throw new DomainException('close_readiness_unverified:stored_snapshot_source_mismatch');
            }
            return ['facts' => ['persisted_effects_verified' => true]];
        }
        $preparedHash = $period['attempt']['prepared']['hash'] ?? null;
        if (! is_string($preparedHash) || preg_match('/\A[0-9a-f]{64}\z/', $preparedHash) !== 1) {
            throw new DomainException('close_readiness_unverified:stored_snapshot_source_mismatch');
        }
        $this->assertFinalWriterCoverage($report);
        return ['facts' => ['predecessor_verified' => true, 'predecessor_hash' => $predecessorHash,
            'snapshot_verified' => true, 'snapshot_hash' => $preparedHash, 'manifest_hash' => $manifestHash]];
    }

    private function remainingCloseBlockers(array $report): array
    {
        $ignored = self::DIAGNOSTIC_ONLY_BLOCKERS;
        $outstanding = $report['outstanding_period_evidence'] ?? [];
        if (($outstanding['custody']['all_count_variances_resolved'] ?? false) === true
            && ($outstanding['variance_exposure']['unresolved_shortage_minor'] ?? null) === 0
            && ($outstanding['recoverable_document_evidence']['recorded_documents_matched'] ?? false) === true
            && ($report['candidate_snapshot_rows']['recoverable_candidate_rows_matched'] ?? false) === true
            && ($report['predecessor_opening_reconciliation']['recoverable_candidate_openings_matched'] ?? false) === true) {
            $ignored[] = 'recoverable_recognition_unverified';
        }
        return array_values(array_diff($report['blockers'] ?? ['close_readiness_unverified'], $ignored));
    }
}
