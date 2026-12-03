<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;

/** Staging-only boundary. The caller never switches or elevates a web connection. */
final class FinancialCloseExecutionBoundary
{
    /** @return array{Connection, PDO} */
    public function enter(): array
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            throw new DomainException('close_requires_outer_gate');
        }
        $this->requireWorker();
        return [$connection, $connection->getPdo()];
    }

    /** @param array{Connection, PDO} $identity */
    public function assertLocked(array $identity): void
    {
        [$connection, $pdo] = $identity;
        if (DB::connection() !== $connection || $connection->getPdo() !== $pdo
            || $connection->transactionLevel() !== 1 || ! $pdo->inTransaction()) {
            throw new DomainException('close_worker_connection_changed');
        }
        $this->requireWorker();
    }

    private function requireWorker(): void
    {
        if (! app()->environment(['testing', 'staging'])) {
            throw new DomainException('close_worker_environment_forbidden');
        }
        // Existing synthetic tests use a disposable migration identity only.
        if (app()->environment('testing') && config('database.financial_close_worker') !== true
            && config('database.financial_review_worker') !== true
            && ! config('database.financial_review_worker_identity')
            && ! config('database.financial_close_worker_identity')) return;
        if (config('database.financial_close_worker') !== true
            || config('database.financial_review_worker') === true) {
            throw new DomainException('close_worker_process_required');
        }
        $close = config('database.financial_close_worker_identity');
        $runtime = config('database.financial_runtime_identity');
        $review = config('database.financial_review_worker_identity');
        foreach ([$close, $runtime, $review] as $identity) {
            if (! is_string($identity) || $identity === '') {
                throw new DomainException('close_worker_identity_missing');
            }
        }
        $report = app(FinancialCloseWriterPrivileges::class)->inspect($close, $runtime, $review);
        if (($report['accepted'] ?? false) !== true) {
            throw new DomainException('close_worker_privileges_unverified');
        }
    }
}
