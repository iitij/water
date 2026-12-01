<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\AccountMoney;
use App\Support\FinancialAmount;
use App\Models\PaymentRefund;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Independent authority for recording a completed ordinary cash disbursement, not authorizing payment. */
final class CashRefundPermitIssuer
{
    public const OPERATION = 'cash_refund';

    /** Conservative global append-only source fence; unrelated financial writes
     * invalidate a ticket too. Count + max id is not a hash of mutable rows.
     * Exact financial proof and SQL source predicates are still required. */
    public static function watermarkSql(): string
    {
        $tables=['transactions','treasury_postings','treasury_accounts','payments','payment_refunds',
            'payment_account_transfers','payment_allocation_revisions','payment_allocations',
            'treasury_held_cash_liabilities','treasury_held_cash_credits','held_cash_release_journal',
            'cash_handovers',
            'cash_session_fundings','treasury_transfers','treasury_transfer_receipts',
            'treasury_cash_adjustments','treasury_cash_counts','treasury_cash_count_reviews',
            'custody_shortage_recoveries','financial_posting_events','audit_events'];
        $parts=array_map(fn($table)=>"(SELECT JSON_ARRAY(COUNT(*),COALESCE(MAX(id),0)) FROM {$table} FOR UPDATE)",$tables);
        foreach (['treasury_held_cash_assignments','treasury_held_cash_payout_authorizations',
            'treasury_held_cash_payout_cancellations','treasury_held_cash_payouts','financial_posting_operations','held_cash_active_releases','held_cash_shadow_reinstatements'] as $table) {
            $parts[]="(SELECT COUNT(*) FROM {$table} FOR UPDATE)";
        }
        return 'JSON_ARRAY('.implode(',',$parts).')';
    }

    public static function payload(array $document): string
    {
        ksort($document, SORT_STRING);
        return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function prepare(User $actor, int $id, int $account, int $minor, string $reference, string $date, string $uuid, string $reason, string $evidence): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $issuer=app(RefundSourcePermitIssuer::class);
        $connection=$issuer->enter();
        return app(FinancialWriteGate::class)->withinOpenPeriod('water',$date,now()->toDateTimeImmutable(),function () use ($actor,$id,$account,$minor,$reference,$date,$uuid,$reason,$evidence,$issuer,$connection): string {
            $document=$this->locked($actor,$id,$account,$minor,$reference,$date,$uuid,$reason,$evidence,$connection);
            return $issuer->issueLocked($connection,$document['actor_id'],$document['period_id'],self::payload($document),self::OPERATION);
        });
    }

    public function locked(User $actor, int $id, int $account, int $minor, string $reference, string $date, string $uuid, string $reason, string $evidence, ?int $connection=null): array
    {
        $reference=mb_strtoupper(trim($reference));
        $reason=trim($reason);
        $evidence=trim($evidence);
        if (DB::transactionLevel()<1 || ! DB::connection()->getPdo()->inTransaction()
            || ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',$uuid)
            || $minor<=0 || $minor>999999999999 || mb_strlen($reference)<3 || mb_strlen($reference)>150
            || ! preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date) || ! checkdate((int) substr($date,5,2),(int) substr($date,8,2),(int) substr($date,0,4))
            || $date>now('Asia/Aden')->toDateString()
            || mb_strlen($reason)<10 || mb_strlen($reason)>1000 || mb_strlen($evidence)<10 || mb_strlen($evidence)>2000) {
            throw new DomainException('cash_refund_permit_context');
        }
        if ($connection!==null) app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        else FinancialWriteGate::requireConfiguredRuntimeContext();
        $day=$date;
        $scope=DB::table('financial_scopes')->where('scope_key','water')->lockForUpdate()->first();
        $period=DB::table('financial_periods')->where('scope_key','water')->where('start_on','<=',$day)
            ->where('next_on','>',$day)->lockForUpdate()->first();
        if (! $scope || $scope->mode!=='ACTIVE' || $scope->active_freeze_uuid!==null || $scope->currency!=='YER'
            || $scope->timezone!=='Asia/Aden' || (int) $scope->calendar_version!==1 || ! $period || $period->state!=='OPEN'
            || DB::table('financial_period_closures')->where('period_id',$period->id)->exists()
            || DB::table('financial_close_commands')->where('period_id',$period->id)->where('action','approve')->exists()
            || ! DB::table('payment_issuance_locks')->where('id',1)->lockForUpdate()->first()) {
            throw new DomainException('cash_refund_permit_period');
        }
        $actor=User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if($actor->isDisabled(),403);
        $actor->setRelation('roles',$actor->roles()->lockForUpdate()->get());
        abort_unless($actor->hasRole('super_admin'),403);
        $candidate=Payment::query()->findOrFail($id);
        $subscriber=Subscriber::query()->lockForUpdate()->findOrFail($candidate->subscriber_id);
        $payment=Payment::query()->lockForUpdate()->findOrFail($id);
        if ((int) $subscriber->id!==(int) $payment->subscriber_id || $day<$payment->payment_date->toDateString()
            || $payment->isVoided() || $payment->hasPendingVoidRequest() || AccountMoney::stored($payment)<=0
            || DB::table('payment_account_transfers')->where('payment_id',$id)->exists()
            || DB::table('payment_refunds')->where('disbursement_reference',$reference)->exists()
            || DB::table('closed_cash_corrections')->where('duplicate_of_id',$id)->exists()
            || DB::table('financial_posting_operations')->where('operation_uuid',$uuid)->exists()) {
            throw new DomainException('cash_refund_permit_source');
        }
        abort_if((int) $payment->user_id===(int) $actor->id,403);
        if ($payment->cash_session_id!==null) {
            $session=DB::table('cash_sessions')->where('id',$payment->cash_session_id)->lockForUpdate()->first();
            if (! $session || $session->state!=='approved') throw new DomainException('cash_refund_permit_source');
            abort_if((int) $session->user_id===(int) $actor->id,403);
        }
        $original=DB::table('transactions')->where('reference_type',Payment::class)->where('reference_id',$id)
            ->where('type','payment')->whereNull('deleted_at')->lockForUpdate()->first();
        if (! $original || (int) $original->subscriber_id!==(int) $payment->subscriber_id
            || ! DB::table('financial_posting_events')->where('scope_key','water')->where('source_type','ledger_transaction')
                ->where('leg','subscriber')->where('source_id',(string) $original->id)
                ->where('amount_minor',AccountMoney::stored($payment))->lockForUpdate()->first()
            || DB::table('transactions')->where('reference_type',Payment::class)->where('reference_id',$id)
                ->where('type','payment_reversal')->exists()) {
            throw new DomainException('cash_refund_permit_source');
        }
        $bank=DB::table('treasury_accounts')->where('id',$account)->lockForUpdate()->first();
        if (! $bank || $bank->channel!=='cash' || $bank->opening_on>$date
            || DB::table('treasury_accounts')->where('opening_reference',$reference)->exists()
            || DB::table('treasury_postings')->where('evidence_reference',$reference)->exists()
            || DB::table('audit_events')->where('event',CompletedCashRefundRequest::EVENT)
                ->where(fn($q)=>$q->where('entity_id',$uuid)->orWhere('after->reference',$reference))->exists()) {
            throw new DomainException('cash_refund_permit_destination');
        }
        $prior=0;
        foreach (PaymentRefund::query()->where('payment_id',$id)->orderBy('id')->lockForUpdate()->get() as $refund) {
            $prior=\App\Support\SignedMinor::add($prior,AccountMoney::stored($refund));
        }
        if ($minor>AccountMoney::stored($payment)-$prior
            || $minor>app(TransactionService::class)->accountBalanceMinor($subscriber)
            || DB::table('invoices')->where('subscriber_id',$subscriber->id)->whereNull('deleted_at')
                ->whereNotIn('status',['draft','cancelled'])->whereColumn('amount_paid','<','total_amount')->exists()) {
            throw new DomainException('cash_refund_permit_capacity');
        }
        $liquidity=app(HeldCashReservation::class)->ordinaryOutflowProof($account,$minor,$date);
        // Each potentially affected active-release account is independently
        // checked again if the SQL allocation restores reserved credit.
        $margins=[];
        $affected=DB::table('held_cash_active_releases as a')->join('treasury_held_cash_credits as c','c.id','=','a.credit_id')
            ->where('c.subscriber_id',$subscriber->id)->select('a.treasury_account_id')->orderBy('a.treasury_account_id')
            ->lockForUpdate()->get()->pluck('treasury_account_id')->unique();
        foreach ($affected as $affectedAccount) {
            $current=app(ActiveHeldCashRelease::class)->currentLiquidity((int)$affectedAccount);
            $margins['a'.(int)$affectedAccount]=$current['margin_minor'];
        }
        ksort($margins,SORT_STRING);
        $watermark=json_decode(DB::selectOne('SELECT '.self::watermarkSql().' AS evidence')->evidence,true,512,JSON_THROW_ON_ERROR);
        return ['operation'=>self::OPERATION,'scope'=>'water','currency'=>'YER','actor_id'=>(int) $actor->id,
            'receipt_id'=>$id,'subscriber_id'=>(int) $payment->subscriber_id,'treasury_account_id'=>$account,
            'amount_minor'=>$minor,'source_uuid'=>$payment->sync_uuid,'operation_uuid'=>$uuid,
            'effective_on'=>$date,'reference'=>$reference,'method'=>'treasury_cash','reason'=>$reason,'evidence'=>$evidence,
            'period_id'=>(int) $period->id,'period_version'=>(int) $period->version,'fence_epoch'=>(int) $scope->fence_epoch,
            'liquidity'=>$liquidity,'affected_margins'=>(object)$margins,'source_watermark'=>$watermark];
    }
}
