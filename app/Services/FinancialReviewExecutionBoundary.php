<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Staging review entry-point boundary. The process must already have its
 * restricted default connection; never elevate or switch an ordinary web PDO.
 * Authentication and source validation remain in the business writers.
 */
final class FinancialReviewExecutionBoundary
{
    public function enter(): int
    {
        if (DB::transactionLevel() !== 0) {
            throw new DomainException('review_worker_transaction_must_begin_at_gate');
        }
        $this->requireWorker();
        return spl_object_id(DB::connection()->getPdo());
    }

    public function assertLocked(int $connection): void
    {
        if (DB::transactionLevel() !== 1 || spl_object_id(DB::connection()->getPdo()) !== $connection) {
            throw new DomainException('review_worker_connection_changed');
        }
        FinancialWriteGate::currentContext();
        $this->requireWorker();
    }

    private function requireWorker(): void
    {
        if (! app()->environment(['testing', 'staging'])) {
            throw new DomainException('review_worker_environment_forbidden');
        }
        // Existing disposable integration fixtures use a migration account.
        // No staging or production process is allowed to use this exception.
        if (app()->environment('testing') && config('database.financial_review_worker') !== true
            && config('database.financial_close_worker') !== true
            && ! config('database.financial_review_worker_identity')
            && ! config('database.financial_close_worker_identity')) return;

        if (config('database.financial_review_worker') !== true
            || config('database.financial_close_worker') === true) {
            throw new DomainException('review_worker_process_required');
        }
        $worker = config('database.financial_review_worker_identity');
        $runtime = config('database.financial_runtime_identity');
        if (! is_string($worker) || ! is_string($runtime) || $worker === '' || $runtime === '') {
            throw new DomainException('review_worker_identity_missing');
        }
        $report = app(FinancialReviewWriterPrivileges::class)->inspect($worker, $runtime);
        if (($report['accepted'] ?? false) !== true) {
            throw new DomainException('review_worker_privileges_unverified');
        }
    }
}
