<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\FinancialReviewWriterPrivileges;
use Tests\TestCase;

final class FinancialReviewWriterPrivilegesTest extends TestCase
{
    public function test_only_distinct_review_worker_with_exact_document_insert_grants_is_accepted(): void
    {
        $policy = app(FinancialReviewWriterPrivileges::class);
        $identity = 'water_review@localhost';
        $runtime = 'water_runtime@localhost';
        $suffix = " TO 'water_review'@'localhost'";
        $grants = ["GRANT USAGE ON *.*".$suffix,
            "GRANT SELECT ON \x60water\x60.*".$suffix,
            "GRANT LOCK TABLES ON \x60water\x60.*".$suffix,
            "GRANT EXECUTE ON PROCEDURE \x60water\x60.\x60financial_read_trigger_metadata\x60".$suffix];
        foreach (['financial_carry_terms', 'financial_carry_reviews',
            'custody_recoverable_proposals', 'custody_recoverable_approvals'] as $table) {
            $grants[] = "GRANT INSERT ON \x60water\x60.\x60{$table}\x60".$suffix;
        }
        $this->assertTrue($policy->evaluate('water', $identity, $identity, $runtime, $grants, 'NONE')['accepted']);
        $this->assertTrue($policy->evaluate('water', $identity, $identity, $runtime, $grants, null)['accepted']);
        foreach ([
            'GRANT INSERT ON water.*',
            "GRANT UPDATE ON \x60water\x60.\x60financial_carry_terms\x60",
            "GRANT DELETE ON \x60water\x60.\x60custody_recoverable_approvals\x60",
            "GRANT INSERT ON \x60water\x60.\x60treasury_postings\x60",
            "GRANT UPDATE ON \x60water\x60.\x60financial_scopes\x60",
            "GRANT INSERT ON \x60water\x60.\x60users\x60",
            "GRANT TRIGGER ON \x60water\x60.*",
            "GRANT EXECUTE ON PROCEDURE \x60water\x60.\x60other_routine\x60",
        ] as $excess) {
            $this->assertFalse($policy->evaluate('water', $identity, $identity, $runtime,
                array_merge($grants, [$excess.$suffix]), 'NONE')['accepted'], $excess);
        }
        foreach ([1, 2, 3, 4, 5, 6, 7] as $index) {
            $incomplete = $grants;
            unset($incomplete[$index]);
            $this->assertFalse($policy->evaluate('water', $identity, $identity, $runtime, $incomplete, 'NONE')['accepted']);
        }
        $this->assertFalse($policy->evaluate('water', $runtime, $identity, $runtime, $grants, 'NONE')['accepted']);
        $this->assertFalse($policy->evaluate('water', $identity, $identity, $identity, $grants, 'NONE')['accepted']);
        $this->assertFalse($policy->evaluate('water', $identity, $identity, 'water_review@%', $grants, 'NONE')['accepted']);
        $this->assertFalse($policy->evaluate('water', $identity, $identity, $runtime, $grants, 'active_role')['accepted']);
        $this->assertFalse($policy->evaluate('water', $identity, $identity, $runtime,
            array_merge($grants, [$grants[4].' WITH GRANT OPTION']), 'NONE')['accepted']);
    }
}
