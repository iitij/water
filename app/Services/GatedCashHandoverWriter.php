<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\CashHandover;
use App\Models\CashSession;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use App\Support\CashCustodyAmounts as Cash;
use App\Support\DecimalDomain;
use App\Support\SignedMinor;
use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Inactive handover adapter for reconciled cash-only tills, including
 * registered opening funding and registered pre-close ordinary voids.
 * Verified shortages preserve original variance. Positive surplus requires
 * a full single-destination handover with a permanent conservative reserve.
 */
final class GatedCashHandoverWriter
{
    private ?array $mutationIdentity = null;
    private ?array $authority=null;

    public function __construct(
        private FinancialWriteGate $gate,
        private CashHandoverService $handovers,
        private TreasuryRegisterService $treasury,
        private TreasuryOpeningFundingEvidence $opening,
        private TreasuryCustodyEvidence $custody,
        private FinancialLedgerEvidence $ledger,
        private FinancialPostingRegistry $registry,
    ) {}

    public function receive(User $actor, int $sessionId, int $accountId, string $amount,
        string $reference, string $date, string $evidence, string $uuid, DateTimeImmutable $now,?string $permit=null): array
    {
        return $this->process($actor,$sessionId,$accountId,$amount,$reference,$date,$evidence,$uuid,$now,$permit,null);
    }

    public function prepare(User $actor,int $sessionId,int $accountId,string $amount,string $reference,string $date,
        string $evidence,string $uuid,DateTimeImmutable $now): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $connection=app(RefundSourcePermitIssuer::class)->enter();
        return $this->process($actor,$sessionId,$accountId,$amount,$reference,$date,$evidence,$uuid,$now,null,$connection)['permit'];
    }

    public function prepareWithinVerifierGate(User $actor,int $sessionId,int $accountId,string $amount,string $reference,string $date,
        string $evidence,string $uuid,DateTimeImmutable $now,int $connection): string
    {
        app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        if (FinancialWriteGate::currentContext()['effective_on']!==$date) throw new DomainException('handover_permit_context');
        return $this->process($actor,$sessionId,$accountId,$amount,$reference,$date,$evidence,$uuid,$now,null,$connection,true)['permit'];
    }

    private function process(User $actor,int $sessionId,int $accountId,string $amount,string $reference,string $date,
        string $evidence,string $uuid,DateTimeImmutable $now,?string $permit,?int $verifier,bool $existingVerifierGate=false): array
    {
        $reference = mb_strtoupper(trim($reference));
        $evidence=trim($evidence);
        $action=function (array $context) use ($actor, $sessionId, $accountId, $amount, $reference, $date, $evidence, $uuid, $now,$permit,$verifier): array {
            if ($verifier!==null) app(RefundSourcePermitIssuer::class)->assertLocked($verifier);
            app(TreasuryFinancialWriteProtection::class)->requireActive();
            try {
                $active = app(LedgerSourceInsertProtection::class)->active()
                    && app(RegisteredDocumentProtection::class)->active();
            } catch (\LogicException $error) {
                throw new DomainException('cash_handover_write_protection_missing', 0, $error);
            }
            $this->need($active, 'cash_handover_write_protection_missing');
            $this->need(preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $uuid) === 1, 'posting_uuid');
            DB::table('financial_periods')->where('scope_key', 'water')->orderBy('id')->lockForUpdate()->get();
            $this->need(DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first() !== null, 'gated_handover_issuance_lock');
            $actor = FinancialActorBoundary::lock($actor);
            abort_if($actor->isDisabled(),403);
            $actor->setRelation('roles',$actor->roles()->lockForUpdate()->get());
            $this->treasury->authorize($actor);
            abort_unless($this->handovers->canRecord($actor), 403);
            $account = DB::table('treasury_accounts')->where('id', $accountId)->lockForUpdate()->first();
            $this->need($account !== null && $account->channel === 'cash' && $account->opening_on <= $date, 'gated_handover_destination');
            $this->registered($this->opening->opening($accountId, $account->opening_on), $account->opening_on);
            $session = CashSession::query()->lockForUpdate()->findOrFail($sessionId);
            $driver = $session->getConnection()->getDriverName();
            $read = fn (string $field, bool $signed = false): ?int =>
                Cash::stored($session->getRawOriginal($field), $driver, DecimalDomain::D14, $signed, true);
            $counted = $read('counted_amount');
            $expected = $read('expected_amount');
            $variance = $read('variance_amount', true);
            $openingMinor = $read('opening_amount');
            $this->need($session->isApproved() && $session->settlement_basis === 'physical_cash'
                && $session->closed_at !== null && $session->approved_at !== null
                && $session->closed_at <= $session->approved_at
                && $date >= $session->closed_at->copy()->setTimezone('Asia/Aden')->toDateString()
                && (int) $session->approved_by > 0 && (int) $session->approved_by !== (int) $session->user_id
                && $openingMinor !== null && $openingMinor >= 0
                && $counted !== null && $counted > 0 && $expected !== null && $variance !== null
                && Cash::consistent($counted, $expected, $variance),
                'gated_handover_session_scope');
            $this->need(! DB::table('closed_cash_corrections')->where('cash_session_id', $sessionId)->exists(),
                'gated_handover_session_scope');
            if (DB::table('late_receipt_reviews')->where('cash_session_id', $sessionId)->exists()) {
                // Late receipts outside the original till cannot rewrite counted
                // custody. Reuse the independent registered settlement proof,
                // including the ordered allocations of already-counted cash.
                $this->need($variance > 0, 'gated_handover_session_scope');
                $allocation = app(GatedCountedCashWriter::class)->verifySession($sessionId);
                $this->need($allocation['capacity_minor'] === $variance,
                    'gated_handover_count_mismatch');
            }
            $approval = AuditEvent::query()->where('event', 'cash_session.approved')->where('entity_type', CashSession::class)
                ->where('entity_id', (string) $sessionId)->lockForUpdate()->sole();
            $this->need((int) $approval->actor_user_id === (int) $session->approved_by
                && ($approval->after['expected_amount'] ?? null) === SignedMinor::decimal($expected)
                && ($approval->after['counted_amount'] ?? null) === SignedMinor::decimal($counted)
                && ($approval->after['variance_amount'] ?? null) === SignedMinor::decimal($variance), 'gated_handover_approval');
            $fundings = DB::table('cash_session_fundings')->where('cash_session_id', $sessionId)->orderBy('id')->lockForUpdate()->get();
            $this->need($fundings->count() === ($openingMinor === 0 ? 0 : 1), 'gated_handover_funding_unverified');
            if ($openingMinor > 0) {
                $funding = $fundings->first();
                $source = DB::table('treasury_accounts')->where('id', $funding->treasury_account_id)->lockForUpdate()->first();
                $posting = DB::table('treasury_postings')->where('cash_session_funding_id', $funding->id)->lockForUpdate()->first();
                $this->need($source !== null && $posting !== null, 'gated_handover_funding_unverified');
                $this->registered($this->opening->opening((int) $source->id, $source->opening_on), $source->opening_on);
                $leg = $this->opening->funding((int) $posting->id, $funding->issued_on);
                $this->need($leg['amount_minor'] === -$openingMinor, 'gated_handover_funding_unverified');
                $this->registered($leg, $funding->issued_on);
            }
            $total = $openingMinor;
            $payments = Payment::withTrashed()->where('cash_session_id', $sessionId)->orderBy('id')->lockForUpdate()->get();
            foreach ($payments as $payment) {
                $this->need(! $payment->trashed() && ! $payment->hasPendingVoidRequest()
                    && $payment->payment_method === 'cash' && (int) $payment->user_id === (int) $session->user_id
                    && $payment->payment_date->toDateString() >= $session->session_date->toDateString()
                    && $payment->payment_date->toDateString() <= $session->closed_at->copy()->setTimezone('Asia/Aden')->toDateString(), 'gated_handover_session_scope');
                $entry = Transaction::query()->where('reference_type', Payment::class)->where('reference_id', $payment->id)
                    ->where('type', 'payment')->lockForUpdate()->sole();
                $leg = $this->ledger->leg((int) $entry->id);
                $this->registered($leg, $payment->payment_date->toDateString());
                $this->need($leg['amount_minor'] > 0, 'gated_handover_count_mismatch');
                if ($payment->isVoided()) {
                    $this->need(in_array($payment->voided_via, ['gated', 'approval'], true)
                        && $payment->voided_at->copy()->setTimezone('Asia/Aden')->toDateString() >= $payment->payment_date->toDateString()
                        && $payment->voided_at <= $session->closed_at, 'gated_handover_void_unverified');
                    $reversal = Transaction::query()->where('reference_type', Payment::class)->where('reference_id', $payment->id)
                        ->where('type', 'payment_reversal')->lockForUpdate()->sole();
                    $reverseLeg = $this->ledger->leg((int) $reversal->id);
                    $this->need($reverseLeg['amount_minor'] === -$leg['amount_minor'], 'gated_handover_void_unverified');
                    $this->registered($reverseLeg, $payment->voided_at->copy()->setTimezone('Asia/Aden')->toDateString());
                    continue;
                }
                $total = SignedMinor::add($total, $leg['amount_minor']);
            }
            $this->need($total === $expected && SignedMinor::add($total, $variance) === $counted, 'gated_handover_count_mismatch');
            $existing = CashHandover::query()->where('reference', $reference)->lockForUpdate()->first();
            $op = DB::table('financial_posting_operations')->where('operation_uuid', $uuid)->lockForUpdate()->first();
            $replay = $existing !== null;
            $this->need($replay === ($op !== null), 'gated_handover_operation_conflict');
            if ($variance > 0) {
                $this->need(Cash::input($amount, 'handover', DecimalDomain::D14, 1) === $counted
                    && CashHandover::where('cash_session_id', $sessionId)->count() === ($replay ? 1 : 0),
                    'gated_handover_surplus_requires_full_count');
            }
            foreach (CashHandover::query()->where('cash_session_id', $sessionId)->orderBy('id')->lockForUpdate()->get() as $prior) {
                $posted = DB::table('treasury_postings')->where('cash_handover_id', $prior->id)->lockForUpdate()->first();
                $this->need($posted !== null, 'gated_handover_prior_unregistered');
                $priorOp = $this->registered($this->custody->leg((int) $posted->id), $prior->received_on->toDateString());
                if ($existing !== null && (int) $prior->id === (int) $existing->id) {
                    $this->need($priorOp->operation_uuid === $uuid && (int) $posted->posted_by === (int) $actor->id,
                        'gated_handover_operation_conflict');
                }
            }
            $bound=FinancialCashControlRoutine::enabled();
            if ($verifier!==null || ($bound && ! $replay)) {
                $minor=Cash::input($amount,'handover',DecimalDomain::D14,1);
                $priorMinor=0;
                foreach (CashHandover::where('cash_session_id',$sessionId)->orderBy('id')->lockForUpdate()->get() as $prior) {
                    $priorMinor=SignedMinor::add($priorMinor,Cash::positiveStored($prior->getRawOriginal('amount'),$driver,DecimalDomain::D14));
                }
                $this->need(! $replay && (int)$session->user_id!==(int)$actor->id && $minor<=SignedMinor::subtract($counted,$priorMinor)
                    && mb_strlen($reference)>=3 && mb_strlen($reference)<=150 && mb_strlen($evidence)>=10 && mb_strlen($evidence)<=2000,
                    'handover_permit_source_invalid');
                foreach (['treasury_accounts'=>'opening_reference','treasury_postings'=>'evidence_reference','treasury_transfers'=>'reference',
                    'treasury_transfer_receipts'=>'reference','cash_handovers'=>'reference','payment_refunds'=>'disbursement_reference',
                    'late_receipt_reviews'=>'evidence_reference'] as $table=>$column) {
                    $this->need(! DB::table($table)->where($column,$reference)->exists(),'handover_permit_reference_invalid');
                }
                $openingHash=$this->opening->opening($accountId,$account->opening_on)['source_hash'];
                $watermark=json_decode(DB::selectOne('SELECT '.CashRefundPermitIssuer::watermarkSql().' AS evidence')->evidence,true,512,JSON_THROW_ON_ERROR);
                $document=['operation'=>'cash_handover','scope'=>'water','currency'=>'YER','actor_id'=>(int)$actor->id,
                    'session_id'=>$sessionId,'account_id'=>$accountId,'operation_uuid'=>$uuid,'amount_minor'=>$minor,
                    'effective_on'=>$date,'reference'=>$reference,'evidence'=>$evidence,'period_id'=>$context['period_id'],
                    'period_version'=>$context['version'],'fence_epoch'=>$context['epoch'],'opening_hash'=>$openingHash,
                    'approval_id'=>(int)$approval->id,'collector_id'=>(int)$session->user_id,'expected_minor'=>$expected,
                    'counted_minor'=>$counted,'variance_minor'=>$variance,'prior_minor'=>$priorMinor,'source_watermark'=>$watermark];
                $payload=CashRefundPermitIssuer::payload($document);
                if ($verifier!==null) return ['permit'=>app(RefundSourcePermitIssuer::class)->issueLocked($verifier,(int)$actor->id,$context['period_id'],$payload,'cash_handover')];
                $this->need(is_string($permit) && preg_match('/\A[0-9a-f]{64}\z/',$permit)===1,'handover_independent_permit_required');
                $this->authority=[$uuid,$accountId,$permit,$payload];
            }
            $before = $session->getRawOriginal();
            $paymentBytes = $payments->map(fn ($p) => $p->getRawOriginal())->all();
            $this->need($this->mutationIdentity === null && DB::transactionLevel() > 0, 'gated_handover_mutation_scope');
            $this->mutationIdentity = [$sessionId, $reference, $accountId, (int) $actor->id];
            try {
                $handover = $this->handovers->record($session, $actor, $amount, $reference, $date, $evidence, $this);
                $posting = $this->treasury->post($actor, $accountId, 'cash_handover', (int) $handover->id, $this);
            } finally {
                $this->mutationIdentity = null;
                $this->authority=null;
            }
            $leg = $this->custody->leg((int) $posting['id']);
            $this->need($leg['amount_minor'] === Cash::positiveStored($handover->getRawOriginal('amount'), $driver, DecimalDomain::D14)
                && $posting['effective_on'] === $date && (int) $posting['treasury_account_id'] === $accountId
                && $session->fresh()->getRawOriginal() === $before
                && Payment::withTrashed()->where('cash_session_id', $sessionId)->orderBy('id')->lockForUpdate()->get()
                    ->map(fn ($p) => $p->getRawOriginal())->all() === $paymentBytes, 'gated_handover_effect_mismatch');
            $created = $this->registry->record($context, $uuid, [$leg], $now);
            if ($bound) {
                $this->need(! $created,'handover_atomic_registry_missing');
                $created=! $replay;
            } else $this->need($created === ! $replay, 'gated_handover_operation_conflict');
            if ($variance > 0) {
                if ($created && ! $bound) {
                    app(AuditLogger::class)->recordRequired('financial.handover_surplus_reserved', [
                        'entity_type' => CashHandover::class, 'entity_id' => $handover->id,
                        'actor_user_id' => $actor->id,
                        'after' => HandoverSurplusReservation::proof($handover, (object) $posting, $uuid, $variance, (int) $approval->id),
                    ]);
                }
                $this->need(app(HandoverSurplusReservation::class)->forAccount($accountId) >= $variance,
                    'gated_handover_surplus_reserve_invalid');
            }
            return ['handover' => $handover, 'posting' => $posting, 'registry_created' => $created];
        };
        return $existingVerifierGate?$action(FinancialWriteGate::currentContext())
            :$this->gate->withinOpenPeriod('water',$date,$now,$action);
    }

    public function operationAuthority(): array
    {
        $this->need($this->mutationIdentity!==null && $this->authority!==null,'handover_independent_permit_required');
        return $this->authority;
    }

    public function allowsRecord(int $sessionId, string $reference, int $actorId): bool
    {
        return DB::transactionLevel() > 0 && $this->mutationIdentity !== null
            && $this->mutationIdentity[0] === $sessionId && $this->mutationIdentity[1] === $reference
            && $this->mutationIdentity[3] === $actorId;
    }

    public function allowsPosting(CashHandover $handover, int $accountId, int $actorId): bool
    {
        return DB::transactionLevel() > 0 && $this->mutationIdentity === [
            (int) $handover->cash_session_id, $handover->reference, $accountId, $actorId,
        ] && (int) $handover->received_by === $actorId;
    }

    private function registered(array $leg, string $date): object
    {
        $event = DB::table('financial_posting_events')->where('scope_key', 'water')->where('source_type', $leg['source_type'])
            ->where('source_id', $leg['source_id'])->where('leg', $leg['leg'])->lockForUpdate()->first();
        $this->need($event !== null && (string) $event->amount_minor === (string) $leg['amount_minor']
            && $event->currency === $leg['currency'] && hash_equals($leg['source_hash'], $event->source_hash), 'gated_handover_prerequisite_unregistered');
        $op = DB::table('financial_posting_operations')->where('operation_uuid', $event->operation_uuid)->lockForUpdate()->first();
        $this->need($op !== null && $op->scope_key === 'water' && $op->effective_on === $date, 'gated_handover_prerequisite_unregistered');
        $this->registry->verifyPeriod('water', (int) $op->period_id);
        return $op;
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) throw new DomainException($reason);
    }
}
