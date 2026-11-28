<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\FinancialClosePolicy;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Shared durable journal projection reader. Integrity is not proof of source
 * coverage or independent opening balances. Scope-first lock is mandatory.
 */
final class FinancialCloseJournalReader
{
    public function inspect(string $scope, int $periodId): array
    {
        $this->need(DB::transactionLevel() > 0, 'close_read_requires_gate');
        $gate = DB::table('financial_scopes')->where('scope_key', $scope)->lockForUpdate()->first();
        $this->need($gate && $gate->scope_key === $scope && $gate->mode === 'ACTIVE'
            && $gate->currency === 'YER' && $gate->timezone === 'Asia/Aden'
            && (string) $gate->calendar_version === '1', 'close_scope_inactive');
        $period = DB::table('financial_periods')->where('scope_key', $scope)->where('id', $periodId)->lockForUpdate()->first();
        $this->need($period !== null, 'close_period_missing_or_invalid');
        $base = app(FinancialClosePolicy::class)->open($scope, $period->month, $gate->timezone);
        $this->need($period->start_on === $base['start'] && $period->next_on === $base['next'], 'close_period_missing_or_invalid');
        [$state, $hash, $history] = $this->load($period, $base);
        if ($state['state'] === 'FROZEN') {
            $this->need($gate->active_freeze_uuid === $state['attempt']['uuid']
                && $this->counter($gate->fence_epoch) === $state['attempt']['epoch'], 'close_fence_corrupt');
        }
        return ['state' => $state, 'journal_hash' => $hash, 'commands' => count($history)];
    }

    /** Verify stored bytes, chain, version and closure projection before any transition. */
    public function load(object $period, array $base): array
    {
        $this->need(DB::transactionLevel() > 0, 'close_read_requires_gate');
        $state = $base;
        $previousHash = hash('sha256', $this->encode($base));
        $history = [];
        $rows = DB::table('financial_close_commands')->where('period_id', $period->id)
            ->orderBy('result_version')->lockForUpdate()->get();
        foreach ($rows as $row) {
            $this->need(hash_equals($previousHash, $row->previous_state_hash)
                && hash_equals(hash('sha256', $row->command_bytes), $row->command_hash)
                && hash_equals(hash('sha256', $row->result_state_bytes), $row->result_state_hash), 'close_journal_hash');
            $cmd = json_decode($row->command_bytes, true, flags: JSON_THROW_ON_ERROR);
            $next = json_decode($row->result_state_bytes, true, flags: JSON_THROW_ON_ERROR);
            $this->need(is_array($cmd) && is_array($next)
                && $this->encode($cmd) === $row->command_bytes && $this->encode($next) === $row->result_state_bytes
                && ($cmd['format'] ?? null) === 1 && ($cmd['scope'] ?? null) === $base['scope']
                && ($cmd['month'] ?? null) === $base['month'] && ($cmd['action'] ?? null) === $row->action
                && (string) ($cmd['actor'] ?? '') === (string) $row->actor_id
                && ($cmd['command']['uuid'] ?? null) === $row->command_uuid
                && ($cmd['command']['version'] ?? null) === $state['version']
                && ($next['version'] ?? null) === $state['version'] + 1
                && (string) $next['version'] === (string) $row->result_version, 'close_journal_identity');
            foreach (['scope', 'month', 'timezone', 'start', 'next'] as $field) {
                $this->need(($next[$field] ?? null) === $base[$field], 'close_journal_period');
            }
            $transition = $state['state'].'>'.$next['state'];
            $this->need($transition === match ($row->action) {
                'freeze' => 'OPEN>FROZEN', 'prepare' => 'FROZEN>FROZEN',
                'approve' => 'FROZEN>CLOSED', 'abort' => 'FROZEN>OPEN',
                default => '',
            }, 'close_journal_transition');
            $this->verifyTransition($state, $cmd, $next, $row->recorded_at_utc);
            $state = $next;
            $previousHash = $row->result_state_hash;
            $history[$row->command_uuid] = $state;
        }
        $this->need($state['state'] === $period->state && $state['version'] === $this->counter($period->version), 'close_period_projection');
        $stored = DB::table('financial_period_closures')->where('period_id', $period->id)->lockForUpdate()->first();
        if ($state['state'] === 'CLOSED') {
            $closure = $state['closure'];
            $body = $closure;
            unset($body['hash']);
            $this->need($stored && $stored->approval_uuid === $closure['approval']['uuid']
                && $stored->closure_bytes === $this->encode($closure)
                && $stored->closure_hash === $closure['hash']
                && hash_equals(hash('sha256', $this->encode($body)), $closure['hash'])
                && $stored->predecessor_hash === $closure['snapshot']['predecessor_hash']
                && $stored->snapshot_hash === $closure['approval']['snapshot_hash']
                && hash_equals(hash('sha256', $this->encode($closure['snapshot'])), $stored->snapshot_hash), 'close_snapshot_corrupt');
        } else {
            $this->need($stored === null, 'close_unexpected_snapshot');
        }
        return [$state, $previousHash, $history];
    }

    /**
     * Replay the pure policy against the recorded command and result. The
     * reconstructed facts here are structural placeholders, NOT independent
     * proof of authorization, source completeness or writer drainage.
     */
    private function verifyTransition(array $before, array $cmd, array $after, string $recorded): void
    {
        try {
            $policy = app(FinancialClosePolicy::class);
            $action = $cmd['action'];
            $command = $cmd['command'];
            $actor = $cmd['actor'];
            $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $recorded, new \DateTimeZone('UTC'));
            $this->need($time !== false && $time->format('Y-m-d\TH:i:s.u\Z') === $recorded
                && is_int($actor) && $actor > 0, 'close_journal_transition_invalid');
            $allowed = match ($action) {
                'freeze' => ['reason', 'uuid', 'version'],
                'prepare' => ['attempt_uuid', 'uuid', 'version'],
                'approve' => ['attempt_uuid', 'snapshot_hash', 'uuid', 'version'],
                'abort' => ['attempt_uuid', 'reason', 'uuid', 'version'],
            };
            $this->need(array_keys($command) === $allowed, 'close_journal_transition_invalid');
            $attempt = $before['attempt'];
            $epoch = $action === 'freeze' ? $this->counter($after['attempt']['epoch']) - 1 : $attempt['epoch'];
            if ($action === 'freeze' && $before['aborted'] !== []) {
                $last = $before['aborted'][array_key_last($before['aborted'])];
                // Other periods can advance the shared fence in between.
                $this->need($epoch >= $last['release_epoch']
                    && $recorded >= $last['at'], 'close_journal_transition_invalid');
            }
            $facts = ['scope' => $before['scope'], 'authorized' => $action === 'freeze' ? 'request' : $action,
                'actor' => $actor, 'actor_active' => true, 'gate_held' => true, 'state_verified' => true,
                'scope_fenced' => $before['state'] === 'FROZEN', 'epoch' => $epoch,
                'request_unused' => true, 'predecessor_verified' => true,
                'predecessor_hash' => $action === 'freeze' ? $after['attempt']['predecessor_hash'] : $attempt['predecessor_hash'],
                'writers_drained' => true, 'coverage_verified' => true, 'no_unexplained_variance' => true,
                'carry_evidence_verified' => true, 'snapshot_verified' => true];
            if ($action === 'prepare') {
                $saved = $after['attempt']['prepared']['snapshot'];
                $input = $this->snapshotInput($saved);
                $facts['manifest_hash'] = $saved['manifest_hash'];
                $expected = $policy->prepare($before, $command, $facts, $input, $time);
            } elseif ($action === 'approve') {
                $facts['manifest_hash'] = $attempt['prepared']['snapshot']['manifest_hash'];
                $facts['snapshot_hash'] = $attempt['prepared']['hash'];
                $expected = $policy->approve($before, $command, $facts, $time);
            } elseif ($action === 'freeze') {
                $expected = $policy->freeze($before, $command, $facts, $time);
            } else {
                $expected = $policy->abort($before, $command, $facts, $time);
            }
            $this->need($expected === $after, 'close_journal_transition_invalid');
        } catch (\Throwable $error) {
            throw new DomainException('close_journal_transition_invalid', 0, $error);
        }
    }

    private function snapshotInput(array $saved): array
    {
        $rows = [];
        foreach ($saved['rows'] as $row) {
            foreach (['opening', 'movement', 'closing', 'allocated', 'surplus'] as $field) {
                if (array_key_exists($field, $row)) {
                    $this->need(is_string($row[$field]), 'close_journal_transition_invalid');
                    $row[$field] = \App\Support\SignedMinor::parse($row[$field]);
                }
            }
            $rows[] = $row;
        }
        $carries = [];
        foreach ($saved['carries'] as $carry) {
            [$sector, $key] = explode(':', $carry['row'], 2);
            $this->need(is_string($carry['amount']), 'close_journal_transition_invalid');
            $carries[] = ['id' => $carry['id'], 'sector' => $sector, 'row_key' => $key,
                'amount' => \App\Support\SignedMinor::parse($carry['amount']), 'owner' => $carry['owner'],
                'due_on' => $carry['due_on'], 'evidence_hash' => $carry['evidence_hash']];
        }
        return ['manifest_hash' => $saved['manifest_hash'], 'coverage' => $saved['coverage'],
            'rows' => $rows, 'carries' => $carries];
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
