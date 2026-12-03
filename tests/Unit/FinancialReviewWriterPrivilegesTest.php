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

    public function test_review_document_actions_bind_exact_fields_without_close_authority(): void
    {
        $doc=['due_on'=>'2026-12-10','reference'=>'QA document','document_hash'=>str_repeat('a',64)];
        foreach (\App\Services\FinancialReviewEndpoint::ACTIONS as $action) {
            $data=match($action) {
                'carry_liability_propose'=>$doc+['source_key'=>'liability:lot-1'],
                'carry_approve','recoverable_approve'=>['proposal_hash'=>str_repeat('b',64)],
                default=>$doc,
            };
            $intent=\App\Services\FinancialAdminActionProof::intent($action,1,$data);
            $this->assertSame(\App\Services\FinancialReviewEndpoint::PATH,$intent['path']);
            $this->assertSame(['action'=>$action,'id'=>1,'data'=>$data],$intent['body']);
            $this->assertSame([],$intent['authority']);
            $this->assertTrue($intent['review_worker']);
            try {
                \App\Services\FinancialAdminActionProof::intent($action,1,$data+['actor_id'=>9]);
                $this->fail('Caller actor override accepted.');
            } catch (\DomainException $e) {
                $this->assertSame('review_action_fields',$e->getMessage());
            }
        }
        $this->expectException(\DomainException::class);
        \App\Services\FinancialReviewEndpoint::intent('close_approve',1,[]);
    }

    public function test_isolated_admin_bridge_hides_unbridged_void_requests_resource(): void
    {
        $previous = config('database.financial_admin_bridge_worker');
        config(['database.financial_admin_bridge_worker' => true]);
        try {
            $this->assertFalse(\App\Filament\Resources\VoidRequests\VoidRequestResource::canViewAny());
        } finally {
            config(['database.financial_admin_bridge_worker' => $previous]);
        }
    }
}
