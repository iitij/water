<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Transaction;
use App\Models\User;
use App\Support\AccountMoney;
use App\Support\SignedMinor;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Inactive candidate. Pending requests and rejections are decisions, not
 * ledger movements. Only completed voids receive posting operation UUIDs.
 * A request cannot bypass the existing approval threshold.
 */
final class GatedReceiptVoidWriter
{
    private ?int $mutatingPaymentId = null;
    private bool $reversalAuthorized = false;
    private array $decisionAuthority=[null,null];

    public function decisionAuthority(): array
    {
        return $this->decisionAuthority;
    }

    public function __construct(
        private FinancialWriteGate $gate,
        private PaymentService $payments,
        private FinancialLedgerEvidence $ledger,
        private FinancialPostingRegistry $registry,
    ) {}

    public function request(User $actor, int $id, string $reason, DateTimeImmutable $now, ?string $uuid = null, ?string $intentUuid = null, ?string $permit = null): array
    {
        return $this->requestProcess($actor,$id,$reason,$now,$uuid,$intentUuid,$permit,null);
    }

    public function prepareRequest(User $actor,int $id,string $reason,DateTimeImmutable $now,?string $intentUuid=null): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $connection=app(RefundSourcePermitIssuer::class)->enter();
        return $this->requestProcess($actor,$id,$reason,$now,null,$intentUuid,null,$connection)['permit'];
    }

    /** The bearer authority already holds the scope lock and authenticated
     * actor in its own transaction. Re-derive the exact evidence-only decision
     * there, without nesting the runtime financial gate or changing a receipt. */
    public function prepareDecisionLocked(User $actor,int $id,string $action,?string $reason,?string $notes,
        ?int $requestId,?string $intentUuid,int $connection): string
    {
        $issuer=app(RefundSourcePermitIssuer::class);
        $issuer->assertLocked($connection);
        $this->need(in_array($action,['request','reject'],true),'receipt_decision_permit_action');
        $day=now('Asia/Aden')->toDateString();
        $scope=DB::table('financial_scopes')->where('scope_key','water')->lockForUpdate()->first();
        $period=DB::table('financial_periods')->where('scope_key','water')->where('start_on','<=',$day)
            ->where('next_on','>',$day)->lockForUpdate()->first();
        $calendar=app(\App\Support\FinancialClosePolicy::class)->open('water',substr($day,0,7),'Asia/Aden');
        $this->need($scope && $scope->mode==='ACTIVE' && $scope->active_freeze_uuid===null
            && $scope->currency==='YER' && $scope->timezone==='Asia/Aden' && (int)$scope->calendar_version===1
            && $period && $period->state==='OPEN' && $period->month===substr($day,0,7)
            && $period->start_on===$calendar['start'] && $period->next_on===$calendar['next']
            && !DB::table('financial_period_closures')->where('period_id',$period->id)->exists()
            && !DB::table('financial_close_commands')->where('period_id',$period->id)->where('action','approve')->exists()
            && DB::table('payment_issuance_locks')->where('id',1)->lockForUpdate()->first()!==null,'receipt_decision_permit_period');
        $actor=User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if($actor->isDisabled(),403);
        $actor->setRelation('roles',$actor->roles()->lockForUpdate()->get());
        $candidate=Payment::query()->findOrFail($id);
        Subscriber::query()->lockForUpdate()->findOrFail($candidate->subscriber_id);
        $payment=Payment::query()->lockForUpdate()->findOrFail($id);
        $this->need((int)$payment->subscriber_id===(int)$candidate->subscriber_id
            && $payment->payment_method==='cash' && !$payment->isVoided(),'receipt_decision_permit_source');
        $this->registered($this->ledger->leg((int)$this->entry($id,'payment')->id),$payment->payment_date->toDateString());
        if ($action==='request') {
            abort_unless($actor->hasAnyRole(['super_admin','admin']) || $actor->can('Void:Payment') || $actor->can('void_payment'),403);
            $reason=trim($reason??'');
            $this->validUuid($intentUuid);
            $this->need($requestId===null && $notes===null && mb_strlen($reason)>=10 && mb_strlen($reason)<=1000
                && !$payment->hasPendingVoidRequest() && $this->payments->requiresVoidApproval($payment)
                && !AuditEvent::query()->where('event','financial.void_intent')->where('entity_id',$intentUuid)->exists()
                && !DB::table('financial_posting_operations')->where('operation_uuid',$intentUuid)->exists(),
                'receipt_decision_permit_source');
        } else {
            abort_unless($actor->hasAnyRole(['super_admin','admin']) || $actor->can('payments.void.approve')
                || $actor->can('Approve:Payment') || $actor->can('approve_payment'),403);
            $notes=$notes===null?null:trim($notes);
            $this->need($reason===null && $intentUuid===null && $requestId!==null && $requestId>0
                && $payment->hasPendingVoidRequest() && ($notes===null || mb_strlen($notes)<=1000),'receipt_decision_permit_source');
            abort_if((int)$payment->void_requested_by===(int)$actor->id,403);
            $latest=AuditEvent::query()->where('entity_type',Payment::class)->where('entity_id',(string)$id)
                ->whereIn('event',['financial.void_request_gated','payment.void_requested','payment.void_rejected','payment.void_approved'])
                ->orderByDesc('id')->lockForUpdate()->first();
            $this->need($this->requestProof($payment)===$requestId && $latest?->event==='financial.void_request_gated'
                && (int)$latest->id===$requestId,'receipt_decision_permit_source');
        }
        $payload=FinancialReceiptLifecycleRoutine::decisionPayloadForContext($payment,(int)$actor->id,$action,$reason,$notes,
            $requestId,$intentUuid,['effective_on'=>$day,'period_id'=>(int)$period->id,'version'=>(int)$period->version,'epoch'=>(int)$scope->fence_epoch]);
        return $issuer->issueLocked($connection,(int)$actor->id,(int)$period->id,$payload,'receipt_void_'.$action);
    }

    private function requestProcess(User $actor,int $id,string $reason,DateTimeImmutable $now,?string $uuid,
        ?string $intentUuid,?string $permit,?int $verifier): array
    {
        return $this->within($actor, $id, $now, function (User $actor, Payment $payment, Subscriber $subscriber, array $context) use ($reason, $uuid, $now, $intentUuid, $permit,$verifier): array {
            abort_unless($actor->hasAnyRole(['super_admin', 'admin']) || $actor->can('Void:Payment') || $actor->can('void_payment'), 403);
            $reason = trim($reason);
            $this->need(mb_strlen($reason) >= 10 && mb_strlen($reason) <= 1000, 'gated_void_reason');
            $this->need($intentUuid === null || $uuid === null, 'gated_void_intent_conflict');
            if ($verifier!==null) $this->need(!$payment->isVoided() && !$payment->hasPendingVoidRequest()
                && $this->payments->requiresVoidApproval($payment),'receipt_decision_permit_source');
            if ($intentUuid !== null) {
                $this->validUuid($intentUuid);
                $intents = AuditEvent::query()->where('event', 'financial.void_intent')
                    ->where('entity_type', 'void_intent')->where('entity_id', $intentUuid)->lockForUpdate()->get();
                $this->need($intents->count() <= 1, 'gated_void_intent_conflict');
                if ($intents->isNotEmpty()) {
                    $intent = $intents->first();
                    $proof = $intent->after;
                    $this->need((int) $intent->actor_user_id === (int) $actor->id
                        && ($proof['payment_id'] ?? null) === (int) $payment->id
                        && ($proof['reason'] ?? null) === $reason, 'gated_void_intent_conflict');
                    if (($proof['pending'] ?? null) === true) {
                        $this->need($payment->hasPendingVoidRequest()
                            && $this->requestProof($payment) === ($proof['request_id'] ?? null), 'gated_void_intent_resolved');
                        return ['payment' => $payment, 'pending' => true, 'request_id' => $proof['request_id'],
                            'registry_created' => false, 'intent_uuid' => $intentUuid];
                    }
                    $this->need(($proof['pending'] ?? null) === false && $payment->isVoided()
                        && $payment->voided_via === 'gated' && (int) $payment->voided_by === (int) $actor->id
                        && $payment->void_reason === $reason, 'gated_void_intent_conflict');
                    return $this->register($payment, $intentUuid, $context, $now, true) + ['intent_uuid' => $intentUuid];
                }
                $this->need(! $payment->isVoided() && ! $payment->hasPendingVoidRequest(), 'gated_void_intent_conflict');
                $this->unused($intentUuid);
                $uuid = $this->payments->requiresVoidApproval($payment) ? null : $intentUuid;
            }
            $result = (function () use ($actor, $payment, $subscriber, $context, $reason, $uuid, $now, $permit,$intentUuid,$verifier): array {
                if ($payment->isVoided()) {
                    $this->need($payment->voided_via === 'gated' && (int) $payment->voided_by === (int) $actor->id
                        && $payment->void_reason === $reason, 'gated_void_replay_conflict');
                    return $this->register($payment, $uuid, $context, $now, true);
                }
                $pending = $payment->hasPendingVoidRequest();
                if ($pending || $this->payments->requiresVoidApproval($payment)) {
                    $this->need($uuid === null, 'gated_void_pending_no_posting_uuid');
                    if ($pending) {
                        $this->need((int) $payment->void_requested_by === (int) $actor->id
                            && $payment->void_request_reason === $reason, 'gated_void_request_conflict');
                        $requestId = $this->requestProof($payment);
                        return ['request_id' => $requestId, 'payment' => $payment, 'pending' => true, 'registry_created' => false];
                    }
                    $payload=null;
                    if ($verifier!==null || FinancialWriteGate::hasBoundWriter()) {
                        $payload=FinancialReceiptLifecycleRoutine::decisionPayload($payment,(int)$actor->id,'request',$reason,null,null,$intentUuid);
                        if ($verifier!==null) return ['permit'=>app(RefundSourcePermitIssuer::class)->issueLocked($verifier,
                            (int)$actor->id,$context['period_id'],$payload,'receipt_void_request')];
                    }
                    $result = $this->mutate($payment, fn () => $this->payments->requestVoid($payment, $reason, (int) $actor->id, 'gated', $this),false,[$permit,$payload]);
                    $this->need($result['pending'], 'gated_void_expected_pending');
                    if (! is_string(config('database.financial_runtime_identity')) || config('database.financial_runtime_identity') === '') {
                        $voidAudit = app(AuditLogger::class)->recordRequired('financial.void_request_gated', [
                            'entity_type' => Payment::class, 'entity_id' => $payment->id, 'actor_user_id' => $actor->id,
                            'after' => ['reason' => $reason, 'requested_at' => $result['payment']->getRawOriginal('void_requested_at')],
                        ]);
                        FinancialWriteGate::recordReceiptVoidAudit($voidAudit);
                    }
                    return $result + ['request_id' => $this->requestProof($result['payment']), 'registry_created' => false];
                }
                $this->unused($uuid);
                $before = app(TransactionService::class)->accountBalanceMinor($subscriber);
                $result = FinancialWriteGate::hasBoundWriter()
                    ? ['payment' => app(FinancialReceiptLifecycleRoutine::class)->atomicVoid($payment, (int) $actor->id,
                        $reason, null, 'gated', $uuid, null, $permit), 'pending' => false]
                    : $this->mutate($payment, fn () => $this->payments->requestVoid($payment, $reason, (int) $actor->id, 'gated', $this), true);
                $this->need(! $result['pending'], 'gated_void_expected_immediate');
                $this->checkBalance($result['payment'], $subscriber, $before);
                return $this->register($result['payment'], $uuid, $context, $now, false);
            })();
            if ($verifier!==null) return $result;
            if ($intentUuid !== null) {
                if (!FinancialWriteGate::hasBoundWriter()) {
                    $voidAudit = app(AuditLogger::class)->recordRequired('financial.void_intent', [
                        'entity_type' => 'void_intent', 'entity_id' => $intentUuid, 'actor_user_id' => $actor->id,
                        'source' => 'gated', 'after' => ['payment_id' => (int) $payment->id, 'reason' => $reason,
                            'pending' => $result['pending'], 'request_id' => $result['request_id'] ?? null],
                    ]);
                    FinancialWriteGate::recordReceiptVoidAudit($voidAudit);
                }
                $result['intent_uuid'] = $intentUuid;
            }
            return $result;
        });
    }

    public function decide(User $actor, int $id, bool $approve, ?string $notes, DateTimeImmutable $now, ?string $uuid = null, ?int $requestId = null, ?string $permit = null): array
    {
        return $this->decideProcess($actor,$id,$approve,$notes,$now,$uuid,$requestId,$permit,null);
    }

    public function prepareRejection(User $actor,int $id,?string $notes,DateTimeImmutable $now,int $requestId): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $connection=app(RefundSourcePermitIssuer::class)->enter();
        return $this->decideProcess($actor,$id,false,$notes,$now,null,$requestId,null,$connection)['permit'];
    }

    private function decideProcess(User $actor,int $id,bool $approve,?string $notes,DateTimeImmutable $now,
        ?string $uuid,?int $requestId,?string $permit,?int $verifier): array
    {
        return $this->within($actor, $id, $now, function (User $actor, Payment $payment, Subscriber $subscriber, array $context) use ($approve, $notes, $uuid, $now, $requestId, $permit,$verifier): array {
            abort_unless($actor->hasAnyRole(['super_admin', 'admin']) || $actor->can('payments.void.approve')
                || $actor->can('Approve:Payment') || $actor->can('approve_payment'), 403);
            $notes = $notes === null ? null : trim($notes);
            $this->need($notes === null || mb_strlen($notes) <= 1000, 'gated_void_notes');
            if (! $payment->hasPendingVoidRequest()) {
                $this->need($verifier===null,'receipt_decision_permit_source');
                $this->need($requestId !== null && $requestId > 0, 'gated_void_request_id_required');
                $latest = AuditEvent::query()->where('entity_type', Payment::class)
                    ->where('entity_id', (string) $payment->id)->whereIn('event', [
                        'financial.void_request_gated', 'payment.void_requested', 'payment.void_rejected', 'payment.void_approved',
                    ])->orderByDesc('id')->lockForUpdate()->first();
                $this->need($latest?->event === ($approve ? 'payment.void_approved' : 'payment.void_rejected')
                    && $latest->source === 'gated' && (int) $latest->actor_user_id === (int) $actor->id
                    && array_key_exists('notes', $latest->after) && $latest->after['notes'] === $notes
                    && (int) $payment->void_decided_by === (int) $actor->id && $payment->void_decision_notes === $notes,
                    'gated_void_replay_conflict');
                $prior = AuditEvent::query()->where('entity_type', Payment::class)->where('entity_id', (string) $payment->id)
                    ->whereIn('event', ['payment.void_requested', 'financial.void_request_gated'])
                    ->where('id', '<', $latest->id)->orderByDesc('id')->lockForUpdate()->first();
                $this->need($prior?->event === 'financial.void_request_gated' && (int) $prior->id === $requestId, 'gated_void_replay_conflict');
                if ($approve) {
                    $this->need($payment->isVoided() && $payment->voided_via === 'approval'
                        && ($latest->after['reason'] ?? null) === $payment->void_reason
                        && ($prior->after['reason'] ?? null) === $payment->void_reason, 'gated_void_replay_conflict');
                    return $this->register($payment, $uuid, $context, $now, true);
                }
                $this->need(! $payment->isVoided() && $uuid === null, 'gated_void_replay_conflict');
                return ['payment' => $payment, 'pending' => false, 'registry_created' => false];
            }
            $verifiedRequestId = $this->requestProof($payment);
            $this->need($requestId !== null && $requestId > 0, 'gated_void_request_id_required');
            $this->need($verifiedRequestId === $requestId, 'gated_void_replay_conflict');
            $latest = AuditEvent::query()->where('entity_type', Payment::class)
                ->where('entity_id', (string) $payment->id)->whereIn('event', [
                    'financial.void_request_gated', 'payment.void_requested', 'payment.void_rejected', 'payment.void_approved',
                ])->orderByDesc('id')->lockForUpdate()->first();
            $this->need($latest?->event === 'financial.void_request_gated' && (int) $latest->id === $requestId, 'gated_void_replay_conflict');
            abort_if((int) $payment->void_requested_by === (int) $actor->id, 403);
            if ($approve) $this->unused($uuid);
            else $this->need($uuid === null, 'gated_void_pending_no_posting_uuid');
            $payload=null;
            if (!$approve && ($verifier!==null || FinancialWriteGate::hasBoundWriter())) {
                $payload=FinancialReceiptLifecycleRoutine::decisionPayload($payment,(int)$actor->id,'reject',null,$notes,$requestId,null);
                if ($verifier!==null) return ['permit'=>app(RefundSourcePermitIssuer::class)->issueLocked($verifier,
                    (int)$actor->id,$context['period_id'],$payload,'receipt_void_reject')];
            }
            $before = app(TransactionService::class)->accountBalanceMinor($subscriber);
            $result = $approve && FinancialWriteGate::hasBoundWriter()
                ? app(FinancialReceiptLifecycleRoutine::class)->atomicVoid($payment, (int) $actor->id,
                    (string) $payment->void_request_reason, $notes, 'approval', $uuid, $requestId, $permit)
                : $this->mutate($payment, fn () => $this->payments->decideVoidRequest($payment, $approve, $actor, $notes, 'gated', $this), $approve,[$permit,$payload]);
            if (! $approve) {
                $this->need(! $result->isVoided() && ! $result->hasPendingVoidRequest()
                    && app(TransactionService::class)->accountBalanceMinor($subscriber) === $before, 'gated_void_rejection_effect');
                return ['payment' => $result, 'pending' => false, 'registry_created' => false];
            }
            $this->checkBalance($result, $subscriber, $before);
            return $this->register($result, $uuid, $context, $now, false);
        });
    }

    /** The final writer grants access only during its own verified mutation,
     * inside the enclosing scope-first transaction. Merely passing this
     * service or the string 'gated' cannot authorize a legacy write.
     */
    public function allowsMutation(Payment $payment): bool
    {
        return $this->mutatingPaymentId === (int) $payment->id
            && DB::transactionLevel() > 0;
    }

    public function allowsReversal(Payment $payment): bool
    {
        return $this->reversalAuthorized && ! $payment->isVoided() && $this->allowsMutation($payment);
    }

    private function mutate(Payment $payment, callable $action, bool $authorizeReversal = false,array $authority=[null,null]): mixed
    {
        $this->need($this->mutatingPaymentId === null && DB::transactionLevel() > 0,
            'gated_void_mutation_scope');
        $this->mutatingPaymentId = (int) $payment->id;
        $this->reversalAuthorized = $authorizeReversal;
        $this->decisionAuthority=$authority;
        try {
            return $action();
        } finally {
            $this->reversalAuthorized = false;
            $this->decisionAuthority=[null,null];
            $this->mutatingPaymentId = null;
        }
    }

    private function within(User $actor, int $id, DateTimeImmutable $now, callable $action): array
    {
        $date = $now->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d');
        return $this->gate->withinOpenPeriod('water', $date, $now, function (array $context) use ($actor, $id, $action): array {
            app(SubscriberFinancialWriteProtection::class)->requireActive();
            try {
                $active = app(ReceiptVoidProtection::class)->active()
                    && app(ReceiptVoidRequestProtection::class)->active()
                    && app(DatedFinancialSourcePeriodProtection::class)->active();
            } catch (\LogicException $error) {
                throw new DomainException('receipt_void_write_protection_missing', 0, $error);
            }
            $this->need($active, 'receipt_void_write_protection_missing');
            DB::table('financial_periods')->where('scope_key', 'water')->orderBy('id')->lockForUpdate()->get();
            $this->need(DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first() !== null, 'gated_void_issuance_lock');
            $actor = FinancialActorBoundary::lock($actor);
            $candidate = Payment::query()->findOrFail($id);
            $subscriber = Subscriber::query()->lockForUpdate()->findOrFail($candidate->subscriber_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($id);
            $this->need((int) $payment->subscriber_id === (int) $subscriber->id && $payment->payment_method === 'cash', 'gated_void_payment_identity');
            $this->registered($this->ledger->leg((int) $this->entry($id, 'payment')->id), $payment->payment_date->toDateString());
            $before = FinancialWriteGate::receiptVoidProjection($id);
            $result = $action($actor, $payment, $subscriber, $context);
            FinancialWriteGate::recordReceiptVoidProjection($id, $before);
            return $result;
        });
    }

    private function requestProof(Payment $payment): int
    {
        $rows = AuditEvent::query()->where('event', 'financial.void_request_gated')->where('entity_type', Payment::class)
            ->where('entity_id', (string) $payment->id)->orderBy('id')->lockForUpdate()->get();
        $proof = $rows->last();
        $this->need($proof !== null && (int) $proof->actor_user_id === (int) $payment->void_requested_by
            && ($proof->after['reason'] ?? null) === $payment->void_request_reason
            && ($proof->after['requested_at'] ?? null) === $payment->getRawOriginal('void_requested_at'), 'gated_void_request_unverified');
        $request = AuditEvent::query()->where('event', 'payment.void_requested')->where('entity_type', Payment::class)
            ->where('entity_id', (string) $payment->id)->orderBy('id')->lockForUpdate()->get()->last();
        $this->need($request !== null && (int) $request->id < (int) $proof->id
            && (int) $request->actor_user_id === (int) $payment->void_requested_by
            && ($request->after['reason'] ?? null) === $payment->void_request_reason, 'gated_void_request_unverified');
        return (int) $proof->id;
    }

    private function checkBalance(Payment $payment, Subscriber $subscriber, int $before): void
    {
        $this->need(app(TransactionService::class)->accountBalanceMinor($subscriber) === SignedMinor::add($before, -AccountMoney::stored($payment)), 'gated_void_balance');
    }

    private function register(Payment $payment, ?string $uuid, array $context, DateTimeImmutable $now, bool $replay): array
    {
        $this->validUuid($uuid);
        $this->need($payment->isVoided() && $payment->voided_at->copy()->setTimezone('Asia/Aden')->toDateString() === $context['effective_on'], 'gated_void_effective_date');
        $leg = $this->ledger->leg((int) $this->entry((int) $payment->id, 'payment_reversal')->id);
        $this->need($leg['amount_minor'] === -AccountMoney::stored($payment), 'gated_void_effect_mismatch');
        if ($replay) {
            $op = $this->registered($leg, $context['effective_on']);
            $this->need($op->operation_uuid === $uuid, 'gated_void_operation_conflict');
        }
        $created = $this->registry->record($context, $uuid, [$leg], $now);
        $this->need($created === (! $replay && ! FinancialWriteGate::hasBoundWriter()), 'gated_void_operation_conflict');
        return ['payment' => $payment, 'pending' => false, 'registry_created' => ! $replay];
    }

    private function validUuid(?string $uuid): void
    {
        $this->need($uuid !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $uuid) === 1, 'posting_uuid');
    }

    private function unused(?string $uuid): void
    {
        $this->validUuid($uuid);
        $this->need(! DB::table('financial_posting_operations')->where('operation_uuid', $uuid)->lockForUpdate()->first(), 'gated_void_operation_conflict');
    }

    private function entry(int $id, string $type): Transaction
    {
        return Transaction::query()->where('reference_type', Payment::class)->where('reference_id', $id)->where('type', $type)->lockForUpdate()->sole();
    }

    private function registered(array $leg, string $date): object
    {
        $event = DB::table('financial_posting_events')->where('scope_key', 'water')->where('source_type', $leg['source_type'])
            ->where('source_id', $leg['source_id'])->where('leg', $leg['leg'])->lockForUpdate()->first();
        $this->need($event !== null && (string) $event->amount_minor === (string) $leg['amount_minor']
            && $event->currency === $leg['currency'] && hash_equals($leg['source_hash'], $event->source_hash), 'gated_void_prerequisite_unregistered');
        $op = DB::table('financial_posting_operations')->where('operation_uuid', $event->operation_uuid)->lockForUpdate()->first();
        $this->need($op !== null && $op->scope_key === 'water' && $op->effective_on === $date, 'gated_void_prerequisite_unregistered');
        $this->registry->verifyPeriod('water', (int) $op->period_id);
        return $op;
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) throw new DomainException($reason);
    }
}
