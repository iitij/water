<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\AccountMoney;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Independent authority for a complete, cash-neutral account transfer. */
final class ReceiptTransferPermitIssuer
{
    public const OPERATION = 'receipt_transfer';

    public static function payload(array $document): string
    {
        ksort($document, SORT_STRING);
        return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function prepare(User $actor, int $id, int $destination, string $uuid, string $reason, string $evidence): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $issuer=app(RefundSourcePermitIssuer::class);
        $connection=$issuer->enter();
        return DB::transaction(function () use ($actor,$id,$destination,$uuid,$reason,$evidence,$issuer,$connection): string {
            $document=$this->locked($actor,$id,$destination,$uuid,$reason,$evidence,$connection);
            return $issuer->issueLocked($connection,$document['actor_id'],$document['period_id'],self::payload($document),self::OPERATION);
        });
    }

    public function locked(User $actor, int $id, int $destination, string $uuid, string $reason, string $evidence, ?int $connection=null): array
    {
        $reason=trim($reason);
        $evidence=trim($evidence);
        if (DB::transactionLevel()<1 || ! DB::connection()->getPdo()->inTransaction()
            || ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',$uuid)
            || mb_strlen($reason)<10 || mb_strlen($reason)>1000 || mb_strlen($evidence)<10 || mb_strlen($evidence)>2000) {
            throw new DomainException('receipt_transfer_permit_context');
        }
        if ($connection!==null) app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        else FinancialWriteGate::requireConfiguredRuntimeContext();
        $day=now('Asia/Aden')->toDateString();
        $scope=DB::table('financial_scopes')->where('scope_key','water')->lockForUpdate()->first();
        $period=DB::table('financial_periods')->where('scope_key','water')->where('start_on','<=',$day)
            ->where('next_on','>',$day)->lockForUpdate()->first();
        if (! $scope || $scope->mode!=='ACTIVE' || $scope->active_freeze_uuid!==null || $scope->currency!=='YER'
            || $scope->timezone!=='Asia/Aden' || (int) $scope->calendar_version!==1 || ! $period || $period->state!=='OPEN'
            || DB::table('financial_period_closures')->where('period_id',$period->id)->exists()
            || DB::table('financial_close_commands')->where('period_id',$period->id)->where('action','approve')->exists()
            || ! DB::table('payment_issuance_locks')->where('id',1)->lockForUpdate()->first()) {
            throw new DomainException('receipt_transfer_permit_period');
        }
        $actor=User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if($actor->isDisabled(),403);
        $actor->setRelation('roles',$actor->roles()->lockForUpdate()->get());
        abort_unless($actor->hasRole('super_admin') ||
            ($actor->can('cash_sessions.approve') && $actor->can('payments.void.approve')),403);
        $candidate=Payment::query()->findOrFail($id);
        $accounts=Subscriber::query()->whereIn('id',[$candidate->subscriber_id,$destination])->orderBy('id')->lockForUpdate()->get();
        $payment=Payment::query()->lockForUpdate()->findOrFail($id);
        if ($accounts->count()!==2 || (int) $candidate->subscriber_id!==(int) $payment->subscriber_id
            || $payment->isVoided() || $payment->hasPendingVoidRequest() || AccountMoney::stored($payment)<=0
            || DB::table('payment_account_transfers')->where('payment_id',$id)->exists()
            || DB::table('payment_refunds')->where('payment_id',$id)->exists()
            || DB::table('closed_cash_corrections')->where('duplicate_of_id',$id)->exists()
            || DB::table('treasury_bank_collections')->where('payment_id',$id)->exists()
            || DB::table('financial_posting_operations')->where('operation_uuid',$uuid)->exists()) {
            throw new DomainException('receipt_transfer_permit_source');
        }
        abort_if((int) $payment->user_id===(int) $actor->id,403);
        if ($payment->cash_session_id!==null) {
            $session=DB::table('cash_sessions')->where('id',$payment->cash_session_id)->lockForUpdate()->first();
            if (! $session || $session->state!=='approved') throw new DomainException('receipt_transfer_permit_source');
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
            throw new DomainException('receipt_transfer_permit_source');
        }
        return ['operation'=>self::OPERATION,'scope'=>'water','currency'=>'YER','actor_id'=>(int) $actor->id,
            'receipt_id'=>$id,'from_subscriber_id'=>(int) $payment->subscriber_id,'to_subscriber_id'=>$destination,
            'amount_minor'=>AccountMoney::stored($payment),'source_uuid'=>$payment->sync_uuid,'operation_uuid'=>$uuid,
            'effective_on'=>$day,'reason'=>$reason,'evidence'=>$evidence,'period_id'=>(int) $period->id,
            'period_version'=>(int) $period->version,'fence_epoch'=>(int) $scope->fence_epoch];
    }
}
