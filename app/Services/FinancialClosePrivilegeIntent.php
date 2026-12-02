<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Read-only close-specific privilege evidence handshake. A successful result
 * never authorizes a state transition. The deployment verifier owns its
 * journal, trusted revision, identities and public keys; no request input.
 */
final class FinancialClosePrivilegeIntent
{
    public function __construct(private readonly FinancialCloseEvidenceDiagnostic $diagnostic,
        private readonly FinancialCloseReadinessProofSource $proof) {}

    public function context(User $actor, int $periodId, string $action, array $command,
        DateTimeImmutable $now, string $deployment, string $revision): array
    {
        return $this->locked($actor, $periodId, $action, $command, $now, $deployment, $revision,
            static fn (array $context): array => $context);
    }

    /** Consume only against the freshly recomputed intent. The verifier's
     * one-use journal remains consumed even if the application transaction rolls back. */
    public function consume(User $actor, int $periodId, string $action, array $command,
        DateTimeImmutable $now, string $deployment, string $revision, string $challenge,
        array $envelopes, array $identities, array $keys, FinancialPrivilegeChallengeJournal $journal): array
    {
        return $this->locked($actor, $periodId, $action, $command, $now, $deployment, $revision,
            fn (array $context): array => $this->consumeContext($context, $challenge, $envelopes, $identities, $keys, $journal));
    }

    /** Use only from the existing dedicated close-worker transaction.
     * Recompute context under the same locks as the eventual state transition.
     * Consuming a privilege challenge never authorizes a transition by itself. */
    public function consumeLocked(User $actor, int $periodId, string $action, array $command,
        DateTimeImmutable $now, string $deployment, string $revision, string $challenge,
        array $envelopes, array $identities, array $keys, FinancialPrivilegeChallengeJournal $journal,
        array $identity): array
    {
        $context = $this->contextLocked($actor, $periodId, $action, $command, $now, $deployment, $revision, $identity);
        $result = $this->consumeContext($context, $challenge, $envelopes, $identities, $keys, $journal);
        app(FinancialCloseExecutionBoundary::class)->assertLocked($identity);
        return $result;
    }

    private function consumeContext(array $context, string $challenge, array $envelopes,
        array $identities, array $keys, FinancialPrivilegeChallengeJournal $journal): array
    {
        $trusted = $this->configuredTrustRoots();
        ksort($identities, SORT_STRING);
        if ($identities !== $trusted['identities']) {
            return ['bundle_verified' => false, 'challenge_consumed' => false,
                'issues' => ['close_privilege_intent_identity_mismatch'],
                'exclusive_entrypoints_verified' => false, 'closure_authorized' => false];
        }
        ksort($keys, SORT_STRING);
        if ($keys !== $trusted['public_keys']) {
            return ['bundle_verified' => false, 'challenge_consumed' => false,
                'issues' => ['close_privilege_intent_trust_root_mismatch'],
                'exclusive_entrypoints_verified' => false, 'closure_authorized' => false];
        }
        return $journal->consume($envelopes, $context + ['challenge' => $challenge],
            $identities, $keys, time());
    }

    /** Trusted roots are deployment configuration, never values from a command bundle. */
    public static function configuredTrustRoots(): array
    {
        $identities = self::configuredIdentities();
        ksort($identities, SORT_STRING);
        $roles = ['close', 'review', 'runtime'];
        if (array_keys($identities) !== $roles) {
            throw new DomainException('close_privilege_trust_identities_unconfigured');
        }
        foreach ($identities as $identity) {
            if (! is_string($identity) || ! preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/', $identity)) {
                throw new DomainException('close_privilege_trust_identities_unconfigured');
            }
        }
        if (count(array_unique(array_map(static fn (string $identity): string =>
            explode('@', $identity, 2)[0], $identities))) !== 3) {
            throw new DomainException('close_privilege_trust_identities_not_distinct');
        }

        $keys = config('financial_candidate.close_privilege_public_keys', []);
        if (! is_array($keys)) throw new DomainException('close_privilege_trust_roots_unconfigured');
        ksort($keys, SORT_STRING);
        if (array_keys($keys) !== $roles) {
            throw new DomainException('close_privilege_trust_roots_unconfigured');
        }
        foreach ($keys as $key) {
            if (! is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new DomainException('close_privilege_trust_roots_unconfigured');
            }
        }
        if (count(array_unique($keys)) !== 3) {
            throw new DomainException('close_privilege_trust_roots_not_distinct');
        }
        return ['identities' => $identities, 'public_keys' => $keys];
    }

    /** Bind the expected verifier identities to the actual worker configuration. */
    private static function configuredIdentities(): array
    {
        return ['close' => config('database.financial_close_worker_identity'),
            'review' => config('database.financial_review_worker_identity'),
            'runtime' => config('database.financial_runtime_identity')];
    }

    private function locked(User $actor, int $periodId, string $action, array $command,
        DateTimeImmutable $now, string $deployment, string $revision, callable $callback): array
    {
        $boundary = app(FinancialCloseExecutionBoundary::class);
        $identity = $boundary->enter();
        return $identity[0]->transaction(function () use ($actor, $periodId, $action, $command, $now,
            $deployment, $revision, $callback, $boundary, $identity): array {
            $context = $this->contextLocked($actor, $periodId, $action, $command, $now, $deployment, $revision, $identity);
            $result = $callback($context);
            $boundary->assertLocked($identity);
            return $result;
        }, 1);
    }

    /** Recompute the exact signed context under the caller's outer transaction.
     * No state changes, connection switching or nested transaction. */
    public function contextLocked(User $actor, int $periodId, string $action, array $command,
        DateTimeImmutable $now, string $deployment, string $revision, array $identity): array
    {
        $boundary = app(FinancialCloseExecutionBoundary::class);
        $boundary->assertLocked($identity);
        app(FinancialConnectionIntegrity::class)->requireActive();
        $allowed = match ($action) {
            'freeze' => ['reason', 'uuid', 'version'],
            'prepare' => ['attempt_uuid', 'uuid', 'version'],
            'approve' => ['attempt_uuid', 'snapshot_hash', 'uuid', 'version'],
            default => throw new DomainException('close_privilege_intent_action_invalid'),
        };
        ksort($command, SORT_STRING);
        if (array_keys($command) !== $allowed || ! is_int($command['version']) || $command['version'] < 0
            || ! is_string($command['uuid'])
            || ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $command['uuid'])
            || ! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $deployment)
            || ! preg_match('/\A[0-9a-f]{40}\z/', $revision)
            || config('database.financial_close_worker') !== true || DB::getDriverName() !== 'mysql') {
            throw new DomainException('close_privilege_intent_invalid');
        }
        $this->configuredTrustRoots();
        $report = $this->diagnostic->inspectLocked($actor, $periodId, $now);
        $this->proof->assertWriterCoverageInventoryCertified($report['writer_coverage'] ?? []);
        $inventory = $report['readiness_inventory'];
        if (! $this->proof->authorize('water', $action === 'freeze' ? 'request' : $action, (int) $actor->id)
            || $report['writer_coverage']['connection_privileges']['observed_role'] !== 'close'
            || $report['writer_coverage']['connection_privileges']['close']['accepted'] !== true
            || ! $report['period_ended'] || (string) $command['version'] !== $inventory['period_version']
            || ($action === 'freeze' ? $report['state'] !== 'OPEN' : $report['state'] !== 'FROZEN')
            || ! is_string($inventory['cutoff_manifest_hash'])) {
            throw new DomainException('close_privilege_intent_state_unverified');
        }
        $period = DB::table('financial_periods')->where('id', $periodId)->lockForUpdate()->sole();
        $base = app(\App\Support\FinancialClosePolicy::class)->open('water', $period->month, 'Asia/Aden');
        [$state, $previousHash] = app(FinancialCloseJournalReader::class)->load($period, $base);
        if ($action !== 'freeze' && ($command['attempt_uuid'] !== ($state['attempt']['uuid'] ?? null)
            || $inventory['active_freeze_uuid'] !== $command['attempt_uuid']
            || ($action === 'approve' && $command['snapshot_hash'] !== ($state['attempt']['prepared']['hash'] ?? null)))) {
            throw new DomainException('close_privilege_intent_attempt_mismatch');
        }
        if ($action === 'prepare' && ($state['attempt']['prepared'] ?? null) !== null) {
            throw new DomainException('close_privilege_intent_already_prepared');
        }
        if ($action === 'approve') {
            $prepared = $state['attempt']['prepared'] ?? null;
            if (! is_array($prepared)) throw new DomainException('close_privilege_intent_not_prepared');
            if ((int) $actor->id === $state['attempt']['requester'] || (int) $actor->id === $prepared['actor']) {
                throw new DomainException('self_approval');
            }
        }
        // The manifest covers source inventories; bind the exact assembled
        // snapshot as well, including balances and carry terms. This remains
        // diagnostic evidence, not authority to freeze or close.
        $candidate = app(FinancialCloseSnapshotCandidate::class)->inspect($report);
        if (($candidate['recorded_snapshot_matched'] ?? false) !== true
            || ! is_string($candidate['candidate_hash'] ?? null)
            || ! preg_match('/\\A[0-9a-f]{64}\\z/', $candidate['candidate_hash'])) {
            throw new DomainException('close_privilege_intent_snapshot_unverified');
        }
        if ($action === 'approve') {
            // The command hash alone identifies the saved snapshot, not
            // whether the independently recomputed sources still agree.
            if (($report['stored_snapshot_comparison']['snapshot_rows_matched'] ?? false) !== true
                || ($report['stored_snapshot_comparison']['manifest_matched'] ?? false) !== true
                || ($report['stored_carry_comparison']['recorded_amounts_matched'] ?? false) !== true
                || ($report['stored_carry_terms_comparison']['recorded_terms_matched'] ?? false) !== true
                || ($report['snapshot_continuity']['adjacent_snapshots_match'] ?? false) !== true
                || (($report['snapshot_continuity']['carry_snapshots_unchanged'] ?? false) !== true
                    && ($report['snapshot_continuity']['recorded_carry_transitions_matched'] ?? false) !== true)) {
                throw new DomainException('close_privilege_intent_prepared_snapshot_mismatch');
            }
        }
        $intent = ['scope' => 'water', 'period_id' => $periodId, 'month' => $period->month,
            'action' => $action, 'actor' => (int) $actor->id, 'command' => $command,
            'period_state' => $inventory['period_state'], 'period_version' => $inventory['period_version'],
            'fence_epoch' => $inventory['fence_epoch'], 'active_freeze_uuid' => $inventory['active_freeze_uuid'],
            'journal_hash' => $previousHash, 'manifest_hash' => $inventory['cutoff_manifest_hash'],
            'readiness_hash' => $inventory['inventory_hash'],
            'candidate_snapshot_hash' => $candidate['candidate_hash'],
            'writer_identities' => $this->configuredIdentities()];
        $pdo = $identity[1];
        $context = ['deployment' => $deployment, 'revision' => $revision,
            'database' => (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
            'server_uuid' => (string) $pdo->query('SELECT @@GLOBAL.server_uuid')->fetchColumn(),
            'close_intent_hash' => hash('sha256', "water.financial.close-intent.v3\n".
                json_encode($intent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))];
        app(FinancialConnectionIntegrity::class)->requireActive();
        $boundary->assertLocked($identity);
        return $context;
    }
}
