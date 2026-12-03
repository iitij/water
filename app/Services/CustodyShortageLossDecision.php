<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\CashSession;
use App\Models\User;
use App\Support\CashCustodyAmounts as Cash;
use App\Support\CustodyShortageSettlementPolicy;
use App\Support\SignedMinor;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Staging-only full or residual loss classification documents. No cash posting, debt
 * recognition or final close authority. Recovery needs its own treasury source.
 */
final class CustodyShortageLossDecision
{
    public const PROPOSED = 'financial.custody_shortage_loss_proposed';
    public const APPROVED = 'financial.custody_shortage_loss_approved';

    public function propose(User $actor, int $sessionId, string $reason, string $evidence, DateTimeImmutable $now,?string $permit=null): array
    {
        $client=app(ReadingInvoiceAuthorityClient::class);
        if ($permit===null && $client->available() && !AuditEvent::query()->where('event',self::PROPOSED)
            ->where('entity_type','custody_shortage_loss')->where('entity_id',(string)$sessionId)->exists()) {
            $permit=$client->evidenceOperation($actor,'shortage_propose_loss',['id'=>$sessionId,'reason'=>$reason,'evidence'=>$evidence],(string)$sessionId,null);
        }
        return $this->proposeProcess($actor,$sessionId,$reason,$evidence,$now,$permit,null);
    }

    public function prepareProposal(User $actor,int $sessionId,string $reason,string $evidence,DateTimeImmutable $now): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $connection=app(RefundSourcePermitIssuer::class)->enter();
        return $this->proposeProcess($actor,$sessionId,$reason,$evidence,$now,null,$connection)['permit'];
    }

    private function proposeProcess(User $actor,int $sessionId,string $reason,string $evidence,DateTimeImmutable $now,
        ?string $permit,?int $verifier): array
    {
        $reason = trim($reason);
        $evidence = trim($evidence);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000
            || mb_strlen($evidence) < 10 || mb_strlen($evidence) > 2000) {
            throw new DomainException('shortage_loss_input');
        }
        return $this->execute($actor, $sessionId, $now, function ($actor, $source, $date, $recovery) use ($sessionId, $reason, $evidence,$permit,$verifier): array {
            if ($verifier!==null) app(RefundSourcePermitIssuer::class)->assertLocked($verifier);
            $intent = $source + ['prior_recovery' => $recovery, 'proposed_by' => (int) $actor->id, 'proposed_on' => $date,
                'reason' => $reason, 'evidence' => $evidence];
            $existing = $this->find(self::PROPOSED, $sessionId);
            if ($existing) {
                if ($verifier!==null) throw new DomainException('shortage_decision_permit_source_invalid');
                if (! $this->sameDocument($existing->after, $intent) || (int) $existing->actor_user_id !== (int) $actor->id) {
                    throw new DomainException('shortage_loss_proposal_conflict');
                }
                return ['created' => false, 'proposal_id' => (int) $existing->id, 'closure_authorized' => false];
            }
            if ($verifier!==null) return ['permit'=>FinancialCashControlRoutine::authorizeDecision(
                'propose_loss',$sessionId,(int)$actor->id,$intent,null,$verifier)];
            $row = $this->record(self::PROPOSED, $sessionId, $actor, $intent,null,$permit);
            return ['created' => true, 'proposal_id' => (int) $row->id, 'closure_authorized' => false];
        },$verifier);
    }

    public function approve(User $actor, int $sessionId, DateTimeImmutable $now,?string $permit=null): array
    {
        $client=app(ReadingInvoiceAuthorityClient::class);
        if ($permit===null && $client->available() && !AuditEvent::query()->where('event',self::APPROVED)
            ->where('entity_type','custody_shortage_loss')->where('entity_id',(string)$sessionId)->exists()) {
            $permit=$client->evidenceOperation($actor,'shortage_approve_loss',['id'=>$sessionId],(string)$sessionId,null);
        }
        return $this->approveProcess($actor,$sessionId,$now,$permit,null);
    }

    public function prepareApproval(User $actor,int $sessionId,DateTimeImmutable $now): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $connection=app(RefundSourcePermitIssuer::class)->enter();
        return $this->approveProcess($actor,$sessionId,$now,null,$connection)['permit'];
    }

    private function approveProcess(User $actor,int $sessionId,DateTimeImmutable $now,?string $permit,?int $verifier): array
    {
        return $this->execute($actor, $sessionId, $now, function ($actor, $source, $date, $recovery) use ($sessionId,$permit,$verifier): array {
            if ($verifier!==null) app(RefundSourcePermitIssuer::class)->assertLocked($verifier);
            $proposal = $this->find(self::PROPOSED, $sessionId);
            if (! $proposal || ! is_array($proposal->after)) throw new DomainException('shortage_loss_proposal_missing');
            $p = $proposal->after;
            foreach ($source as $key => $value) {
                if (($p[$key] ?? null) !== $value) throw new DomainException('shortage_loss_source_changed');
            }
            if (($p['proposed_by'] ?? null) !== (int) $proposal->actor_user_id
                || ($p['proposed_on'] ?? '') > $date
                || (int) $proposal->actor_user_id === (int) $actor->id) {
                throw new DomainException('shortage_loss_independence');
            }
            if (! $this->sameDocument($p['prior_recovery'] ?? null, $recovery)) throw new DomainException('shortage_loss_recovery_changed');
            $amount = SignedMinor::subtract($source['shortage_minor'], $recovery['recovered_minor'] ?? 0);
            $hash = $this->decisionHash($source, $p, $recovery);
            $event = ['source' => 'loss:'.$sessionId, 'minor' => $amount,
                'kind' => 'confirmed_loss', 'treasury_minor' => 0, 'proposed_by' => $p['proposed_by'],
                'approved_by' => (int) $actor->id, 'collector_id' => $source['collector_id'], 'evidence_hash' => $hash];
            $result = app(CustodyShortageSettlementPolicy::class)->reconcile($amount, [$event]);
            $decision = $event + ['proposal_id' => (int) $proposal->id, 'approved_on' => $date];
            $existing = $this->find(self::APPROVED, $sessionId);
            if ($existing && (! $this->sameDocument($existing->after, $decision) || (int) $existing->actor_user_id !== (int) $actor->id)) {
                throw new DomainException('shortage_loss_decision_conflict');
            }
            $preimage = [$source, $p['proposed_by'], $p['proposed_on'], $p['reason'], $p['evidence']];
            if ($recovery !== null) $preimage[] = $recovery;
            if ($verifier!==null) {
                if ($existing!==null) throw new DomainException('shortage_decision_permit_source_invalid');
                return ['permit'=>FinancialCashControlRoutine::authorizeDecision('approve_loss',$sessionId,
                    (int)$actor->id,$decision,null,$verifier)];
            }
            $row = $existing ?? $this->record(self::APPROVED, $sessionId, $actor, $decision, $preimage,$permit);
            return ['created' => $existing === null, 'decision_id' => (int) $row->id,
                'source_coverage_verified' => false] + $result;
        },$verifier);
    }

    /** Rebuild the decision from the protected documents at a local cutoff.
     * Only use after independent verification of original collection/count sources.
     */
    public function verifiedThrough(CashSession $session, AuditEvent $count, int $shortage, string $next, ?array $recovery = null): ?array
    {
        if (DB::transactionLevel() <= 0 || ! app(CustodyShortageDecisionProtection::class)->active()
                || ! app(CustodyShortagePeriodProtection::class)->active()) {
            throw new DomainException('shortage_loss_protection_required');
        }
        $id = (int) $session->id;
        $until = (new DateTimeImmutable($next, new DateTimeZone('Asia/Aden')))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $decision = $this->find(self::APPROVED, $id);
        if (! $decision || $decision->getRawOriginal('occurred_at') >= $until) return null;
        $proposal = $this->find(self::PROPOSED, $id);
        $source = ['session_id' => $id, 'collector_id' => (int) $session->user_id,
            'count_approval_id' => (int) $count->id, 'shortage_minor' => $shortage];
        $p = $proposal?->after;
        $d = $decision->after;
        if (! is_array($p) || ! is_array($d) || $proposal->getRawOriginal('occurred_at') < $count->getRawOriginal('occurred_at')
            || $proposal->getRawOriginal('occurred_at') > $decision->getRawOriginal('occurred_at')
            || $proposal->source !== 'internal' || $decision->source !== 'internal'
            || ($p['proposed_by'] ?? null) !== (int) $proposal->actor_user_id
            || ! is_string($p['reason'] ?? null) || mb_strlen($p['reason']) < 10 || mb_strlen($p['reason']) > 1000
            || ! is_string($p['evidence'] ?? null) || mb_strlen($p['evidence']) < 10 || mb_strlen($p['evidence']) > 2000) {
            throw new DomainException('shortage_loss_document_mismatch');
        }
        foreach ($source as $key => $value) {
            if (($p[$key] ?? null) !== $value) throw new DomainException('shortage_loss_source_changed');
        }
        $local = static fn (AuditEvent $row) => (new DateTimeImmutable($row->getRawOriginal('occurred_at'), new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d');
        if (($p['proposed_on'] ?? null) !== $local($proposal) || ($d['approved_on'] ?? null) !== $local($decision)
            || (int) $proposal->actor_user_id === $source['collector_id']) {
            throw new DomainException('shortage_loss_document_mismatch');
        }
        if (! $this->sameDocument($p['prior_recovery'] ?? null, $recovery)
            || ($recovery !== null && $recovery['effective_on'] > $p['proposed_on'])) {
            throw new DomainException('shortage_loss_recovery_changed');
        }
        $amount = SignedMinor::subtract($shortage, $recovery['recovered_minor'] ?? 0);
        $hash = $this->decisionHash($source, $p, $recovery);
        $event = ['source' => 'loss:'.$id, 'minor' => $amount, 'kind' => 'confirmed_loss', 'treasury_minor' => 0,
            'proposed_by' => $p['proposed_by'], 'approved_by' => (int) $decision->actor_user_id,
            'collector_id' => $source['collector_id'], 'evidence_hash' => $hash];
        $expectedDecision = $event + ['proposal_id' => (int) $proposal->id, 'approved_on' => $local($decision)];
        ksort($expectedDecision);
        ksort($d);
        if ($d !== $expectedDecision) {
            throw new DomainException('shortage_loss_document_mismatch');
        }
        $result = app(CustodyShortageSettlementPolicy::class)->reconcile($amount, [$event]);
        return ['decision_id' => (int) $decision->id, 'approved_on' => $local($decision), 'evidence_hash' => $hash] + $result;
    }

    private function permitGate(string $date,DateTimeImmutable $now,?int $verifier,callable $work): array
    {
        if ($verifier!==null && DB::transactionLevel()===1) {
            app(RefundSourcePermitIssuer::class)->assertLocked($verifier);
            $context=FinancialWriteGate::currentContext();
            if ($context['scope']!=='water' || $context['effective_on']!==$date) throw new DomainException('settlement_permit_context');
            return $work($context);
        }
        return app(FinancialWriteGate::class)->withinOpenPeriod('water',$date,$now,$work);
    }

    public function prepareWithinVerifierGate(User $actor,string $operation,array $a,int $connection): string
    {
        app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        FinancialWriteGate::currentContext();
        $now=now()->toDateTimeImmutable();
        $result=match($operation) {
            'shortage_propose_loss'=>$this->proposeProcess($actor,$a['id'],$a['reason'],$a['evidence'],$now,null,$connection),
            'shortage_approve_loss'=>$this->approveProcess($actor,$a['id'],$now,null,$connection),
            default=>throw new DomainException('shortage_loss_permit_operation'),
        };
        return $result['permit']??throw new DomainException('shortage_loss_permit_source_invalid');
    }

    private function execute(User $actor, int $sessionId, DateTimeImmutable $now, callable $action,?int $verifier=null): array
    {
        CompletedCashRefundRequest::authenticated($actor);
        abort_unless(app()->environment(['testing', 'staging']), 503);
        $date = $now->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d');
        return $this->permitGate($date,$now,$verifier, function () use ($actor, $sessionId, $date, $action): array {
            if (! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()
                || ! app(CustodyShortageDecisionProtection::class)->active()
                || ! app(CustodyShortagePeriodProtection::class)->active()) {
                throw new DomainException('shortage_loss_protection_required');
            }
            $actor = FinancialActorBoundary::lock($actor);
            CompletedCashRefundRequest::authenticated($actor);
            $actor->setRelation('roles', $actor->roles()->lockForUpdate()->get());
            app(TreasuryRegisterService::class)->authorize($actor);
            $session = CashSession::query()->lockForUpdate()->findOrFail($sessionId);
            abort_if((int) $session->user_id === (int) $actor->id, 403);
            $recovery = null;
            $proposals = CustodyShortageRecoveryProposal::forSession($sessionId)->lockForUpdate()->get();
            foreach ($proposals as $proposal) {
                if (! DB::table('custody_shortage_recoveries')->where('proposal_id', $proposal->id)->lockForUpdate()->first()) {
                    throw new DomainException('shortage_loss_recovery_conflict');
                }
            }
            if ($proposals->isNotEmpty()
                || DB::table('custody_shortage_recoveries')->where('cash_session_id', $sessionId)->lockForUpdate()->first()) {
                $next = (new DateTimeImmutable($date, new DateTimeZone('Asia/Aden')))->modify('+1 day')->format('Y-m-d');
                $recovery = app(FinancialOutstandingPeriodEvidence::class)->verifiedPriorRecovery($session, $next);
                if ($recovery === null) throw new DomainException('shortage_loss_recovery_conflict');
            }
            $driver = $session->getConnection()->getDriverName();
            $expected = Cash::stored($session->getRawOriginal('expected_amount'), $driver, nullable: true);
            $counted = Cash::stored($session->getRawOriginal('counted_amount'), $driver, nullable: true);
            $variance = Cash::stored($session->getRawOriginal('variance_amount'), $driver, signed: true, nullable: true);
            $approval = AuditEvent::query()->where('event', 'cash_session.approved')->where('entity_type', CashSession::class)
                ->where('entity_id', (string) $sessionId)->lockForUpdate()->first();
            if (! $session->isApproved() || $session->settlement_basis !== 'physical_cash'
                || $expected === null || $counted === null || $variance === null || $variance >= 0
                || ! Cash::consistent($counted, $expected, $variance) || ! $approval
                || ! $session->approved_at || $session->approved_at->toDateString() > $date
                || (int) $session->approved_by <= 0 || (int) $session->approved_by === (int) $session->user_id
                || (int) $approval->actor_user_id !== (int) $session->approved_by
                || ($approval->after['expected_amount'] ?? null) !== SignedMinor::decimal($expected)
                || ($approval->after['counted_amount'] ?? null) !== SignedMinor::decimal($counted)
                || ($approval->after['variance_amount'] ?? null) !== SignedMinor::decimal($variance)) {
                throw new DomainException('shortage_loss_original_count_unverified');
            }
            $shortage = SignedMinor::negate($variance);
            if (($recovery['recovered_minor'] ?? 0) >= $shortage) throw new DomainException('shortage_loss_recovery_conflict');
            // An approved count is not sufficient evidence of a real shortage.
            // Revalidate registered funding, collections and reversals before
            // recording either a proposal or an independent loss approval.
            $source = ['session_id' => $sessionId, 'collector_id' => (int) $session->user_id,
                'count_approval_id' => (int) $approval->id, 'shortage_minor' => $shortage];
            $next = (new DateTimeImmutable($date, new DateTimeZone('Asia/Aden')))->modify('+1 day')->format('Y-m-d');
            $verified = app(FinancialOutstandingPeriodEvidence::class)->verifiedShortageSource($session, $next);
            foreach ($source as $key => $value) {
                if (($verified[$key] ?? null) !== $value) {
                    throw new DomainException('shortage_loss_original_source_unverified');
                }
            }
            return $action($actor, $source, $date, $recovery);
        });
    }

    private function sameDocument(mixed $stored, ?array $expected): bool
    {
        if ($expected === null) return $stored === null;
        if (! is_array($stored)) return false;
        $canonical = static function (array $value) use (&$canonical): array {
            if (! array_is_list($value)) ksort($value);
            foreach ($value as &$item) {
                if (is_array($item)) $item = $canonical($item);
            }
            return $value;
        };
        return $canonical($stored) === $canonical($expected);
    }

    private function decisionHash(array $source, array $proposal, ?array $recovery): string
    {
        $payload = [$source, $proposal['proposed_by'], $proposal['proposed_on'], $proposal['reason'], $proposal['evidence']];
        if ($recovery !== null) $payload[] = $recovery;
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function find(string $event, int $id): ?AuditEvent
    {
        return AuditEvent::query()->where('event', $event)->where('entity_type', 'custody_shortage_loss')
            ->where('entity_id', (string) $id)->lockForUpdate()->first();
    }

    private function record(string $event, int $id, User $actor, array $payload, ?array $preimage = null,?string $permit=null): AuditEvent
    {
        if (FinancialCashControlRoutine::enabled()) {
            if ($event === self::PROPOSED) {
                $binding = ['prior_recovery' => $payload['prior_recovery'],
                    'reason' => $payload['reason'], 'evidence' => $payload['evidence']];
                $kind = 'propose_loss';
            } else {
                if ($preimage === null) throw new DomainException('shortage_loss_document_mismatch');
                $binding = ['payload' => json_encode($preimage, JSON_THROW_ON_ERROR)];
                $kind = 'approve_loss';
            }
            $authority=FinancialCashControlRoutine::authorizeDecision($kind,$id,(int)$actor->id,$payload,$permit,null);
            $row = app(FinancialCashControlRoutine::class)->shortageLoss($kind, $id, (int) $actor->id, $binding,$permit,$authority);
            if (! $this->sameDocument($row->after, $payload)) {
                throw new DomainException('shortage_loss_document_mismatch');
            }
        } else {
            $row = app(AuditLogger::class)->recordRequired($event, ['entity_type' => 'custody_shortage_loss',
                'entity_id' => $id, 'actor_user_id' => (int) $actor->id, 'after' => $payload, 'source' => 'internal']);
        }
        FinancialWriteGate::recordShortageDocument($row);
        return $row;
    }
}
