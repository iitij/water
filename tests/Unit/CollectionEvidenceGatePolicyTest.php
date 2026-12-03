<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\FinancialCandidateEntryPolicy;
use PHPUnit\Framework\TestCase;

final class CollectionEvidenceGatePolicyTest extends TestCase
{
    public function test_legacy_unbound_collection_writes_are_limited_to_testing_and_local(): void
    {
        foreach (['testing', 'local'] as $environment) {
            self::assertTrue(FinancialCandidateEntryPolicy::legacyFallbackAllowed($environment, false, false));
        }

        foreach (['staging', 'production', 'production-like'] as $environment) {
            self::assertFalse(FinancialCandidateEntryPolicy::legacyFallbackAllowed($environment, false, false));
        }
    }

    public function test_legacy_fallback_is_never_used_when_candidate_or_scope_is_present(): void
    {
        self::assertFalse(FinancialCandidateEntryPolicy::legacyFallbackAllowed('testing', true, false));
        self::assertFalse(FinancialCandidateEntryPolicy::legacyFallbackAllowed('local', true, false));
        self::assertFalse(FinancialCandidateEntryPolicy::legacyFallbackAllowed('testing', false, true));
        self::assertFalse(FinancialCandidateEntryPolicy::legacyFallbackAllowed('local', false, true));
        self::assertFalse(FinancialCandidateEntryPolicy::legacyFallbackAllowed('production', true, true));
    }
}
