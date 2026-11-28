<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\FinancialCloseWriterPrivileges;
use Tests\TestCase;

final class FinancialCloseWriterPrivilegesTest extends TestCase
{
    public function test_only_third_identity_with_exact_close_control_grants_is_accepted(): void
    {
        $policy = app(FinancialCloseWriterPrivileges::class);
        $close = 'water_close@localhost';
        $runtime = 'water_runtime@localhost';
        $review = 'water_review@localhost';
        $suffix = " TO 'water_close'@'localhost'";
        $grants = array_map(static fn ($grant) => $grant.$suffix, [
            'GRANT USAGE ON *.*',
            "GRANT SELECT, LOCK TABLES ON \x60water\x60.*",
            "GRANT EXECUTE ON PROCEDURE \x60water\x60.\x60financial_read_trigger_metadata\x60",
            "GRANT UPDATE ON \x60water\x60.\x60financial_scopes\x60",
            "GRANT UPDATE ON \x60water\x60.\x60financial_periods\x60",
            "GRANT INSERT ON \x60water\x60.\x60financial_close_commands\x60",
            "GRANT INSERT ON \x60water\x60.\x60financial_period_closures\x60",
        ]);
        $check = fn (array $g, mixed $role = 'NONE') => $policy->evaluate('water', $close, $close, $runtime, $review, $g, $role)['accepted'];
        $this->assertTrue($check($grants));
        $this->assertTrue($check($grants, null));
        foreach (array_slice(array_keys($grants), 1) as $key) {
            $incomplete = $grants;
            unset($incomplete[$key]);
            $this->assertFalse($check($incomplete));
        }
        foreach ([
            "GRANT UPDATE ON \x60water\x60.*",
            "GRANT INSERT ON \x60water\x60.\x60financial_carry_terms\x60",
            "GRANT INSERT ON \x60water\x60.\x60treasury_postings\x60",
            "GRANT UPDATE ON \x60water\x60.\x60financial_close_commands\x60",
            "GRANT DELETE ON \x60water\x60.\x60financial_period_closures\x60",
            "GRANT INSERT ON \x60water\x60.\x60financial_periods\x60",
            "GRANT UPDATE ON \x60water\x60.\x60users\x60",
            "GRANT TRIGGER ON \x60water\x60.*",
            "GRANT EXECUTE ON PROCEDURE \x60water\x60.\x60other_routine\x60",
        ] as $excess) {
            $this->assertFalse($check(array_merge($grants, [$excess.$suffix])), $excess);
        }
        $this->assertFalse($check($grants, 'active_role'));
        $this->assertFalse($check(array_merge($grants, [$grants[3].' WITH GRANT OPTION'])));
        $this->assertFalse($policy->evaluate('water', $runtime, $close, $runtime, $review, $grants, 'NONE')['accepted']);
        $this->assertFalse($policy->evaluate('water', $close, $close, $runtime, 'water_close@%', $grants, 'NONE')['accepted']);
        $this->assertFalse($policy->evaluate('water', $close, $close, $runtime, $runtime, $grants, 'NONE')['accepted']);
    }
}
