<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\CashSession;
use App\Models\User;
use App\Support\CustodyShortageSettlementPolicy;
use App\Support\SignedMinor;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Candidate one-time full or partial recovery. One physical inflow and its immutable source
 * must commit together with the registry. No subscriber credit or debt. */
final class CustodyShortageRecoveryWriter
{
    public function approve(User $actor, int $sessionId, DateTimeImmutable $now, ?string $operationUuid = null,
        ?string $permit = null): array
    {
        if ($operationUuid!==null) $permit=app(ReadingInvoiceAuthorityClient::class)->forNewOperation($actor,'custody_shortage_recovery',[
            'id'=>$sessionId,'uuid'=>$operationUuid],$permit);
        return $this->process($actor,$sessionId,$now,$operationUuid,$permit,null);
    }

    public function prepare(User $actor,int $sessionId,DateTimeImmutable $now,string $operationUuid): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $connection=app(RefundSourcePermitIssuer::class)->enter();
        return $this->process($actor,$sessionId,$now,$operationUuid,null,$connection)['permit'];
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

    public function prepareWithinVerifierGate(User $actor,array $a,int $connection): string
    {
        app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        FinancialWriteGate::currentContext();
        return $this->process($actor,$a['id'],now()->toDateTimeImmutable(),$a['uuid'],null,$connection)['permit']
            ??throw new DomainException('shortage_recovery_permit_source_invalid');
    }

    private function process(User $actor,int $sessionId,DateTimeImmutable $now,?string $operationUuid,
        ?string $permit,?int $verifier): array
    {
        CompletedCashRefundRequest::authenticated($actor);
        abort_unless(app()->environment(['testing', 'staging']), 503);
        $local = $now->setTimezone(new DateTimeZone('Asia/Aden'));
        return $this->permitGate($local->format('Y-m-d'),$now,$verifier,
            function (array $context) use ($actor, $sessionId, $now, $local, $operationUuid,$permit,$verifier): array {
                if ($verifier!==null) app(RefundSourcePermitIssuer::class)->assertLocked($verifier);
                $bound=FinancialCashControlRoutine::enabled();
                app(TreasuryFinancialWriteProtection::class)->requireActive();
                $this->need(DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first() !== null
                    && app(CustodyShortageRecoveryProposalProtection::class)->active()
                    && app(CustodyShortageRecoveryProtection::class)->active()
                    && app(CustodyShortagePeriodProtection::class)->active(), 'shortage_recovery_protection_required');
                $actor = FinancialActorBoundary::lock($actor);
                CompletedCashRefundRequest::authenticated($actor);
                $actor->setRelation('roles', $actor->roles()->lockForUpdate()->get());
                app(TreasuryRegisterService::class)->authorize($actor);
                $session = CashSession::query()->lockForUpdate()->findOrFail($sessionId);
                $proposals = CustodyShortageRecoveryProposal::forSession($sessionId)->orderBy('id')->lockForUpdate()->get();
                if ($operationUuid === null && $proposals->count() > 1) throw new DomainException('shortage_recovery_uuid_required');
                $proposal = $operationUuid === null ? $proposals->first() : $proposals->first(
                    fn ($row) => ($row->after['operation_uuid'] ?? null) === $operationUuid);
                $this->need($proposal !== null && $proposal->source === 'internal' && is_array($proposal->after),
                    'shortage_recovery_proposal_missing');
                $p = $proposal->after;
                $this->need(is_string($p['operation_uuid'] ?? null) && CustodyShortageRecoveryProposal::matchesIdentity($proposal, $sessionId, $p['operation_uuid']), 'shortage_recovery_proposal_conflict');
                $source = app(FinancialOutstandingPeriodEvidence::class)
                    ->verifiedShortageSource($session, $local->modify('+1 day')->format('Y-m-d'));
                foreach ($source as $key => $value) {
                    $this->need(($p[$key] ?? null) === $value, 'shortage_recovery_source_changed');
                }
                $this->need(($p['proposed_by'] ?? null) === (int) $proposal->actor_user_id
                    && $p['proposed_by'] > 0 && $p['proposed_by'] !== $source['collector_id']
                    && $p['proposed_by'] !== (int) $actor->id && $source['collector_id'] !== (int) $actor->id,
                    'shortage_recovery_independence');
                $amount = $p['recovery_minor'] ?? $p['shortage_minor'];
                $this->need(is_int($amount) && $amount > 0 && $amount <= $source['shortage_minor'], 'shortage_recovery_amount_invalid');
                $proposalDate = (new DateTimeImmutable($proposal->getRawOriginal('occurred_at'), new DateTimeZone('UTC')))
                    ->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d');
                $this->need(($p['proposed_on'] ?? null) === $proposalDate && $proposalDate <= $context['effective_on']
                    && is_int($p['account_id'] ?? null) && $p['account_id'] > 0
                    && is_string($p['reference'] ?? null) && mb_strlen($p['reference']) >= 3 && mb_strlen($p['reference']) <= 150
                    && is_string($p['evidence'] ?? null) && mb_strlen($p['evidence']) >= 10 && mb_strlen($p['evidence']) <= 2000
                    && is_string($p['operation_uuid'] ?? null)
                    && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $p['operation_uuid']),
                    'shortage_recovery_proposal_conflict');
                $this->need(! AuditEvent::query()->where('entity_type', 'custody_shortage_loss')
                    ->where('entity_id', (string) $sessionId)->lockForUpdate()->first(), 'shortage_recovery_loss_conflict');
                $account = DB::table('treasury_accounts')->where('id', $p['account_id'])->lockForUpdate()->first();
                $this->need($account && $account->channel === 'cash' && $account->opening_on <= $context['effective_on'],
                    'shortage_recovery_account_invalid');
                $existing = DB::table('custody_shortage_recoveries')->where('proposal_id', $proposal->id)->lockForUpdate()->first();
                if ($existing) {
                    $this->need($verifier===null,'shortage_recovery_permit_source_invalid');
                    $this->need((int) $existing->approved_by === (int) $actor->id
                        && $existing->effective_on === $context['effective_on'], 'shortage_recovery_replay_conflict');
                    $id = (int) $existing->id;
                    $postingId = (int) $existing->treasury_posting_id;
                } else {
                    $prior = app(FinancialOutstandingPeriodEvidence::class)->verifiedPriorRecovery($session, $local->modify('+1 day')->format('Y-m-d'));
                    $remaining = SignedMinor::subtract($source['shortage_minor'], $prior['recovered_minor'] ?? 0);
                    $this->need($amount <= $remaining, 'shortage_recovery_amount_invalid');
                    $this->need(! DB::table('treasury_accounts')->where('opening_reference', $p['reference'])->exists()
                        && ! DB::table('treasury_postings')->where('evidence_reference', $p['reference'])->exists()
                        && ! DB::table('financial_posting_operations')->where('operation_uuid', $p['operation_uuid'])->exists(),
                        'shortage_recovery_proposal_conflict');
                    if ($bound || $verifier!==null) {
                        // The pre-existing source fingerprint uses PHP's default JSON escaping.
                        // Bind the exact suffix independently, then SQL prepends generated IDs.
                        $tail=json_encode([(int)$session->id,(int)$source['count_approval_id'],(int)$proposal->id,
                            (int)$account->id,$amount,$context['effective_on'],$p['reference'],$p['operation_uuid'],
                            (int)$p['proposed_by'],(int)$actor->id,$p['evidence'],$p['original_source_hash']??null],JSON_THROW_ON_ERROR);
                        $watermark=json_decode(DB::selectOne('SELECT '.CashRefundPermitIssuer::watermarkSql().' AS evidence')->evidence,
                            true,512,JSON_THROW_ON_ERROR);
                        $payload=CashRefundPermitIssuer::payload(['operation'=>'custody_shortage_recovery','scope'=>'water',
                            'currency'=>'YER','actor_id'=>(int)$actor->id,'operation_uuid'=>$p['operation_uuid'],
                            'effective_on'=>$context['effective_on'],'period_id'=>$context['period_id'],
                            'period_version'=>$context['version'],'fence_epoch'=>$context['epoch'],
                            'source_tail'=>$tail,'source_watermark'=>$watermark]);
                        if ($verifier!==null) return ['permit'=>app(RefundSourcePermitIssuer::class)->issueLocked($verifier,
                            (int)$actor->id,$context['period_id'],$payload,'custody_shortage_recovery')];
                        $this->need(is_string($permit) && preg_match('/\A[0-9a-f]{64}\z/',$permit)===1,
                            'shortage_recovery_independent_permit_required');
                        [$id,$postingId]=app(FinancialCashControlRoutine::class)->recover((int)$proposal->id,
                            (int)$actor->id,$context['effective_on'],$p['operation_uuid'],$permit,$payload);
                    } else {
                    $postingId = DB::table('treasury_postings')->insertGetId([
                        'treasury_account_id' => $p['account_id'], 'kind' => 'custody_shortage_recovery',
                        'amount_minor' => $amount, 'effective_on' => $context['effective_on'],
                        'evidence_reference' => $p['reference'], 'posted_by' => $actor->id,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $id = DB::table('custody_shortage_recoveries')->insertGetId([
                        'cash_session_id' => $sessionId, 'treasury_account_id' => $p['account_id'],
                        'treasury_posting_id' => $postingId, 'count_approval_id' => $source['count_approval_id'],
                        'proposal_id' => $proposal->id, 'proposed_by' => $p['proposed_by'], 'approved_by' => $actor->id,
                        'amount_minor' => $amount, 'effective_on' => $context['effective_on'],
                        'reference' => $p['reference'], 'operation_uuid' => $p['operation_uuid'], 'evidence' => $p['evidence'],
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    }
                }
                $leg = $this->leg($postingId);
                $created = app(FinancialPostingRegistry::class)->record($context, $p['operation_uuid'], [$leg], $now);
                if ($bound) {
                    $this->need(! $created,'shortage_recovery_atomic_registry_missing');
                    $created=$existing===null;
                }
                $this->need($created === ($existing === null), 'shortage_recovery_replay_conflict');
                return ['recovery_id' => $id, 'posting_id' => $postingId, 'registry_created' => $created,
                    'recovered_minor' => $leg['amount_minor'], 'closure_authorized' => false];
            });
    }

    /** Check actual persisted cash source and its independent decision. */
    public function leg(int $postingId): array
    {
        $this->need(DB::transactionLevel() > 0 && app(CustodyShortageRecoveryProposalProtection::class)->active()
                    && app(CustodyShortageRecoveryProtection::class)->active()
                    && app(CustodyShortagePeriodProtection::class)->active(),
            'shortage_recovery_protection_required');
        $posting = DB::table('treasury_postings')->where('id', $postingId)->lockForUpdate()->first();
        $r = DB::table('custody_shortage_recoveries')->where('treasury_posting_id', $postingId)->lockForUpdate()->first();
        $this->need($posting && $r && $posting->kind === 'custody_shortage_recovery', 'shortage_recovery_source_missing');
        $account = DB::table('treasury_accounts')->where('id', $r->treasury_account_id)->lockForUpdate()->first();
        $session = CashSession::query()->lockForUpdate()->findOrFail($r->cash_session_id);
        $proposal = AuditEvent::query()->lockForUpdate()->findOrFail($r->proposal_id);
        $count = AuditEvent::query()->lockForUpdate()->findOrFail($r->count_approval_id);
        $p = $proposal->after;
        $minor = SignedMinor::parseUnsigned($r->amount_minor);
        $this->need($account && $account->channel === 'cash' && $account->opening_on <= $r->effective_on
            && (int) $posting->treasury_account_id === (int) $r->treasury_account_id
            && (int) $posting->posted_by === (int) $r->approved_by && $posting->effective_on === $r->effective_on
            && $posting->evidence_reference === $r->reference && SignedMinor::parse($posting->amount_minor) === $minor
            && $proposal->event === CustodyShortageRecoveryProposal::EVENT && $proposal->source === 'internal'
            && $proposal->entity_type === 'custody_shortage_recovery'
            && CustodyShortageRecoveryProposal::matchesIdentity($proposal, (int) $session->id, $r->operation_uuid)
            && (int) $proposal->actor_user_id === (int) $r->proposed_by
            && $count->event === 'cash_session.approved' && $count->entity_type === CashSession::class
            && $count->entity_id === (string) $session->id && $session->isApproved()
            && is_array($p) && ($p['session_id'] ?? null) === (int) $session->id
            && ($p['collector_id'] ?? null) === (int) $session->user_id
            && ($p['count_approval_id'] ?? null) === (int) $count->id
            && is_int($p['shortage_minor'] ?? null) && $p['shortage_minor'] >= $minor
            && ($p['recovery_minor'] ?? $p['shortage_minor']) === $minor && ($p['account_id'] ?? null) === (int) $account->id
            && ($p['proposed_by'] ?? null) === (int) $r->proposed_by
            && ($p['reference'] ?? null) === $r->reference && ($p['evidence'] ?? null) === $r->evidence
            && ($p['operation_uuid'] ?? null) === $r->operation_uuid, 'shortage_recovery_source_mismatch');
        foreach (['cash_handover_id', 'payment_refund_id', 'cash_session_funding_id', 'treasury_transfer_id',
            'treasury_transfer_receipt_id', 'treasury_bank_fee_id', 'treasury_cash_adjustment_id',
            'treasury_bank_collection_id', 'treasury_late_cash_receipt_id', 'held_cash_payout_uuid'] as $column) {
            $this->need($posting->$column === null, 'shortage_recovery_source_mismatch');
        }
        $hash = hash('sha256', json_encode([(int) $r->id, $postingId, (int) $session->id, (int) $count->id,
            (int) $proposal->id, (int) $account->id, $minor, $r->effective_on, $r->reference,
            $r->operation_uuid, (int) $r->proposed_by, (int) $r->approved_by, $r->evidence,
            $p['original_source_hash'] ?? null], JSON_THROW_ON_ERROR));
        app(CustodyShortageSettlementPolicy::class)->reconcile($p['shortage_minor'], [['source' => 'recovery:'.$r->id,
            'minor' => $minor, 'kind' => 'cash_recovery', 'treasury_minor' => $minor,
            'proposed_by' => (int) $r->proposed_by, 'approved_by' => (int) $r->approved_by,
            'collector_id' => (int) $session->user_id, 'evidence_hash' => $hash]]);
        return ['source_type' => 'treasury_posting', 'source_id' => (string) $postingId, 'leg' => 'treasury',
            'amount_minor' => $minor, 'currency' => 'YER', 'source_hash' => $hash];
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) throw new DomainException($reason);
    }
}
