<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\FinancialWriterCoverageDiagnostic;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Dedicated prospective HTTP receipt process. Never falls back to an
 * uninitialized financial scope or switches connections on behalf of a caller.
 * This inventory is limited to reviewed receipt, reversal, reading issuance and treasury routes. */
final class FinancialHttpWriteBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('database.financial_http_write_worker') !== true) {
            return $next($request);
        }

        abort_unless(app()->environment(['testing', 'staging']), 503);
        abort_unless(! config('database.financial_close_worker')
            && ! config('database.financial_review_worker')
            && ! config('database.financial_front_read_worker'), 503);

        $path = $request->path();
        $allowed = in_array($path, ['api/payments', 'api/invoices/pay', 'api/cash-sessions', 'api/subscribers',
            'api/meters', 'api/readings', 'api/readings/sync-batch', 'api/readings/bulk-invoice', 'api/readings/bulk-issue-invoices',
            'api/treasury/accounts', 'api/treasury/transfers', 'api/late-receipt-reviews', 'api/noncash-claims'], true)
            || preg_match('/\Aapi\/meters\/[1-9][0-9]*\/replace\z/', $path) === 1
            || preg_match('/\Aapi\/subscribers\/[1-9][0-9]*\/collect-payment\z/', $path) === 1
            || preg_match('/\Aapi\/invoices\/[1-9][0-9]*\/(?:pay|cancel)\z/', $path) === 1
            || preg_match('/\Aapi\/payments\/[1-9][0-9]*\/(?:void|void-decision|refund|transfer-account)\z/', $path) === 1
            // Only the independently authorized incident-document lifecycle
            // and signed batch execution. Old direct approval/posting paths
            // are deliberately excluded from this financial HTTP identity.
            || preg_match('/\Aapi\/payments\/[1-9][0-9]*\/completed-cash-refund-requests\z/', $path) === 1
            || preg_match('/\Aapi\/completed-cash-refund-requests\/[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\/(?:close|resolution-proposal|resolution-document|resolution-document-review|resolution-source-attestation)\z/', $path) === 1
            || in_array($path, ['api/completed-cash-refund-settlements/renew', 'api/completed-cash-refund-settlements/settle'], true)
            || preg_match('/\Aapi\/treasury\/accounts\/[1-9][0-9]*\/fund-collector\z/', $path) === 1
            || preg_match('/\Aapi\/treasury\/accounts\/[1-9][0-9]*\/held-release-(?:proposals|withdrawals|activations)\z/', $path) === 1
            || preg_match('/\Aapi\/treasury\/held-cash-liabilities\/[1-9][0-9]*\/assignments\z/', $path) === 1
            || in_array($path, ['api/treasury/held-cash/payout-authorizations','api/treasury/held-cash/payout-cancellations',
                'api/treasury/held-cash/payouts','api/treasury/held-cash/credits'],true)
            || preg_match('/\Aapi\/treasury\/transfers\/[1-9][0-9]*\/receive\z/', $path) === 1
            || preg_match('/\Aapi\/cash-sessions\/[1-9][0-9]*\/(?:close|approve|handovers)\z/', $path) === 1
            || preg_match('/\Aapi\/treasury\/accounts\/[1-9][0-9]*\/cash-counts\z/', $path) === 1
            || preg_match('/\Aapi\/treasury\/cash-counts\/[1-9][0-9]*\/(?:review|adjustment)\z/', $path) === 1
            || preg_match('/\Aapi\/cash-sessions\/[1-9][0-9]*\/shortage\/(?:recovery-proposals|recovery-approval|loss-proposal|loss-approval)\z/', $path) === 1
            || preg_match('/\Aapi\/noncash-claims\/[1-9][0-9]*\/(?:clear|reject)\z/', $path) === 1
            || preg_match('/\Aapi\/late-receipt-reviews\/[1-9][0-9]*\/(?:decide|clear-cash|clear-bank)\z/', $path) === 1
            || preg_match('/\Aapi\/treasury\/accounts\/[1-9][0-9]*\/bank-statements\z/', $path) === 1
            || preg_match('/\Aapi\/treasury\/bank-statements\/[1-9][0-9]*\/(?:fees|matches)\z/', $path) === 1;
        abort_unless($request->getRealMethod() === 'POST' && $request->method() === 'POST' && $allowed, 403);

        try {
            $report = app(FinancialWriterCoverageDiagnostic::class)->inspectConnectionPrivileges();
            $runtime = $report['runtime'];
            $verified = DB::transactionLevel() === 0 && $report['observed_role'] === 'runtime'
                && ($runtime['accepted'] ?? false) === true
                && ($runtime['close_control_write_isolated'] ?? false) === true
                && ($runtime['review_document_write_isolated'] ?? false) === true
                && ($runtime['authority_write_isolated'] ?? false) === true
                && ($runtime['append_only_write_isolated'] ?? false) === true
                && DB::table('financial_scopes')->where('scope_key', 'water')->where('mode', 'ACTIVE')->exists();
        } catch (\Throwable) {
            abort(503);
        }
        abort_unless($verified, 503);
        return $next($request);
    }
}
