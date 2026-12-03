<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Central fail-closed policy for candidate entrypoints that retain a legacy
 * path only in isolated test/local environments before the financial scope
 * has been provisioned.
 */
final class FinancialCandidateEntryPolicy
{
    public static function legacyFallbackAllowed(string $environment, bool $candidate, bool $scopeExists): bool
    {
        return ! $candidate && ! $scopeExists && in_array($environment, ['testing', 'local'], true);
    }

    /**
     * Return true only when a caller may use its legacy implementation.
     * In every other case the financial scope must exist and the caller must
     * continue through its candidate gate; a missing scope is never a signal
     * to fall back to ordinary financial writes in staging/production.
     */
    public static function useLegacyFallback(string $flag, bool $forceCandidate = false): bool
    {
        $candidate = $forceCandidate
            || config('database.financial_http_write_worker') === true
            || config('financial_candidate.'.$flag) === true;
        $scopeExists = DB::table('financial_scopes')->where('scope_key', 'water')->exists();

        if (self::legacyFallbackAllowed(app()->environment(), $candidate, $scopeExists)) {
            return true;
        }

        if (! $scopeExists) {
            throw new ConflictHttpException('financial_scope_not_configured');
        }

        return false;
    }
}
