<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Common HTTP process admission. Once financial identities are configured,
 * a general HTTP process must not dispatch requests on an unspecified role.
 * Review and close processes have no public HTTP entrypoint in this candidate.
 * The downstream role-specific middleware still checks actual DB grants,
 * the route inventory and the authenticated controller's existing policies.
 */
final class FinancialHttpProcessBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        $roles = [
            'refund_verifier' => config('database.financial_refund_verifier_worker') === true,
            'bank_import' => config('database.financial_bank_import_worker') === true,
            'reader' => config('database.financial_front_read_worker') === true,
            'runtime' => config('database.financial_http_write_worker') === true,
            'review' => config('database.financial_review_worker') === true,
            'close' => config('database.financial_close_worker') === true,
        ];
        $selected = array_keys(array_filter($roles));
        $privatePermit = \App\Services\RefundPermitTransport::isPrivatePath($request->path());
        if ($privatePermit || $roles['refund_verifier']) {
            abort_unless($selected === ['refund_verifier'] && $privatePermit, 403);
            app(\App\Services\RefundPermitTransport::class)->admit($request);
            return $next($request);
        }
        $bound = false;
        foreach (['financial_runtime_identity', 'financial_review_worker_identity',
            'financial_close_worker_identity', 'financial_bank_authorizer_identity', 'financial_bank_executor_identity', 'financial_reader_identity',
            'financial_front_read_identity', 'financial_refund_verifier_identity'] as $key) {
            $value = config('database.'.$key);
            if ($value !== null && $value !== '') $bound = true;
        }
        // Existing unbound local/legacy operation is not a claim of isolation.
        // Disposable tests can opt in to the exact deployed role contract.
        $enforce = ! app()->environment('testing')
            || config('database.financial_test_http_process_boundary') === true;
        if (count($selected) > 1 || in_array('review', $selected, true)
            || in_array('close', $selected, true)) {
            abort(503);
        }
        if ($bound && $enforce && $selected === []) abort(503);

        if ($roles['bank_import']) app(\App\Services\FinancialBankImportBoundary::class)->admit($request);
        return $next($request);
    }
}
