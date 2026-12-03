<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\CashCustodyAmounts as Cash;
use App\Support\DecimalDomain;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Candidate independent authority for new opening documents and physical funding. */
final class TreasuryOpeningFundingPermitIssuer
{
    public const OPEN='treasury_opening';
    public const FUND='collector_funding';

    public function prepareOpening(User $actor,array $data,string $uuid): string
    {
        $record=['code'=>mb_strtoupper(trim($data['code'])),'name'=>trim($data['name']),
            'channel'=>$data['channel'],'opening_on'=>$data['opening_on'],
            'opening_minor'=>Cash::input($data['opening_amount'],'opening_amount',DecimalDomain::D14,digitsOnly:true),
            'opening_reference'=>mb_strtoupper(trim($data['opening_reference'])),'opening_evidence'=>trim($data['opening_evidence']),
            'opened_by'=>(int)$actor->id];
        return $this->prepare($actor,self::OPEN,$record,$uuid,$record['opening_on']);
    }

    public function prepareFunding(User $actor,int $account,array $data,string $uuid): string
    {
        $date=now('Asia/Aden')->toDateString();
        $record=['account_id'=>$account,'collector_id'=>(int)$data['collector_id'],
            'amount_minor'=>Cash::input($data['amount'],'amount',DecimalDomain::D14,1,digitsOnly:true),
            'reference'=>mb_strtoupper(trim($data['reference'])),'evidence'=>trim($data['evidence']),
            'square_id'=>isset($data['square_id'])?(int)$data['square_id']:null,'notes'=>$data['notes']??null];
        return $this->prepare($actor,self::FUND,$record,$uuid,$date);
    }

    private function prepare(User $actor,string $operation,array $record,string $uuid,string $date): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $issuer=app(RefundSourcePermitIssuer::class);
        $connection=$issuer->enter();
        return app(FinancialWriteGate::class)->withinOpenPeriod('water',$date,now()->toDateTimeImmutable(),
            function () use ($actor,$operation,$record,$uuid,$issuer,$connection): string {
                $document=$this->locked($actor,$operation,$record,$uuid,$connection);
                return $issuer->issueLocked($connection,$document['actor_id'],$document['period_id'],
                    CashRefundPermitIssuer::payload($document),$operation);
            });
    }

    public function locked(User $actor,string $operation,array $record,string $uuid,?int $connection=null): array
    {
        $context=FinancialWriteGate::currentContext();
        if ($connection!==null) app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        else FinancialWriteGate::requireConfiguredRuntimeContext();
        $actor=User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if($actor->isDisabled(),403);
        $actor->setRelation('roles',$actor->roles()->lockForUpdate()->get());
        app(TreasuryRegisterService::class)->authorize($actor);
        if (! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',$uuid)
            || ! DB::table('payment_issuance_locks')->where('id',1)->lockForUpdate()->first()
            || DB::table('financial_posting_operations')->where('operation_uuid',$uuid)->exists()) {
            throw new DomainException('treasury_opening_funding_permit_context');
        }
        $date=$context['effective_on'];
        $liquidity=null;
        $openingHash=null;
        if ($operation===self::OPEN) {
            $reference=$record['opening_reference']; $evidence=$record['opening_evidence'];
            if (! preg_match('/\A[A-Z0-9_-]{2,50}\z/',$record['code']) || mb_strlen(trim($record['name']))<2
                || mb_strlen($record['name'])>150 || ! in_array($record['channel'],['cash','bank'],true)
                || $record['opening_on']!==$date || (int)$record['opened_by']!==(int)$actor->id
                || $record['opening_minor']<0 || $record['opening_minor']>99999999999999
                || DB::table('treasury_accounts')->where('code',$record['code'])->exists()) throw new DomainException('treasury_opening_permit_source');
            $record['opened_by']=(int)$record['opened_by'];
        } elseif ($operation===self::FUND) {
            $reference=$record['reference']; $evidence=$record['evidence'];
            $account=DB::table('treasury_accounts')->where('id',$record['account_id'])->lockForUpdate()->sole();
            $collector=User::query()->lockForUpdate()->findOrFail($record['collector_id']);
            $minor=$record['amount_minor'];
            if ($collector->isDisabled() || $collector->id===$actor->id || $minor<=0 || $minor>99999999999999
                || $account->channel!=='cash' || $account->opening_on>$date || $date!==now('Asia/Aden')->toDateString()
                || DB::table('cash_sessions')->where('user_id',$collector->id)->where('state','open')->exists()
                || ($record['square_id']!==null && ! DB::table('squares')->where('id',$record['square_id'])->exists())
                || mb_strlen($record['notes']??'')>1000) throw new DomainException('collector_funding_permit_source');
            $opening=app(TreasuryOpeningFundingEvidence::class)->opening((int)$account->id,$account->opening_on);
            $event=DB::table('financial_posting_events')->where('scope_key','water')->where('source_type','treasury_opening')
                ->where('source_id',(string)$account->id)->where('leg','opening')->lockForUpdate()->sole();
            if (! hash_equals($opening['source_hash'],$event->source_hash) || (int)$event->amount_minor!==$opening['amount_minor']) {
                throw new DomainException('collector_funding_permit_source');
            }
            $openingHash=$opening['source_hash'];
            $liquidity=app(HeldCashReservation::class)->ordinaryOutflowProof((int)$account->id,$minor,$date);
        } else throw new DomainException('treasury_opening_funding_permit_kind');
        if ($reference!==mb_strtoupper(trim($reference)) || mb_strlen($reference)<3 || mb_strlen($reference)>150
            || $evidence!==trim($evidence) || mb_strlen($evidence)<10 || mb_strlen($evidence)>2000) throw new DomainException('treasury_opening_funding_permit_input');
        foreach (['treasury_accounts'=>'opening_reference','treasury_postings'=>'evidence_reference',
            'treasury_transfers'=>'reference','treasury_transfer_receipts'=>'reference','cash_handovers'=>'reference',
            'payment_refunds'=>'disbursement_reference','late_receipt_reviews'=>'evidence_reference','cash_session_fundings'=>'reference'] as $table=>$column) {
            if (DB::table($table)->where($column,$reference)->exists()) throw new DomainException('treasury_opening_funding_permit_reference');
        }
        $watermark=json_decode(DB::selectOne('SELECT '.CashRefundPermitIssuer::watermarkSql().' AS evidence')->evidence,true,512,JSON_THROW_ON_ERROR);
        return ['operation'=>$operation,'scope'=>'water','currency'=>'YER','actor_id'=>(int)$actor->id,'operation_uuid'=>$uuid,
            'effective_on'=>$date,'period_id'=>$context['period_id'],'period_version'=>$context['version'],'fence_epoch'=>$context['epoch'],
            'record'=>$record,'opening_hash'=>$openingHash,'liquidity'=>$liquidity,'source_watermark'=>$watermark];
    }
}
