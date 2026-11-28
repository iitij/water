<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\FinancialClosePolicy;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Foundation for future all-writer integration. No public activation or caller.
 * Authorization and posting provenance remain the responsibility of a reviewed
 * writer adapter; this gate alone is not a complete financial close.
 */
final class FinancialWriteGate
{
    private static ?array $current = null;

    public static function currentContext(): array
    {
        if (self::$current === null || DB::transactionLevel() <= 0
            || self::$current['connection'] !== DB::connection()
            || self::$current['pdo'] !== DB::connection()->getPdo()
            || ! self::$current['pdo']->inTransaction()) {
            throw new DomainException('active_held_release_requires_gate');
        }
        return self::$current['context'];
    }

    public static function hasBoundWriter(): bool
    {
        self::currentContext();
        return self::$current['role'] !== 'unbound';
    }

    /** Called after a successful registry savepoint. This is a transaction
     * completeness check, not a capability against arbitrary application code. */
    public static function recordRegistryWrite(array $context, string $uuid, string $hash, int $events): void
    {
        if (self::currentContext() !== $context || $events < 1) {
            throw new DomainException('financial_gate_registry_tracking_conflict');
        }
        if (self::$current['role'] !== 'runtime') return;
        if (isset(self::$current['registry_writes'][$uuid])) {
            throw new DomainException('financial_gate_registry_tracking_conflict');
        }
        self::$current['registry_writes'][$uuid] = ['hash' => $hash, 'events' => $events];
    }

    private function registryCounts(string $scope): array
    {
        return [
            'operations' => DB::table('financial_posting_operations')->where('scope_key', $scope)->count(),
            'events' => DB::table('financial_posting_events')->where('scope_key', $scope)->count(),
        ];
    }

    /** Scope lock serializes the two observations with registry INSERT guards.
     * Reject extra SQL writes, missing events or rolled-back tracked writes. */
    private function assertRegistryWrites(array $context, array $before): void
    {
        $writes = self::$current['registry_writes'];
        $after = $this->registryCounts($context['scope']);
        if ($after['operations'] !== $before['operations'] + count($writes)
            || $after['events'] !== $before['events'] + array_sum(array_column($writes, 'events'))) {
            throw new DomainException('financial_gate_registry_write_mismatch');
        }
        foreach ($writes as $uuid => $write) {
            $row = DB::table('financial_posting_operations')->where('operation_uuid', $uuid)->lockForUpdate()->first();
            if (! $row || $row->scope_key !== $context['scope']
                || (string) $row->period_id !== (string) $context['period_id']
                || $row->effective_on !== $context['effective_on']
                || (string) $row->fence_epoch !== (string) $context['epoch']
                || (string) $row->period_version !== (string) $context['version']
                || ! hash_equals($write['hash'], $row->payload_hash)
                || ! hash_equals($write['hash'], hash('sha256', $row->canonical_payload))
                || DB::table('financial_posting_events')->where('operation_uuid', $uuid)
                    ->where('scope_key', $context['scope'])->count() !== $write['events']) {
                throw new DomainException('financial_gate_registry_write_mismatch');
            }
        }
    }

    public function __construct(private readonly FinancialClosePolicy $policy)
    {
    }

    /**
     * The outer transaction must begin here, before any business-resource lock.
     * The callback may only perform work for the verified scope/date/period.
     */
    public function withinOpenPeriod(
        string $scope,
        string $effectiveOn,
        DateTimeImmutable $asOf,
        callable $writer,
    ): mixed {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new DomainException('financial_gate_must_be_first');
        }
        if (! preg_match('/\A[a-z0-9_-]{1,64}\z/', $scope)
            || ! preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $effectiveOn)) {
            throw new DomainException('invalid_financial_destination');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveOn, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $effectiveOn) {
            throw new DomainException('invalid_financial_destination');
        }

        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $role = $this->requireWriterIdentity();
        app(FinancialConnectionIntegrity::class)->requireActive();
        return $connection->transaction(function () use ($scope, $effectiveOn, $asOf, $writer, $connection, $pdo, $role): mixed {
            if (DB::connection() !== $connection || $connection->getPdo() !== $pdo
                || $connection->transactionLevel() !== 1 || ! $pdo->inTransaction()
                || $this->requireWriterIdentity() !== $role) {
                throw new DomainException('financial_gate_transaction_changed');
            }
            $gate = DB::table('financial_scopes')->where('scope_key', $scope)->lockForUpdate()->first();
            if (! $gate || $gate->scope_key !== $scope || $gate->mode !== 'ACTIVE'
                || $gate->active_freeze_uuid !== null || $gate->currency !== 'YER'
                || $gate->timezone !== 'Asia/Aden' || $this->counter($gate->calendar_version) !== 1) {
                throw new DomainException('financial_scope_not_active');
            }
            $epoch = $this->counter($gate->fence_epoch);
            $month = substr($effectiveOn, 0, 7);
            $expected = $this->policy->open($scope, $month, $gate->timezone);
            $period = DB::table('financial_periods')->where('scope_key', $scope)
                ->where('month', $month)->lockForUpdate()->first();
            if (! $period || $period->scope_key !== $scope || $period->month !== $month
                || $period->state !== 'OPEN' || $period->start_on !== $expected['start']
                || $period->next_on !== $expected['next']) {
                throw new DomainException('financial_period_not_open');
            }
            // Even if the mutable projection were reopened by a privileged
            // bypass, terminal evidence must never be treated as an open period.
            if (DB::table('financial_period_closures')->where('period_id', $period->id)->lockForUpdate()->first()
                || DB::table('financial_close_commands')->where('period_id', $period->id)
                    ->where('action', 'approve')->lockForUpdate()->first()) {
                throw new DomainException('financial_period_permanently_closed');
            }
            $version = $this->counter($period->version);
            $id = $this->counter($period->id);
            if ($id === 0 || $effectiveOn > $asOf->setTimezone(new DateTimeZone($gate->timezone))->format('Y-m-d')) {
                throw new DomainException('invalid_financial_destination');
            }

            $context = ['period_id' => $id, 'scope' => $scope, 'effective_on' => $effectiveOn,
                'epoch' => $epoch, 'version' => $version];
            if (self::$current !== null) throw new DomainException('financial_gate_context_conflict');
            $registryBefore = $role === 'runtime' ? $this->registryCounts($scope) : null;
            self::$current = ['context' => $context, 'connection' => $connection, 'pdo' => $pdo, 'role' => $role,
                'registry_writes' => []];
            try {
                $result = $writer($context);
                $this->assertUnchanged($context, $expected);
                app(FinancialConnectionIntegrity::class)->requireActive();
                if ($this->requireWriterIdentity() !== $role) throw new DomainException('financial_gate_writer_role_changed');
                if ($registryBefore !== null) $this->assertRegistryWrites($context, $registryBefore);
                return $result;
            } finally {
                self::$current = null;
            }
        }, 1);
    }

    /** The callback must not mutate the financial control plane, including
     * via an internal service on the same locked connection. Recheck before
     * commit, not only when recording an individual posting.
     */
    private function assertUnchanged(array $context, array $expected): void
    {
        if (DB::transactionLevel() !== 1 || self::$current === null
            || self::$current['connection'] !== DB::connection()
            || self::$current['pdo'] !== DB::connection()->getPdo()
            || ! self::$current['pdo']->inTransaction()) {
            throw new DomainException('financial_gate_transaction_changed');
        }
        $gate = DB::table('financial_scopes')->where('scope_key', $context['scope'])->lockForUpdate()->first();
        if (! $gate || $gate->mode !== 'ACTIVE' || $gate->active_freeze_uuid !== null
            || $gate->currency !== 'YER' || $gate->timezone !== 'Asia/Aden'
            || $this->counter($gate->calendar_version) !== 1
            || $this->counter($gate->fence_epoch) !== $context['epoch']) {
            throw new DomainException('financial_gate_scope_changed');
        }
        $period = DB::table('financial_periods')->where('id', $context['period_id'])->lockForUpdate()->first();
        if (! $period || $period->scope_key !== $context['scope'] || $period->month !== substr($context['effective_on'], 0, 7)
            || $period->state !== 'OPEN' || $period->start_on !== $expected['start']
            || $period->next_on !== $expected['next'] || $this->counter($period->version) !== $context['version']
            || DB::table('financial_period_closures')->where('period_id', $context['period_id'])->lockForUpdate()->first()
            || DB::table('financial_close_commands')->where('period_id', $context['period_id'])
                ->where('action', 'approve')->lockForUpdate()->first()) {
            throw new DomainException('financial_gate_period_changed');
        }
    }

    /** Configured isolation cannot be bypassed by an ordinary posting caller.
     * Unconfigured disposable fixtures retain their existing gate behavior.
     * This check does not certify entry-point exclusivity or raw SQL provenance. */
    private function requireWriterIdentity(): string
    {
        $review = config('database.financial_review_worker') === true;
        if (config('database.financial_close_worker') === true) {
            throw new DomainException('financial_gate_close_worker_forbidden');
        }
        $runtime = config('database.financial_runtime_identity');
        $reviewIdentity = config('database.financial_review_worker_identity');
        $closeIdentity = config('database.financial_close_worker_identity');
        $identities = [$runtime, $reviewIdentity, $closeIdentity];
        if (! $review && count(array_filter($identities, static fn ($identity): bool =>
            $identity !== null && $identity !== '')) === 0 && app()->environment('testing')) {
            return 'unbound';
        }
        foreach ($identities as $identity) {
            if (! is_string($identity) || preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/', $identity) !== 1) {
                throw new DomainException('financial_gate_writer_identity_unverified');
            }
        }
        if (count(array_unique(array_map(static fn (string $identity): string =>
            explode('@', $identity, 2)[0], $identities))) !== 3) {
            throw new DomainException('financial_gate_writer_identity_unverified');
        }
        $report = app(FinancialWriterCoverageDiagnostic::class)->inspectConnectionPrivileges();
        $role = $review ? 'review' : 'runtime';
        if ($report['observed_role'] !== $role || ($report[$role]['accepted'] ?? false) !== true
            || ($role === 'runtime' && (($report[$role]['close_control_write_isolated'] ?? false) !== true
                || ($report[$role]['review_document_write_isolated'] ?? false) !== true
                || ($report[$role]['append_only_write_isolated'] ?? false) !== true))) {
            throw new DomainException('financial_gate_writer_identity_unverified');
        }
        return $role;
    }

    private function counter(mixed $raw): int
    {
        if (! is_int($raw) && ! is_string($raw)) {
            throw new DomainException('invalid_financial_counter');
        }
        $digits = (string) $raw;
        $max = (string) PHP_INT_MAX;
        if (! preg_match('/\A(?:0|[1-9][0-9]*)\z/', $digits)
            || strlen($digits) > strlen($max)
            || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            throw new DomainException('invalid_financial_counter');
        }
        return (int) $digits;
    }
}
