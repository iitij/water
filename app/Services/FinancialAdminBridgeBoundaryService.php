<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

/** The admin pilot has read-only SQL privileges and its own file sessions.
 * Signing credentials belong only to the separately deployed admin process. */
final class FinancialAdminBridgeBoundaryService
{
    public function verify(): void
    {
        if (!app()->environment(['testing','staging']) || config('database.financial_admin_bridge_worker')!==true
            || config('session.driver')!=='file' || config('session.secure')!==true || config('session.http_only')!==true
            || config('session.domain')!==null || config('cache.default')!=='file'
            || DB::transactionLevel()!==0) throw new DomainException('admin_bridge_process_context');
        $identity=config('database.financial_admin_bridge_identity');
        $writers=[config('database.financial_runtime_identity'),config('database.financial_review_worker_identity'),
            config('database.financial_close_worker_identity')];
        $others=[config('database.financial_refund_verifier_identity'),config('database.financial_bank_authorizer_identity'),
            config('database.financial_bank_executor_identity')];
        if (!is_string($identity) || !preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/',$identity))
            throw new DomainException('admin_bridge_identity');
        foreach ($others as $other) {
            if (is_string($other) && $other!=='' && explode('@',$other,2)[0]===explode('@',$identity,2)[0])
                throw new DomainException('admin_bridge_identity');
        }
        $report=app(FinancialNonWriterPrivileges::class)->inspect($identity,$writers);
        if ($report['accepted']!==true) throw new DomainException('admin_bridge_privileges');
    }
}
