<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Common HTTP process admission. Once financial identities are configured,
 * a general HTTP process must not dispatch requests on an unspecified role.
 * Review admits only its signed document endpoint; close remains HTTP-disabled.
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
            'admin_bridge' => config('database.financial_admin_bridge_worker') === true,
            'review' => config('database.financial_review_worker') === true,
            'close' => config('database.financial_close_worker') === true,
        ];
        $selected = array_keys(array_filter($roles));
        $bound = false;
        foreach (['financial_runtime_identity', 'financial_review_worker_identity',
            'financial_close_worker_identity', 'financial_bank_authorizer_identity', 'financial_bank_executor_identity', 'financial_reader_identity',
            'financial_front_read_identity', 'financial_refund_verifier_identity','financial_admin_bridge_identity'] as $key) {
            $value = config('database.'.$key);
            if ($value !== null && $value !== '') $bound = true;
        }
        // Existing unbound local/legacy operation is not a claim of isolation.
        // Disposable tests can opt in to the exact deployed role contract.
        $enforce = ! app()->environment('testing')
            || config('database.financial_test_http_process_boundary') === true;
        if (count($selected) > 1 || in_array('close', $selected, true)) {
            abort(503);
        }
        if (!$roles['admin_bridge'] && config('financial_candidate.admin_action_secret_key')!==null) abort(503);
        if ($roles['review']) {
            abort_unless($request->path()===\App\Services\FinancialReviewEndpoint::PATH,503);
            return app(\App\Services\FinancialReviewEndpoint::class)->respond($request);
        }
        abort_if($request->path()===\App\Services\FinancialReviewEndpoint::PATH,403);
        if ($roles['refund_verifier']) {
            // The independent verifier never dispatches the general API
            // or activity-writing authentication middleware.
            abort_unless($request->path()===\App\Services\ReadingInvoiceAuthorityEndpoint::PATH,503);
            return app(\App\Services\ReadingInvoiceAuthorityEndpoint::class)->respond($request);
        }
        abort_if($request->path()===\App\Services\ReadingInvoiceAuthorityEndpoint::PATH,403);
        if ($bound && $enforce && $selected === []) abort(503);

        if ($roles['admin_bridge']) return app(FinancialAdminBridgeBoundary::class)->handle($request,$next);
        if ($roles['bank_import']) app(\App\Services\FinancialBankImportBoundary::class)->admit($request);
        return $next($request);
    }
}
