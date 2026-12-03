<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\User;
use App\Support\TreasuryMoney as Money;
use App\Support\SignedMinor;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Inactive investigated cash variance writer. No arbitrary balancing plug,
 * subscriber credit or revenue classification; no claim of full GL coverage.
 */
final class GatedCashCountAdjustmentWriter
{
    private ?array $mutationIdentity = null;
    private ?array $authority=null;

    public function __construct(
        private FinancialWriteGate $gate,
        private TreasuryCashCountService $counts,
        private TreasuryRegisterService $treasury,
        private TreasuryOpeningFundingEvidence $opening,
        private TreasuryAdjustmentEvidence $adjustments,
        private FinancialLedgerRegistryVerifier $verifier,
        private FinancialPostingRegistry $registry,
    ) {}

    public function adjust(User $actor, int $countId, string $reference, string $classification,
        string $reason, string $evidence, string $uuid, DateTimeImmutable $now,?string $permit=null): array
    {
        return $this->process($actor,$countId,$reference,$classification,$reason,$evidence,$uuid,$now,$permit,null);
    }

    public function prepare(User $actor,int $countId,string $reference,string $classification,
        string $reason,string $evidence,string $uuid,DateTimeImmutable $now): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $connection=app(RefundSourcePermitIssuer::class)->enter();
        return $this->process($actor,$countId,$reference,$classification,$reason,$evidence,$uuid,$now,null,$connection)['permit'];
    }

    public function prepareWithinVerifierGate(User $actor,int $countId,string $reference,string $classification,
        string $reason,string $evidence,string $uuid,DateTimeImmutable $now,int $connection): string
    {
        app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        return $this->process($actor,$countId,$reference,$classification,$reason,$evidence,$uuid,$now,null,$connection,true)['permit'];
    }

    private function process(User $actor,int $countId,string $reference,string $classification,string $reason,
        string $evidence,string $uuid,DateTimeImmutable $now,?string $permit,?int $verifier,bool $existingVerifierGate=false): array
    {
        $reference=mb_strtoupper(trim($reference));
        $reason=trim($reason); $evidence=trim($evidence);
        $date = $now->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d');
        $action=function (array $context) use ($actor, $countId, $reference, $classification, $reason, $evidence, $uuid, $now,$permit,$verifier): array {
                if ($verifier!==null) app(RefundSourcePermitIssuer::class)->assertLocked($verifier);
                app(TreasuryFinancialWriteProtection::class)->requireActive();
                try {
                    $active = app(CashCountPeriodProtection::class)->active()
                        && app(FinancialEvidenceDestinationProtection::class)->active();
                } catch (\LogicException $error) {
                    throw new DomainException('cash_count_write_protection_missing', 0, $error);
                }
                $this->need($active, 'cash_count_write_protection_missing');
                $this->need(preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $uuid) === 1, 'posting_uuid');
                $this->need(DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first() !== null,
                    'gated_cash_count_issuance_lock_missing');
                $actor = FinancialActorBoundary::lock($actor);
                abort_if($actor->isDisabled(),403);
                $actor->setRelation('roles',$actor->roles()->lockForUpdate()->get());
                $this->treasury->authorize($actor);
                $count = DB::table('treasury_cash_counts')->where('id', $countId)->lockForUpdate()->first();
                $this->need($count !== null, 'gated_cash_count_missing');
                abort_if((int) $count->counted_by === (int) $actor->id, 403);
                $account = DB::table('treasury_accounts')->where('id', $count->treasury_account_id)->lockForUpdate()->first();
                $this->need($account !== null && $account->channel === 'cash', 'gated_cash_count_account');
                $review = DB::table('treasury_cash_count_reviews')->where('treasury_cash_count_id', $countId)->lockForUpdate()->first();
                $this->need($review !== null && (bool) $review->accepted
                    && (int) $review->reviewed_by > 0 && (int) $review->reviewed_by !== (int) $count->counted_by,
                    'gated_cash_count_review_required');
                $variance = Money::variance($count->counted_minor, $count->recorded_minor);
                $this->need($variance === Money::signed($count->variance_minor)
                    && (($variance < 0 && $classification === 'confirmed_cash_loss')
                        || ($variance > 0 && $classification === 'unattributed_cash_held')),
                    'gated_cash_count_classification');
                $this->need(\Carbon\CarbonImmutable::parse($count->observed_at)->toDateString() === $context['effective_on'],
                    'gated_cash_count_observation_date');

                $observed = $this->audit('treasury.cash_count_recorded', 'treasury_cash_count', $countId);
                $decision = $this->audit('treasury.cash_count_reviewed', 'treasury_cash_count_review', (int) $review->id);
                $this->need((int) $observed->actor_user_id === (int) $count->counted_by
                    && ($observed->after['ledger_hash'] ?? null) === $count->ledger_hash
                    && ($observed->after['counted_minor'] ?? null) === Money::document($count->counted_minor)
                    && ($observed->after['recorded_minor'] ?? null) === Money::signed($count->recorded_minor)
                    && ($observed->after['variance_minor'] ?? null) === $variance
                    && ($observed->after['reference'] ?? null) === $count->reference
                    && ($observed->after['evidence'] ?? null) === $count->evidence
                    && (int) $decision->actor_user_id === (int) $review->reviewed_by
                    && (int) ($decision->after['treasury_cash_count_id'] ?? 0) === $countId
                    && ($decision->after['accepted'] ?? null) === true
                    && ($decision->after['evidence'] ?? null) === $review->evidence
                    && ($decision->after['financial_adjustment_created'] ?? null) === false,
                    'gated_cash_count_audit_mismatch');

                $existing = DB::table('treasury_cash_adjustments')->where('treasury_cash_count_id', $countId)->lockForUpdate()->first();
                $operation = DB::table('financial_posting_operations')->where('operation_uuid', $uuid)->lockForUpdate()->first();
                $priorPosting = null;
                if ($existing !== null) {
                    $priorPosting = DB::table('treasury_postings')->where('treasury_cash_adjustment_id', $existing->id)->lockForUpdate()->first();
                    $this->need($operation !== null && $priorPosting !== null, 'gated_cash_count_operation_conflict');
                    $registered = $this->registered($this->adjustments->leg((int) $priorPosting->id), $context['effective_on']);
                    $this->need($registered->operation_uuid === $uuid, 'gated_cash_count_operation_conflict');
                } else {
                    $this->need($operation === null, 'gated_cash_count_operation_conflict');
                }

                // Verify every persisted preceding posting, not only the net
                // balance or a self-consistent registry. On replay use the
                // original observation boundary, excluding subsequent movements.
                $opening = $this->opening->opening((int) $account->id, $account->opening_on);
                $periods = [(int) $this->registered($opening, $account->opening_on)->period_id];
                $query = DB::table('treasury_postings')->where('treasury_account_id', $account->id);
                if ($priorPosting !== null) $query->where('id', '<', $priorPosting->id);
                $balance = $opening['amount_minor'];
                foreach ($query->orderBy('id')->lockForUpdate()->get() as $row) {
                    $this->need(in_array($row->kind, ['internal_transfer_out', 'internal_transfer_in',
                        'cash_handover', 'payment_refund', 'collector_funding', 'cash_count_adjustment',
                        'late_cash_receipt', 'held_cash_payout'], true), 'gated_cash_count_prior_unsupported');
                    $event = DB::table('financial_posting_events')->where('scope_key', 'water')
                        ->where('source_type', $row->kind === 'held_cash_payout' ? 'held_cash_payout' : 'treasury_posting')
                        ->where('source_id', $row->kind === 'held_cash_payout' ? $row->held_cash_payout_uuid : (string) $row->id)
                        ->where('leg', 'treasury')->lockForUpdate()->first();
                    $this->need($event !== null && (string) $event->amount_minor === (string) $row->amount_minor
                        && $event->currency === 'YER', 'gated_cash_count_prior_unregistered');
                    $op = DB::table('financial_posting_operations')->where('operation_uuid', $event->operation_uuid)->lockForUpdate()->first();
                    $this->need($op !== null && $op->scope_key === 'water' && $op->effective_on === $row->effective_on,
                        'gated_cash_count_prior_unregistered');
                    $periods[] = (int) $op->period_id;
                    $balance = SignedMinor::add($balance, Money::signed($row->amount_minor));
                }
                $this->need($balance === Money::signed($count->recorded_minor), 'gated_cash_count_snapshot_mismatch');
                foreach (array_unique($periods) as $periodId) {
                    $this->verifier->verifyPeriod('water', $periodId);
                }

                $this->need($this->mutationIdentity === null && DB::transactionLevel() > 0, 'gated_cash_count_mutation_scope');
                $this->mutationIdentity = [$countId, (int) $actor->id];
                $bound=FinancialCashControlRoutine::enabled();
                try {
                    if ($verifier!==null || ($bound && $existing===null)) {
                        $this->need($existing===null,'cash_adjustment_permit_source_invalid');
                        // This is the exact service validation, with no write on the verifier connection.
                        $validated=$this->counts->adjust($actor,$countId,$reference,$classification,$reason,$evidence,$this,true);
                        $watermark=json_decode(DB::selectOne('SELECT '.CashRefundPermitIssuer::watermarkSql().' AS evidence')->evidence,true,512,JSON_THROW_ON_ERROR);
                        $document=['operation'=>'cash_adjustment','scope'=>'water','currency'=>'YER','actor_id'=>(int)$actor->id,
                            'operation_uuid'=>$uuid,'effective_on'=>$context['effective_on'],'period_id'=>$context['period_id'],
                            'period_version'=>$context['version'],'fence_epoch'=>$context['epoch'],'record'=>$validated['record'],
                            'ledger_hash'=>$count->ledger_hash,'observed_id'=>(int)$observed->id,'decision_id'=>(int)$decision->id,
                            'source_watermark'=>$watermark];
                        $payload=CashRefundPermitIssuer::payload($document);
                        if ($verifier!==null) return ['permit'=>app(RefundSourcePermitIssuer::class)->issueLocked($verifier,
                            (int)$actor->id,$context['period_id'],$payload,'cash_adjustment')];
                        $this->need(is_string($permit) && preg_match('/\A[0-9a-f]{64}\z/',$permit)===1,'cash_adjustment_independent_permit_required');
                        $this->authority=[$uuid,$permit,$payload];
                    }
                    $result = $this->counts->adjust($actor, $countId, $reference, $classification, $reason, $evidence, $this);
                } finally {
                    $this->mutationIdentity = null;
                    $this->authority=null;
                }
                $adjustment = $result['adjustment'];
                $posting = $result['posting'];
                $leg = $this->adjustments->leg((int) $posting['id']);
                $this->need($leg['amount_minor'] === $variance && $posting['effective_on'] === $context['effective_on']
                    && (int) $posting['treasury_account_id'] === (int) $account->id
                    && (int) $posting['posted_by'] === (int) $actor->id
                    && (int) $adjustment['treasury_cash_count_id'] === $countId
                    && (int) $adjustment['treasury_cash_count_review_id'] === (int) $review->id
                    && $adjustment['classification'] === $classification
                    && $result['observation']['adjustment_status'] === 'posted'
                    && $result['observation']['certified_balance'] === false
                    && ($existing !== null || $result['observation']['current_recorded_minor'] === Money::document($count->counted_minor)),
                    'gated_cash_count_effect_mismatch');
                $audit = $this->audit('treasury.cash_count_adjusted', 'treasury_cash_adjustment', (int) $adjustment['id']);
                $this->need((int) $audit->actor_user_id === (int) $actor->id
                    && (int) ($audit->after['posting_id'] ?? 0) === (int) $posting['id']
                    && ($audit->after['amount_minor'] ?? null) === $variance
                    && ($audit->after['classification'] ?? null) === $classification
                    && ($audit->after['reason'] ?? null) === trim($reason)
                    && ($audit->after['evidence'] ?? null) === trim($evidence)
                    && ($audit->after['subscriber_posting_created'] ?? null) === false,
                    'gated_cash_count_audit_mismatch');
                $created = $this->registry->record($context, $uuid, [$leg], $now);
                if ($bound) {
                    $this->need(! $created,'cash_adjustment_atomic_registry_missing');
                    $created=$existing===null;
                }
                $result['registry_created'] = $created;
                if ($classification === 'unattributed_cash_held') {
                    $result['held_liability_id'] = app(TreasuryHeldCashLiabilityService::class)
                        ->recognize((int) $adjustment['id'], $uuid, $created && ! $bound);
                }
                // A confirmed physical loss is factual, not an optional outflow.
                // Keep the source-backed posting even when liquidity is negative;
                // report the exact active reserve and deficit after registration.
                // Replay returns current liquidity, not the original snapshot.
                $active = app(ActiveHeldCashRelease::class);
                if ($active->hasAccount((int) $account->id)) {
                    $result['current_active_release_liquidity'] = $active->currentLiquidity((int) $account->id);
                }
                return $result;
            };
        if ($existingVerifierGate) {
            $context=FinancialWriteGate::currentContext();
            if ($context['effective_on']!==$date) throw new DomainException('cash_adjustment_permit_context');
            return $action($context);
        }
        return $this->gate->withinOpenPeriod('water',$date,$now,$action);
    }

    public function operationAuthority(): array
    {
        $this->need($this->mutationIdentity!==null && $this->authority!==null,'cash_adjustment_independent_permit_required');
        return $this->authority;
    }

    public function allowsMutation(int $countId, int $actorId): bool
    {
        return DB::transactionLevel() > 0 && $this->mutationIdentity === [$countId, $actorId];
    }

    private function audit(string $event, string $type, int $id): AuditEvent
    {
        return AuditEvent::query()->where('event', $event)->where('entity_type', $type)
            ->where('entity_id', (string) $id)->lockForUpdate()->sole();
    }

    private function registered(array $leg, string $date): object
    {
        $event = DB::table('financial_posting_events')->where('scope_key', 'water')
            ->where('source_type', $leg['source_type'])->where('source_id', $leg['source_id'])
            ->where('leg', $leg['leg'])->lockForUpdate()->first();
        $this->need($event !== null && (string) $event->amount_minor === (string) $leg['amount_minor']
            && $event->currency === $leg['currency'] && hash_equals($leg['source_hash'], $event->source_hash),
            'gated_cash_count_prerequisite_unregistered');
        $op = DB::table('financial_posting_operations')->where('operation_uuid', $event->operation_uuid)->lockForUpdate()->first();
        $this->need($op !== null && $op->scope_key === 'water' && $op->effective_on === $date,
            'gated_cash_count_prerequisite_unregistered');
        return $op;
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) throw new DomainException($reason);
    }
}
