<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\CashCustodyAmounts as Cash;
use App\Support\DecimalDomain;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Independent candidate authority for an exact physical transfer document.
 * Verifies recorded evidence; does not authorize movement of physical cash. */
final class TreasuryTransferPermitIssuer
{
    public const DISPATCH='treasury_dispatch';
    public const RECEIVE='treasury_receive';

    public function prepare(User $actor,string $kind,array $data,string $uuid,?int $transferId=null): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $boundary=app(RefundSourcePermitIssuer::class);
        $connection=$boundary->enter();
        if (! in_array($kind,['dispatch','receive'],true)) throw new DomainException('treasury_transfer_permit_kind');
        $date=$data[$kind==='dispatch'?'dispatched_on':'received_on'];
        $record=['amount_minor'=>Cash::input($data['amount'],'amount',DecimalDomain::D14,1,digitsOnly:true),
            'reference'=>mb_strtoupper(trim($data['reference'])),'evidence'=>trim($data['evidence']),
            ($kind==='dispatch'?'dispatched_on':'received_on')=>$date];
        $record += $kind==='dispatch'
            ? ['from_account_id'=>(int)$data['from_account_id'],'to_account_id'=>(int)$data['to_account_id'],'dispatched_by'=>(int)$actor->id]
            : ['treasury_transfer_id'=>$transferId,'received_by'=>(int)$actor->id];
        return app(FinancialWriteGate::class)->withinOpenPeriod('water',$date,now()->toDateTimeImmutable(),function () use ($boundary,$connection,$actor,$kind,$record,$uuid): string {
            $document=$this->locked($actor,$kind,$record,$uuid,$connection);
            return $boundary->issueLocked($connection,$document['actor_id'],$document['period_id'],CashRefundPermitIssuer::payload($document),$document['operation']);
        });
    }

    public function locked(User $actor,string $kind,array $record,string $uuid,?int $connection=null): array
    {
        $context=FinancialWriteGate::currentContext();
        if ($connection!==null) app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        else FinancialWriteGate::requireConfiguredRuntimeContext();
        if (! in_array($kind,['dispatch','receive'],true) || ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',$uuid)) {
            throw new DomainException('treasury_transfer_permit_kind');
        }
        $dispatch=$kind==='dispatch';
        $actor=User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if($actor->isDisabled(),403);
        $actor->setRelation('roles',$actor->roles()->lockForUpdate()->get());
        app(TreasuryRegisterService::class)->authorize($actor);
        $date=$record[$dispatch?'dispatched_on':'received_on'];
        $minor=(int)$record['amount_minor'];
        $reference=$record['reference'];
        $evidence=$record['evidence'];
        if ($date!==$context['effective_on'] || $minor<=0 || $minor>99999999999999
            || $reference!==mb_strtoupper(trim($reference)) || mb_strlen($reference)<3 || mb_strlen($reference)>150
            || $evidence!==trim($evidence) || mb_strlen($evidence)<10 || mb_strlen($evidence)>2000
            || (int)$record[$dispatch?'dispatched_by':'received_by']!==(int)$actor->id
            || ! DB::table('payment_issuance_locks')->where('id',1)->lockForUpdate()->first()
            || DB::table('financial_posting_operations')->where('operation_uuid',$uuid)->exists()) {
            throw new DomainException('treasury_transfer_permit_context');
        }
        $transferId=$dispatch?null:(int)$record['treasury_transfer_id'];
        $sourceHash=null;
        if ($dispatch) {
            $from=(int)$record['from_account_id']; $to=(int)$record['to_account_id'];
        } else {
            $transfer=DB::table('treasury_transfers')->where('id',$transferId)->lockForUpdate()->sole();
            $from=(int)$transfer->from_account_id; $to=(int)$transfer->to_account_id;
            if ((int)$transfer->dispatched_by===(int)$actor->id || (int)$transfer->amount_minor!==$minor
                || $date<$transfer->dispatched_on || DB::table('treasury_transfer_receipts')->where('treasury_transfer_id',$transferId)->exists()) {
                throw new DomainException('treasury_transfer_permit_source');
            }
            $posting=DB::table('treasury_postings')->where('treasury_transfer_id',$transferId)->lockForUpdate()->sole();
            $leg=app(TreasuryTransferEvidence::class)->leg((int)$posting->id);
            $event=DB::table('financial_posting_events')->where('scope_key','water')->where('source_type','treasury_posting')
                ->where('source_id',$leg['source_id'])->where('leg','treasury')->lockForUpdate()->sole();
            if (! hash_equals($leg['source_hash'],$event->source_hash) || (int)$event->amount_minor!==$leg['amount_minor']) {
                throw new DomainException('treasury_transfer_permit_source');
            }
            $sourceHash=$leg['source_hash'];
        }
        $accounts=DB::table('treasury_accounts')->whereIn('id',[$from,$to])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($from===$to || $accounts->count()!==2 || $accounts[$from]->opening_on>$date || $accounts[$to]->opening_on>$date) {
            throw new DomainException('treasury_transfer_permit_destination');
        }
        foreach ([$from,$to] as $account) {
            if (! DB::table('financial_posting_events')->where('scope_key','water')->where('source_type','treasury_opening')
                ->where('source_id',(string)$account)->where('leg','opening')->exists()) throw new DomainException('treasury_transfer_permit_destination');
        }
        $liquidity=$dispatch?app(HeldCashReservation::class)->ordinaryOutflowProof($from,$minor,$date):null;
        $watermark=json_decode(DB::selectOne('SELECT '.CashRefundPermitIssuer::watermarkSql().' AS evidence')->evidence,true,512,JSON_THROW_ON_ERROR);
        return ['operation'=>$dispatch?self::DISPATCH:self::RECEIVE,'scope'=>'water','currency'=>'YER','actor_id'=>(int)$actor->id,
            'operation_uuid'=>$uuid,'transfer_id'=>$transferId,'from_account_id'=>$from,'to_account_id'=>$to,'amount_minor'=>$minor,
            'effective_on'=>$date,'reference'=>$reference,'evidence'=>$evidence,'dispatch_hash'=>$sourceHash,
            'period_id'=>$context['period_id'],'period_version'=>$context['version'],'fence_epoch'=>$context['epoch'],
            'liquidity'=>$liquidity,'source_watermark'=>$watermark];
    }
}
