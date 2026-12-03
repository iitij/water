<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice;
use App\Models\User;
use App\Support\AccountMoney;
use DomainException;
use Illuminate\Support\Facades\DB;

final class InvoiceCancellationPermitIssuer
{
    public const OPERATION = 'invoice_cancel';

    public static function payload(array $document): string
    {
        ksort($document, SORT_STRING);
        return "water.invoice-cancel.v1\n".json_encode($document,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function prepare(User $actor, int $id, string $uuid, string $reason): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $issuer=app(RefundSourcePermitIssuer::class);
        $connection=$issuer->enter();
        return DB::transaction(function () use ($actor,$id,$uuid,$reason,$issuer,$connection): string {
            $document=$this->locked($actor,$id,$uuid,$reason,$connection);
            return $issuer->issueLocked($connection,$document['actor_id'],$document['period_id'],
                self::payload($document),self::OPERATION);
        });
    }

    public function locked(User $actor, int $id, string $uuid, string $reason, ?int $connection=null): array
    {
        $reason=trim($reason);
        if (DB::transactionLevel()!==1 || ! DB::connection()->getPdo()->inTransaction()
            || ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',$uuid)
            || mb_strlen($reason)<10 || mb_strlen($reason)>1000) {
            throw new DomainException('invoice_cancel_permit_context');
        }
        if ($connection!==null) app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        else FinancialWriteGate::currentContext();
        $day=now('Asia/Aden')->toDateString();
        $scope=DB::table('financial_scopes')->where('scope_key','water')->lockForUpdate()->first();
        $period=DB::table('financial_periods')->where('scope_key','water')->where('start_on','<=',$day)
            ->where('next_on','>',$day)->lockForUpdate()->first();
        if (! $scope || $scope->mode!=='ACTIVE' || $scope->active_freeze_uuid!==null || $scope->currency!=='YER'
            || $scope->timezone!=='Asia/Aden' || (int) $scope->calendar_version!==1 || ! $period || $period->state!=='OPEN'
            || DB::table('financial_period_closures')->where('period_id',$period->id)->exists()
            || DB::table('financial_close_commands')->where('period_id',$period->id)->where('action','approve')->exists()
            || ! DB::table('payment_issuance_locks')->where('id',1)->lockForUpdate()->first()) {
            throw new DomainException('invoice_cancel_permit_period');
        }
        $actor=User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if($actor->isDisabled(),403);
        $actor->setRelation('roles',$actor->roles()->lockForUpdate()->get());
        abort_unless($actor->hasRole('super_admin') || $actor->can('Delete:Invoice'),403);
        $candidate=Invoice::query()->findOrFail($id);
        \App\Models\Subscriber::query()->lockForUpdate()->findOrFail($candidate->subscriber_id);
        $invoice=Invoice::query()->lockForUpdate()->findOrFail($id);
        if (in_array($invoice->status,['draft','cancelled'],true) || $invoice->meter_id===null
            || $invoice->retired_meter_id!==null || DB::table('financial_posting_operations')->where('operation_uuid',$uuid)->exists()) {
            throw new DomainException('invoice_cancel_permit_source');
        }
        return ['operation'=>self::OPERATION,'scope'=>'water','currency'=>'YER','actor_id'=>(int) $actor->id,
            'invoice_id'=>$id,'subscriber_id'=>(int) $invoice->subscriber_id,'meter_id'=>(int) $invoice->meter_id,
            'amount_minor'=>AccountMoney::stored($invoice,'total_amount'),'paid_minor'=>AccountMoney::stored($invoice,'amount_paid'),
            'bill_number'=>$invoice->bill_number,'status'=>$invoice->status,'operation_uuid'=>$uuid,'effective_on'=>$day,
            'reason'=>$reason,'period_id'=>(int) $period->id,'period_version'=>(int) $period->version,'fence_epoch'=>(int) $scope->fence_epoch];
    }
}
