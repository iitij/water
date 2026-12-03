<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\FinancialNonWriterPrivileges;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Optional, dedicated staging API reader process. Never select a database
 * account using a request header or switch the default connection in a request.
 * Explicit read-route inventory; GET alone is not evidence of a read operation.
 * Login, refresh, general administration and writes require other processes.
 */
final class FinancialFrontReadBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('database.financial_front_read_worker') !== true) {
            return $next($request);
        }

        abort_unless(app()->environment(['testing', 'staging']), 503);
        abort_unless(! config('database.financial_close_worker') && ! config('database.financial_review_worker')
            && ! config('database.financial_http_write_worker'), 503);

        $path = $request->path();
        $allowed = in_array($path, ['api/me', 'api/user', 'api/transactions'], true)
            || preg_match('/\Aapi\/transactions\/[1-9][0-9]*\z/', $path) === 1;

        abort_unless($request->getRealMethod() === 'GET' && $request->method() === 'GET' && $allowed, 403);
        $identity = config('database.financial_front_read_identity');
        abort_unless(is_string($identity), 503);

        try {
            $report = app(FinancialNonWriterPrivileges::class)->inspect($identity, [
                config('database.financial_runtime_identity'),
                config('database.financial_review_worker_identity'),
                config('database.financial_close_worker_identity'),
            ], true);
        } catch (\Throwable) {
            abort(503);
        }
        abort_unless($report['accepted'] === true, 503);

        return $next($request);
    }
}
