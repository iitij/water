<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\FinancialClosePolicy;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Durable state-machine adapter. Inactive until a real trusted proof source,
 * complete writer integration and database protection have been reviewed.
 */
final class FinancialCloseCoordinator
{
    public function __construct(
        private readonly FinancialClosePolicy $policy,
        private readonly FinancialCloseProofSource $proof,
        private readonly ?FinancialClosePrivilegeVerification $privilegeVerification = null,
    ) {}

    /** Execute only from a trusted server-side caller, never request facts. */
    public function execute(string $scope, string $month, string $action, int $actorId, array $command, DateTimeImmutable $now): array
    {
        $boundary = app(FinancialCloseExecutionBoundary::class);
        $identity = $boundary->enter();
        $this->need(preg_match('/\A[a-z0-9_-]{1,64}\z/', $scope) === 1 && $actorId > 0, 'close_identity');
        $allowed = match ($action) {
            'freeze' => ['reason', 'uuid', 'version'],
            'prepare' => ['attempt_uuid', 'uuid', 'version'],
            'approve' => ['attempt_uuid', 'snapshot_hash', 'uuid', 'version'],
            'abort' => ['attempt_uuid', 'reason', 'uuid', 'version'],
            default => throw new DomainException('close_action'),
        };
        ksort($command, SORT_STRING);
        $this->need(array_keys($command) === $allowed && is_int($command['version']) && $command['version'] >= 0
            && is_string($command['uuid'])
            && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $command['uuid']) === 1, 'close_command');
        $bytes = $this->encode(['format' => 1, 'scope' => $scope, 'month' => $month,
            'action' => $action, 'actor' => $actorId, 'command' => $command]);
        $hash = hash('sha256', $bytes);

        app(FinancialConnectionIntegrity::class)->requireActive();
        return $identity[0]->transaction(function () use ($scope, $month, $action, $actorId, $command, $now, $bytes, $hash, $boundary, $identity): array {
            $boundary->assertLocked($identity);
            $gate = DB::table('financial_scopes')->where('scope_key', $scope)->lockForUpdate()->first();
            $this->need($gate && $gate->scope_key === $scope && $gate->mode === 'ACTIVE'
                && $gate->currency === 'YER' && $gate->timezone === 'Asia/Aden'
                && (string) $gate->calendar_version === '1', 'close_scope_inactive');
            $this->need(app(LedgerProtection::class)->active(), 'close_ledger_protection_missing');
            $this->need(app(FinancialCloseJournalProtection::class)->active(), 'close_journal_protection_missing');
            $this->need(app(FinancialPostingRegistryProtection::class)->active(), 'close_registry_protection_missing');
            $this->need(app(FinancialSourceInsertProtection::class)->active(), 'close_source_insert_protection_missing');
            // A missing evidence guard must not be mistaken for complete proof.
            // Keep abort available to recover from a freeze when an unrelated
            // evidence guard is missing; the core journal guards still apply.
            if ($action !== 'abort') {
                $guards = app(FinancialGuardInventory::class)->inspect();
                $this->need(! in_array(false, $guards, true), 'close_evidence_protection_missing');
            }
            $epoch = $this->counter($gate->fence_epoch);
            $base = $this->policy->open($scope, $month, $gate->timezone);
            $period = DB::table('financial_periods')->where('scope_key', $scope)
                ->where('month', $month)->lockForUpdate()->first();
            $this->need($period && $period->scope_key === $scope && $period->month === $month
                && $period->start_on === $base['start'] && $period->next_on === $base['next'], 'close_period_missing_or_invalid');
            $capability = $action === 'freeze' ? 'request' : $action;
            $this->need($this->proof->authorize($scope, $capability, $actorId), 'close_unauthorized');

            [$state, $previousHash, $history] = app(FinancialCloseJournalReader::class)->load($period, $base);
            if ($state['state'] === 'FROZEN') {
                $this->need($gate->active_freeze_uuid === $state['attempt']['uuid']
                    && $epoch === $state['attempt']['epoch'], 'close_fence_corrupt');
            }
            $existing = DB::table('financial_close_commands')->where('command_uuid', $command['uuid'])->lockForUpdate()->first();
            if ($existing) {
                $this->need($existing->command_uuid === $command['uuid']
                    && (string) $existing->period_id === (string) $period->id
                    && $existing->command_bytes === $bytes && hash_equals($hash, $existing->command_hash)
                    && isset($history[$command['uuid']]), 'close_replay_conflict');
                if ($action === 'approve') {
                    $evidence = $this->proof instanceof FinancialCloseReadinessProofSource
                        ? $this->proof->withVerifiedContext((int) $period->id, 'approve_replay', $actorId, $now, false,
                            fn () => $this->proof->evidence('approve_replay', $state, $actorId))
                        : $this->proof->evidence('approve_replay', $state, $actorId);
                    $this->need(($evidence['facts']['persisted_effects_verified'] ?? null) === true
                        && $state['state'] === 'CLOSED', 'close_replay_effects_unverified');
                }
                app(FinancialConnectionIntegrity::class)->requireActive();
                $boundary->assertLocked($identity);
                return ['replayed' => true, 'result' => $history[$command['uuid']], 'current_state' => $state['state']];
            }

            // The verifier is an additional, server-side prerequisite.
            // It never supplies facts or replaces the business proof.
            // Abort remains available for independent emergency recovery.
            $privilegesVerified = false;
            if ($action !== 'abort') {
                // Only disposable test fixtures may supply synthetic business
                // proof without a signed privilege challenge. The actual
                // readiness adapter never receives that exception.
                $syntheticFixture = app()->environment('testing')
                    && ! ($this->proof instanceof FinancialCloseReadinessProofSource);
                $this->need($syntheticFixture || $this->privilegeVerification !== null,
                    'close_privilege_verification_required');
                if ($this->privilegeVerification !== null) {
                    $this->privilegeVerification->requireLocked((int) $period->id, $action, $actorId, $command, $now, $identity);
                    $privilegesVerified = true;
                }
            }
            $evidence = $this->proof instanceof FinancialCloseReadinessProofSource
                ? $this->proof->withVerifiedContext((int) $period->id, $action, $actorId, $now, $privilegesVerified,
                    fn () => $this->proof->evidence($action, $state, $actorId))
                : $this->proof->evidence($action, $state, $actorId);
            $this->need(is_array($evidence['facts'] ?? null), 'close_proof_missing');
            $facts = array_replace($evidence['facts'], [
                'scope' => $scope, 'authorized' => $capability, 'actor' => $actorId,
                'actor_active' => true, 'gate_held' => true, 'state_verified' => true,
                'scope_fenced' => $gate->active_freeze_uuid !== null,
                'epoch' => $epoch, 'request_unused' => true,
            ]);
            $next = match ($action) {
                'freeze' => $this->policy->freeze($state, $command, $facts, $now),
                'prepare' => $this->policy->prepare($state, $command, $facts, $evidence['snapshot'] ?? [], $now),
                'approve' => $this->policy->approve($state, $command, $facts, $now),
                'abort' => $this->policy->abort($state, $command, $facts, $now),
            };
            $this->need($next['version'] === $state['version'] + 1, 'close_version_did_not_advance');
            $boundary->assertLocked($identity);
            $resultBytes = $this->encode($next);
            DB::table('financial_close_commands')->insert([
                'command_uuid' => $command['uuid'], 'period_id' => $period->id,
                'action' => $action, 'actor_id' => $actorId, 'result_version' => $next['version'],
                'recorded_at_utc' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                'previous_state_hash' => $previousHash, 'command_hash' => $hash, 'command_bytes' => $bytes,
                'result_state_hash' => hash('sha256', $resultBytes), 'result_state_bytes' => $resultBytes,
            ]);

            if ($action === 'approve') {
                $closure = $next['closure'];
                DB::table('financial_period_closures')->insert([
                    'period_id' => $period->id, 'approval_uuid' => $command['uuid'],
                    'closure_hash' => $closure['hash'], 'predecessor_hash' => $closure['snapshot']['predecessor_hash'],
                    'snapshot_hash' => $closure['approval']['snapshot_hash'], 'closure_bytes' => $this->encode($closure),
                ]);
            }

            $this->need(DB::table('financial_periods')->where('id', $period->id)
                ->where('version', $state['version'])->update(['state' => $next['state'], 'version' => $next['version']]) === 1,
                'close_period_update');
            if ($action !== 'prepare') {
                $nextEpoch = match ($action) {
                    'freeze' => $next['attempt']['epoch'],
                    'approve' => $next['closure']['release_epoch'],
                    'abort' => $next['aborted'][array_key_last($next['aborted'])]['release_epoch'],
                };
                $this->need(DB::table('financial_scopes')->where('scope_key', $scope)
                    ->where('fence_epoch', $epoch)->update([
                        'fence_epoch' => $nextEpoch,
                        'active_freeze_uuid' => $action === 'freeze' ? $next['attempt']['uuid'] : null,
                    ]) === 1, 'close_scope_update');
            }
            app(FinancialConnectionIntegrity::class)->requireActive();
            $boundary->assertLocked($identity);
            return ['replayed' => false, 'result' => $next, 'current_state' => $next['state']];
        }, 1);
    }

    private function counter(mixed $raw): int
    {
        $this->need(is_int($raw) || is_string($raw), 'close_counter');
        $digits = (string) $raw;
        $max = (string) PHP_INT_MAX;
        $this->need(preg_match('/\A(?:0|[1-9][0-9]*)\z/', $digits) === 1
            && (strlen($digits) < strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) <= 0)), 'close_counter');
        return (int) $digits;
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) throw new DomainException($reason);
    }
}
