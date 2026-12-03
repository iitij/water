<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\Reading;
use App\Models\User;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/** Narrow staging authority endpoint. No Sanctum activity updates, session
 * authentication, general HTTP dispatch, or access to runtime credentials.
 * A permit is issued only for a persisted, authenticated reading intent. */
final class ReadingInvoiceAuthorityEndpoint
{
    public const PATH = 'api/financial-authority/reading-invoice';

    public function respond(Request $request): JsonResponse
    {
        abort_unless(app()->environment(['testing','staging']),503);
        abort_unless($request->getRealMethod()==='POST' && $request->method()==='POST'
            && $request->path()===self::PATH,403);
        $issuer=app(RefundSourcePermitIssuer::class);
        try {
            $connection=$issuer->enter();
        } catch (\Throwable) {
            abort(503,'Invoice authority identity not verified.');
        }
        $data=$request->validate([
            'reading_id'=>['required_without_all:observation,subscriber,meter,financial_request','prohibits:observation,subscriber,meter,financial_request','integer','min:1'],
            'observation'=>['required_without_all:reading_id,subscriber,meter,financial_request','prohibits:reading_id,subscriber,meter,financial_request','array:meter_id,reading_date,actual_reading_date,current_reading,submitted_period_start,submitted_period_end,sync_uuid,notes,image_path'],
            'subscriber'=>['required_without_all:reading_id,observation,meter,financial_request','prohibits:reading_id,observation,meter,financial_request','array:square_id,name,phone,address,status,subscription_start_date,sync_uuid'],
            'meter'=>['required_without_all:reading_id,observation,subscriber,financial_request','prohibits:reading_id,observation,subscriber,financial_request','array:subscriber_id,unique_code,path_number,initial_reading,installed_at,status,sync_uuid,old_meter_id,removed_at,reason'],
            'financial_request'=>['required_without_all:reading_id,observation,subscriber,meter','prohibits:reading_id,observation,subscriber,meter','array:operation,arguments'],
        ]);
        $adminActor=null;
        $id=$secret=null;
        if ($request->hasHeader(FinancialAdminActionProof::HEADER)) {
            try {
                $adminActor=FinancialAdminActionProof::authorityActor($request,$data);
            } catch (\Throwable) {
                abort(403);
            }
        } else {
            $bearer=$request->bearerToken();
            abort_unless(is_string($bearer) && strlen($bearer)<=512 && str_contains($bearer,'|'),401);
            [$id,$secret]=explode('|',$bearer,2);
            abort_unless(ctype_digit($id) && $secret!=='',401);
        }
        try {
            $authorize=function () use ($id,$secret,$data,$request,$issuer,$connection,$adminActor): array {
                // Acquire the common scope before locks on identity or reading data.
                $issuer->assertLocked($connection);
                $scope=DB::table('financial_scopes')->where('scope_key','water')->lockForUpdate()->first();
                if (! $scope || $scope->mode!=='ACTIVE' || $scope->active_freeze_uuid!==null) {
                    throw new DomainException('invoice_authority_scope');
                }
                if ($adminActor!==null) {
                    $actor=User::query()->lockForUpdate()->find($adminActor);
                    abort_unless($actor && !$actor->isDisabled(),403);
                    $actor->setRelation('roles',$actor->roles()->lockForUpdate()->get());
                    abort_unless($actor->hasRole('super_admin'),403);
                    if (isset($data['financial_request'])) {
                        auth('sanctum')->setUser($actor);
                        try {
                            return $this->financialPermit($actor,$data['financial_request'],$issuer,$connection);
                        } finally {
                            app('auth')->forgetGuards();
                        }
                    }
                } else {
                $token=PersonalAccessToken::query()->lockForUpdate()->find($id);
                $expiration=config('sanctum.expiration');
                abort_unless($token && hash_equals($token->token,hash('sha256',$secret))
                    && $token->tokenable_type===(new User())->getMorphClass()
                    && (! $token->expires_at || $token->expires_at->isFuture())
                    && (! $expiration || $token->created_at->gt(now()->subMinutes((int) $expiration))),401);
                $actor=User::query()->lockForUpdate()->find($token->tokenable_id);
                abort_unless($actor && ! $actor->isDisabled(),401);
                $device=$request->header('X-Device-Id');
                if (is_string($device) && $device!=='') {
                    $row=Device::query()->where('device_uuid',substr($device,0,80))->lockForUpdate()->first();
                    abort_if($row && ($row->isRevoked() || (int) $row->user_id!==(int) $actor->id),401);
                }
                if (isset($data['financial_request'])) {
                    // Existing settlement planners also verify the Sanctum principal.
                    // Bind only the bearer principal already proved above; do not
                    // run Sanctum middleware or write token activity on this account.
                    if (in_array($data['financial_request']['operation']??null,['shortage_propose_recover','custody_shortage_recovery','shortage_propose_loss','shortage_approve_loss','refund_doc_request','refund_doc_close_request','refund_doc_propose','refund_doc_revise','refund_doc_record_doc','refund_doc_review_doc','refund_source_attestation','refund_doc_revise_group','refund_batch_approval','collection_claim_submit','collection_claim_reject','collection_late_submit','collection_late_reject'],true)) {
                        auth('sanctum')->setUser($actor->withAccessToken($token));
                        try {
                            return $this->financialPermit($actor,$data['financial_request'],$issuer,$connection);
                        } finally {
                            app('auth')->forgetGuards();
                        }
                    }
                    return $this->financialPermit($actor,$data['financial_request'],$issuer,$connection);
                }
                }
                if (isset($data['meter'])) {
                    $replacement=array_intersect(['old_meter_id','removed_at','reason'],array_keys($data['meter']))!==[];
                    $doc=$replacement?app(MeterReplacementPermitIssuer::class)->locked($actor,$data['meter'],$connection)
                        :app(MeterBirthPermitIssuer::class)->locked($actor,$data['meter'],$connection);
                    $ticket=$issuer->issueLocked($connection,$doc['actor_id'],$doc['period_id'],
                        CashRefundPermitIssuer::payload($doc),$doc['operation']);
                    return ['permit'=>$ticket,'operation'=>$doc['operation']];
                }
                if (isset($data['subscriber'])) {
                    $doc=app(SubscriberBirthPermitIssuer::class)->locked($actor,$data['subscriber'],$connection);
                    $ticket=$issuer->issueLocked($connection,$doc['actor_id'],$doc['period_id'],
                        CashRefundPermitIssuer::payload($doc),SubscriberBirthPermitIssuer::OPERATION);
                    return ['permit'=>$ticket,'operation'=>SubscriberBirthPermitIssuer::OPERATION];
                }
                if (isset($data['observation'])) {
                    $doc=app(ReadingObservationPermitIssuer::class)->locked($actor,$data['observation'],$connection);
                    $ticket=$issuer->issueLocked($connection,$doc['actor_id'],$doc['period_id'],
                        CashRefundPermitIssuer::payload($doc),ReadingObservationPermitIssuer::OPERATION);
                    return ['permit'=>$ticket,'sync_uuid'=>$doc['arguments'][10]];
                }
                if ($adminActor!==null) FinancialAdminActionProof::authorityActor($request,$data);
                $reading=Reading::query()->findOrFail((int) $data['reading_id']);
                abort_unless((int) $reading->created_by===(int) $actor->id,403);
                $meter=$reading->meter;
                if (! $meter || ! $meter->subscriber) throw new DomainException('invoice_authority_meter');
                $audit=AuditEvent::query()->where('event','financial.reading_auto_invoice_intent')
                    ->where('entity_type',Reading::class)->where('entity_id',(string) $reading->id)
                    ->lockForUpdate()->sole();
                $intent=$audit->after;
                if (! is_array($intent['pending'] ?? null) || ! is_string($intent['operation_uuid'] ?? null)
                    || ! array_key_exists('notes',$intent)) {
                    throw new DomainException('invoice_authority_intent');
                }
                $selected=array_column($intent['pending'],0);
                $document=app(InvoiceIssuePermitIssuer::class)->locked($actor,(int) $meter->subscriber_id,
                    (int) $meter->id,$intent['operation_uuid'],$intent['notes'],$selected,(int) $reading->id,$connection);
                $ticket=$issuer->issueLocked($connection,$document['actor_id'],$document['period_id'],
                    InvoiceIssuePermitIssuer::payload($document),InvoiceIssuePermitIssuer::OPERATION);
                return ['permit'=>$ticket,'operation_uuid'=>$document['operation_uuid']];
            };
            $operation=$data['financial_request']['operation']??null;
            if (in_array($operation,['treasury_opening','collector_funding','treasury_dispatch','treasury_receive','cash_handover','cash_session_open','cash_session_close','cash_session_decision','cash_count','cash_review','cash_adjustment','held_assign','held_authorize','held_cancel','held_payout','held_credit','held_release_propose','held_release_withdraw','held_release_decide','held_release_activation','shortage_propose_recover','custody_shortage_recovery','shortage_propose_loss','shortage_approve_loss','refund_doc_request','refund_doc_close_request','refund_doc_propose','refund_doc_revise','refund_doc_record_doc','refund_doc_review_doc','refund_source_attestation','refund_doc_revise_group','refund_batch_approval','collection_claim_submit','collection_claim_reject','collection_late_submit','collection_late_reject'],true)) {
                $arguments=$data['financial_request']['arguments']??[];
                $date=in_array($operation,['collector_funding','cash_session_open','cash_session_close','cash_session_decision','cash_count','cash_review','cash_adjustment','held_release_propose','held_release_withdraw','held_release_decide','held_release_activation','shortage_propose_recover','custody_shortage_recovery','shortage_propose_loss','shortage_approve_loss','refund_doc_close_request','refund_doc_propose','refund_doc_revise','refund_doc_record_doc','refund_doc_review_doc','refund_source_attestation','refund_doc_revise_group','refund_batch_approval','collection_claim_submit','collection_claim_reject','collection_late_submit','collection_late_reject'],true)?now('Asia/Aden')->toDateString():($arguments['day']??null);
                if (!is_string($date)) throw new DomainException('financial_authority_date');
                $result=app(FinancialWriteGate::class)->withinOpenPeriod('water',$date,now()->toDateTimeImmutable(),$authorize);
            } else {
                $result=DB::transaction($authorize);
            }
        } catch (DomainException) {
            abort(409,'Reading invoice authorization rejected.');
        }
        return response()->json($result,200,['Cache-Control'=>'no-store','Pragma'=>'no-cache']);
    }

    /** Fixed typed dispatch, not arbitrary method invocation. Each issuer
     * re-derives locked source facts and permissions on the isolated account. */
    private function financialPermit(User $actor,array $input,RefundSourcePermitIssuer $issuer,int $connection): array
    {
        $input=\Illuminate\Support\Facades\Validator::make($input,[
            'operation'=>['required','in:cash_receipt,receipt_void,invoice_cancel,receipt_transfer,cash_refund,bank_refund,receipt_void_request,receipt_void_reject,treasury_opening,collector_funding,treasury_dispatch,treasury_receive,cash_handover,cash_session_open,cash_session_close,cash_session_decision,cash_count,cash_review,cash_adjustment,held_assign,held_authorize,held_cancel,held_payout,held_credit,held_release_propose,held_release_withdraw,held_release_decide,held_release_activation,shortage_propose_recover,custody_shortage_recovery,shortage_propose_loss,shortage_approve_loss,refund_doc_request,refund_doc_close_request,refund_doc_propose,refund_doc_revise,refund_doc_record_doc,refund_doc_review_doc,refund_source_attestation,refund_doc_revise_group,refund_batch_approval,collection_claim_submit,collection_claim_reject,collection_late_submit,collection_late_reject,collection_settlement,collection_settlement_preview'],
            'arguments'=>['required','array'],
        ])->validate();
        $operation=$input['operation'];
        if (in_array($operation,['collection_claim_submit','collection_claim_reject','collection_late_submit','collection_late_reject','collection_settlement','collection_settlement_preview'],true)) {
            return $this->collectionPermit($actor,$operation,$input['arguments'],$connection);
        }
        if (in_array($operation,['shortage_propose_recover','custody_shortage_recovery','shortage_propose_loss','shortage_approve_loss','refund_doc_request','refund_doc_close_request','refund_doc_propose','refund_doc_revise','refund_doc_record_doc','refund_doc_review_doc','refund_source_attestation','refund_doc_revise_group','refund_batch_approval','collection_claim_submit','collection_claim_reject','collection_late_submit','collection_late_reject'],true)) {
            return $this->settlementPermit($actor,$operation,$input['arguments'],$connection);
        }
        if (in_array($operation,['held_assign','held_authorize','held_cancel','held_payout','held_credit','held_release_propose','held_release_withdraw','held_release_decide','held_release_activation'],true)) {
            return $this->heldPermit($actor,$operation,$input['arguments'],$connection);
        }
        if (in_array($operation,['cash_session_open','cash_session_close','cash_session_decision','cash_count','cash_review','cash_adjustment'],true)) {
            return $this->cashControlPermit($actor,$operation,$input['arguments'],$connection);
        }
        if (in_array($operation,['treasury_opening','collector_funding','treasury_dispatch','treasury_receive','cash_handover'],true)) {
            return $this->treasuryPermit($actor,$operation,$input['arguments'],$issuer,$connection);
        }
        $id=['required','integer','min:1'];
        $optionalId=['nullable','integer','min:1'];
        $uuid=['required','string','regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'];
        $reason=['required','string','min:10','max:1000'];
        $evidence=['required','string','min:10','max:2000'];
        $date=['required','date_format:Y-m-d'];
        $rules=match($operation) {
            'cash_receipt'=>['subscriber_id'=>$id,'amount'=>['required','string','regex:/\A\d{1,10}(?:\.\d{1,2})?\z/'],
                'uuid'=>$uuid,'day'=>$date,'session_id'=>$optionalId,'invoice_id'=>$optionalId,'meter_id'=>$optionalId,
                'reference'=>['nullable','string','max:150'],'reason'=>['nullable','string','max:1000'],
                'notes'=>['nullable','string','max:2000'],'deferred'=>['required','boolean']],
            'receipt_void'=>['id'=>$id,'uuid'=>$uuid,'reason'=>$reason,'notes'=>['nullable','string','max:1000'],'request_id'=>$optionalId],
            'receipt_void_request'=>['id'=>$id,'uuid'=>$uuid,'reason'=>$reason],
            'receipt_void_reject'=>['id'=>$id,'request_id'=>$id,'notes'=>['nullable','string','max:1000']],
            'invoice_cancel'=>['id'=>$id,'uuid'=>$uuid,'reason'=>$reason],
            'receipt_transfer'=>['id'=>$id,'destination'=>$id,'uuid'=>$uuid,'reason'=>$reason,'evidence'=>$evidence],
            'cash_refund','bank_refund'=>['id'=>$id,'account'=>$id,'minor'=>['required','integer','min:1','max:999999999999'],
                'reference'=>['required','string','min:3','max:150'],'day'=>$date,'uuid'=>$uuid,'reason'=>$reason,'evidence'=>$evidence],
        };
        $args=$input['arguments'];
        if (array_diff(array_keys($args),array_keys($rules))!==[]) {
            throw new DomainException('financial_authority_arguments_invalid');
        }
        $a=\Illuminate\Support\Facades\Validator::make($args,$rules)->validate();
        $nullableId=static fn(string $key): ?int => isset($a[$key])?(int)$a[$key]:null;
        if ($operation==='receipt_void_request' || $operation==='receipt_void_reject') {
            $request=$operation==='receipt_void_request';
            $ticket=app(GatedReceiptVoidWriter::class)->prepareDecisionLocked($actor,(int)$a['id'],$request?'request':'reject',
                $a['reason']??null,$a['notes']??null,$nullableId('request_id'),$a['uuid']??null,$connection);
            return ['permit'=>$ticket,'operation'=>$operation]+($request?['operation_uuid'=>$a['uuid']]:['request_id'=>(string)$a['request_id']]);
        }
        [$class,$arguments]=match($operation) {
            'cash_receipt'=>[OrdinaryCashReceiptPermitIssuer::class,[(int)$a['subscriber_id'],$a['amount'],$a['uuid'],$a['day'],
                $nullableId('session_id'),$nullableId('invoice_id'),$nullableId('meter_id'),$a['reference']??null,$a['reason']??null,$a['notes']??null,(bool)$a['deferred']]],
            'receipt_void'=>[ReceiptVoidPermitIssuer::class,[(int)$a['id'],$a['uuid'],$a['reason'],$a['notes']??null,$nullableId('request_id')]],
            'invoice_cancel'=>[InvoiceCancellationPermitIssuer::class,[(int)$a['id'],$a['uuid'],$a['reason']]],
            'receipt_transfer'=>[ReceiptTransferPermitIssuer::class,[(int)$a['id'],(int)$a['destination'],$a['uuid'],$a['reason'],$a['evidence']]],
            'cash_refund','bank_refund'=>[$operation==='cash_refund'?CashRefundPermitIssuer::class:BankRefundPermitIssuer::class,
                [(int)$a['id'],(int)$a['account'],(int)$a['minor'],$a['reference'],$a['day'],$a['uuid'],$a['reason'],$a['evidence']]],
        };
        $document=app($class)->locked($actor,...[...$arguments,$connection]);
        if ($document['operation']!==$operation || $document['actor_id']!==(int)$actor->id
            || ($document['operation_uuid']??$document['source_uuid']??null)!==$a['uuid']) {
            throw new DomainException('financial_authority_document_mismatch');
        }
        $ticket=$issuer->issueLocked($connection,$document['actor_id'],$document['period_id'],$class::payload($document),$operation);
        return ['permit'=>$ticket,'operation'=>$operation,'operation_uuid'=>$a['uuid']];
    }

    private function treasuryPermit(User $actor,string $operation,array $args,RefundSourcePermitIssuer $issuer,int $connection): array
    {
        $context=FinancialWriteGate::currentContext();
        $id=['required','integer','min:1'];
        $rules=['uuid'=>['required','string','regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'],
            'day'=>['required','date_format:Y-m-d'],'amount'=>['required','string','regex:/\A\d{1,12}(?:\.\d{1,2})?\z/'],
            'reference'=>['required','string','min:3','max:150'],'evidence'=>['required','string','min:10','max:2000']]+match($operation) {
            'treasury_opening'=>['code'=>['required','string','max:50'],'name'=>['required','string','max:150'],'channel'=>['required','in:cash,bank']],
            'collector_funding'=>['account_id'=>$id,'collector_id'=>$id,'square_id'=>['nullable','integer','min:1'],'notes'=>['nullable','string','max:1000']],
            'treasury_dispatch'=>['from_account_id'=>$id,'to_account_id'=>$id],
            'treasury_receive'=>['transfer_id'=>$id],
            'cash_handover'=>['session_id'=>$id,'account_id'=>$id],
        };
        if (array_diff(array_keys($args),array_keys($rules))!==[]) throw new DomainException('financial_authority_arguments_invalid');
        $a=\Illuminate\Support\Facades\Validator::make($args,$rules)->validate();
        if ($a['day']!==$context['effective_on']) throw new DomainException('financial_authority_date');
        $minor=\App\Support\CashCustodyAmounts::input($a['amount'],'amount',\App\Support\DecimalDomain::D14,
            $operation==='treasury_opening'?0:1,digitsOnly:true);
        $ref=mb_strtoupper(trim($a['reference']));
        $proof=trim($a['evidence']);
        if ($operation==='cash_handover') {
            $ticket=app(GatedCashHandoverWriter::class)->prepareWithinVerifierGate($actor,(int)$a['session_id'],(int)$a['account_id'],
                $a['amount'],$ref,$a['day'],$proof,$a['uuid'],now()->toDateTimeImmutable(),$connection);
        } else {
            if ($operation==='treasury_opening') {
                $record=['code'=>mb_strtoupper(trim($a['code'])),'name'=>trim($a['name']),'channel'=>$a['channel'],
                    'opening_on'=>$a['day'],'opening_minor'=>$minor,'opening_reference'=>$ref,'opening_evidence'=>$proof,'opened_by'=>(int)$actor->id];
                $document=app(TreasuryOpeningFundingPermitIssuer::class)->locked($actor,$operation,$record,$a['uuid'],$connection);
            } elseif ($operation==='collector_funding') {
                $record=['account_id'=>(int)$a['account_id'],'collector_id'=>(int)$a['collector_id'],'amount_minor'=>$minor,
                    'reference'=>$ref,'evidence'=>$proof,'square_id'=>isset($a['square_id'])?(int)$a['square_id']:null,'notes'=>$a['notes']??null];
                $document=app(TreasuryOpeningFundingPermitIssuer::class)->locked($actor,$operation,$record,$a['uuid'],$connection);
            } else {
                $dispatch=$operation==='treasury_dispatch';
                $record=['amount_minor'=>$minor,'reference'=>$ref,'evidence'=>$proof,($dispatch?'dispatched_on':'received_on')=>$a['day']]
                    +($dispatch?['from_account_id'=>(int)$a['from_account_id'],'to_account_id'=>(int)$a['to_account_id'],'dispatched_by'=>(int)$actor->id]
                    :['treasury_transfer_id'=>(int)$a['transfer_id'],'received_by'=>(int)$actor->id]);
                $document=app(TreasuryTransferPermitIssuer::class)->locked($actor,$dispatch?'dispatch':'receive',$record,$a['uuid'],$connection);
            }
            if ($document['operation']!==$operation || $document['actor_id']!==(int)$actor->id
                || $document['operation_uuid']!==$a['uuid']) throw new DomainException('financial_authority_document_mismatch');
            $ticket=$issuer->issueLocked($connection,$document['actor_id'],$document['period_id'],CashRefundPermitIssuer::payload($document),$operation);
        }
        return ['permit'=>$ticket,'operation'=>$operation,'operation_uuid'=>$a['uuid']];
    }

    private function cashControlPermit(User $actor,string $operation,array $args,int $connection): array
    {
        $id=['required','integer','min:1'];
        $amount=['required','string','regex:/\A\d{1,12}(?:\.\d{1,2})?\z/'];
        $notes=['nullable','string','max:1000'];
        $reference=['required','string','min:3','max:150'];
        $evidence=['required','string','min:10','max:2000'];
        $rules=match($operation) {
            'cash_session_open'=>['amount'=>$amount,'square_id'=>['nullable','integer','min:1'],'notes'=>$notes],
            'cash_session_close'=>['id'=>$id,'amount'=>$amount,'notes'=>$notes],
            'cash_session_decision'=>['id'=>$id,'approve'=>['required','boolean'],'notes'=>$notes],
            'cash_count'=>['id'=>$id,'amount'=>$amount,'reference'=>$reference,'evidence'=>$evidence],
            'cash_review'=>['id'=>$id,'accept'=>['required','boolean'],'evidence'=>$evidence],
            'cash_adjustment'=>['id'=>$id,'reference'=>$reference,'evidence'=>$evidence,
                'classification'=>['required','in:confirmed_cash_loss,unattributed_cash_held'],'reason'=>['required','string','min:20','max:500'],
                'uuid'=>['required','string','regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/']],
        };
        if (array_diff(array_keys($args),array_keys($rules))!==[]) throw new DomainException('financial_authority_arguments_invalid');
        $a=\Illuminate\Support\Facades\Validator::make($args,$rules)->validate();
        foreach (['id','square_id'] as $key) if (isset($a[$key])) $a[$key]=(int)$a[$key];
        foreach (['approve','accept'] as $key) if (isset($a[$key])) $a[$key]=(bool)$a[$key];
        if ($operation==='cash_adjustment') {
            $ticket=app(GatedCashCountAdjustmentWriter::class)->prepareWithinVerifierGate($actor,$a['id'],$a['reference'],
                $a['classification'],$a['reason'],$a['evidence'],$a['uuid'],now()->toDateTimeImmutable(),$connection);
            return ['permit'=>$ticket,'operation'=>$operation,'operation_uuid'=>$a['uuid']];
        }
        $ticket=str_starts_with($operation,'cash_session_')
            ?app(CashSessionService::class)->prepareWithinVerifierGate($actor,$operation,$a,$connection)
            :app(TreasuryCashCountService::class)->prepareWithinVerifierGate($actor,$operation,$a,$connection);
        $subject=match($operation) {
            'cash_session_open'=>(string)$actor->id,
            'cash_count'=>mb_strtoupper(trim($a['reference'])),
            default=>(string)$a['id'],
        };
        return ['permit'=>$ticket,'operation'=>$operation,'subject'=>$subject];
    }

    private function heldPermit(User $actor,string $operation,array $args,int $connection): array
    {
        $id=['required','integer','min:1'];
        $uuid=['required','string','regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'];
        $amount=['minor'=>['required','integer','min:1','max:99999999999999'],'reference'=>['required','string','min:3','max:150']];
        $day=['day'=>['required','date_format:Y-m-d']];
        $rules=['uuid'=>$uuid,'evidence'=>['required','string','min:20','max:4000']]+match($operation) {
            'held_assign'=>$day+$amount+['liability_id'=>$id,'subscriber_id'=>$id],
            'held_authorize'=>$day+$amount+['assignment_uuid'=>$uuid,'executor_id'=>$id],
            'held_cancel'=>$day,
            'held_payout','held_credit'=>$day+$amount+['assignment_uuid'=>$uuid],
            'held_release_propose'=>$amount+['account_id'=>$id,'credit_id'=>$id],
            'held_release_withdraw'=>['account_id'=>$id],
            'held_release_decide','held_release_activation'=>['account_id'=>$id,'proposal_uuid'=>$uuid],
        };
        if (array_diff(array_keys($args),array_keys($rules))!==[]) throw new DomainException('financial_authority_arguments_invalid');
        $a=\Illuminate\Support\Facades\Validator::make($args,$rules)->validate();
        foreach (['minor','account_id','credit_id','liability_id','subscriber_id','executor_id'] as $key)
            if (isset($a[$key])) $a[$key]=(int)$a[$key];
        $service=str_starts_with($operation,'held_release_')?app(HeldCashReleaseProposalService::class):app(TreasuryHeldCashLiabilityService::class);
        $ticket=$service->prepareWithinVerifierGate($actor,$operation,$a,$connection);
        return ['permit'=>$ticket,'operation'=>$operation,'operation_uuid'=>$a['uuid']];
    }

    private function settlementPermit(User $actor,string $operation,array $args,int $connection): array
    {
        $id=['required','integer','min:1'];
        $uuid=['required','string','regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'];
        $reference=['required','string','min:3','max:150'];
        $reason=['required','string','min:10','max:1000'];
        $evidence=['required','string','min:10','max:2000'];
        $rules=match($operation) {
            'refund_doc_record_doc'=>['uuid'=>$uuid,'proposal_id'=>$id,'reference'=>$reference,'document_base64'=>['required','string','max:6990508']],
            'refund_doc_review_doc'=>['uuid'=>$uuid,'proposal_id'=>$id,'document_id'=>$id,'reference'=>$reference,
                'document_base64'=>['required','string','max:6990508'],'confirmation'=>['required','string','min:20','max:2000']],
            'refund_source_attestation'=>['uuid'=>$uuid,'proposal_id'=>$id,'document_id'=>$id,'issuer'=>['required','string','min:3','max:64'],
                'source_reference'=>$reference,'signature'=>['required','string','size:88'],'substantive_review'=>['required','string','min:20','max:2000']],
            'refund_doc_revise_group'=>['account_id'=>$id,'count_id'=>$id,'predecessors'=>['required','array','min:2','max:50'],'evidence'=>['required','string','min:20','max:2000']],
            'refund_batch_approval'=>['account_id'=>$id,'proposal_ids'=>['required','array','min:1','max:50'],
                'attestation_ids'=>['required','array','min:1','max:50'],'confirmation'=>['required','string','min:20','max:2000']],
            'shortage_propose_recover'=>['id'=>$id,'account_id'=>$id,'uuid'=>$uuid,'reference'=>$reference,'evidence'=>$evidence,
                'minor'=>['nullable','integer','min:1','max:99999999999999']],
            'custody_shortage_recovery'=>['id'=>$id,'uuid'=>$uuid],
            'shortage_propose_loss'=>['id'=>$id,'reason'=>$reason,'evidence'=>$evidence],
            'shortage_approve_loss'=>['id'=>$id],
            'refund_doc_request'=>['uuid'=>$uuid,'payment_id'=>$id,'account_id'=>$id,
                'amount'=>['required','string','regex:/\A\d{1,10}(?:\.\d{1,2})?\z/'],
                'reference'=>$reference,'reason'=>$reason,'evidence'=>$evidence,'day'=>['required','date_format:Y-m-d']],
            'refund_doc_close_request'=>['uuid'=>$uuid,'decision'=>['required','in:rejected,withdrawn'],
                'reason'=>['required','string','min:20','max:2000']],
            'refund_doc_propose','refund_doc_revise'=>['uuid'=>$uuid,'count_id'=>$id,
                'classification'=>['required','in:no_disbursement,cash_returned,posting_required'],
                'evidence'=>['required','string','min:20','max:2000'],
                'supersedes_id'=>$operation==='refund_doc_revise'?$id:['prohibited']],
        };
        if (array_diff(array_keys($args),array_keys($rules))!==[]) throw new DomainException('financial_authority_arguments_invalid');
        $a=\Illuminate\Support\Facades\Validator::make($args,$rules)->validate();
        foreach (['id','account_id','minor','payment_id','count_id','supersedes_id','proposal_id','document_id'] as $key) if (isset($a[$key])) $a[$key]=(int)$a[$key];
        foreach (['predecessors','proposal_ids','attestation_ids'] as $key) {
            if (!isset($a[$key])) continue;
            foreach ($a[$key] as $member=>$value) {
                if (!is_string($member) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',$member)
                    || !is_int($value) || $value<=0) throw new DomainException('financial_authority_group_members');
            }
            if (count(array_unique(array_values($a[$key])))!==count($a[$key])) throw new DomainException('financial_authority_group_members');
        }
        if (isset($a['document_base64'])) {
            $bytes=base64_decode($a['document_base64'],true);
            if ($bytes===false || base64_encode($bytes)!==$a['document_base64'] || strlen($bytes)<20 || strlen($bytes)>5*1024*1024)
                throw new DomainException('financial_authority_document_encoding');
            $a['bytes']=$bytes;
        }
        $ticket=match($operation) {
            'shortage_propose_recover'=>app(CustodyShortageRecoveryProposal::class)->prepareWithinVerifierGate($actor,$a,$connection),
            'custody_shortage_recovery'=>app(CustodyShortageRecoveryWriter::class)->prepareWithinVerifierGate($actor,$a,$connection),
            'shortage_propose_loss','shortage_approve_loss'=>app(CustodyShortageLossDecision::class)->prepareWithinVerifierGate($actor,$operation,$a,$connection),
            default=>app(CompletedCashRefundRequest::class)->prepareWithinVerifierGate($actor,$operation,$a,$connection),
        };
        $subject=match($operation) {
            'refund_doc_revise_group'=>(string)$a['count_id'],
            'refund_batch_approval'=>(string)$a['account_id'],
            default=>(string)($a['id']??''),
        };
        return ['permit'=>$ticket,'operation'=>$operation]+(isset($a['uuid'])?['operation_uuid'=>$a['uuid']]:['subject'=>$subject]);
    }

    private function collectionPermit(User $actor,string $operation,array $args,int $connection): array
    {
        $id=['required','integer','min:1'];
        $uuid=['required','string','regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'];
        $day=['required','date_format:Y-m-d'];
        $common=['sync_uuid'=>$uuid,'subscriber_id'=>$id,'invoice_id'=>['nullable','integer','min:1'],
            'amount'=>['required','string','regex:/\A\d{1,10}(?:\.\d{1,2})?\z/'],'notes'=>['nullable','string','max:2000']];
        $evidence=['required','string','min:10','max:2000'];
        $rules=match($operation) {
            'collection_claim_submit'=>$common+['payment_method'=>['required','in:bank_transfer,check'],
                'instrument_reference'=>['required','string','min:3','max:150'],'instrument_on'=>$day],
            'collection_late_submit'=>$common+['cash_session_id'=>$id,'meter_id'=>['nullable','integer','min:1'],
                'payment_date'=>['required','date'],'payment_method'=>['required','in:cash,bank_transfer,check'],
                'reference_number'=>['nullable','string','max:255'],'reason'=>['nullable','string','max:255']],
            'collection_claim_reject','collection_late_reject'=>['id'=>$id,'evidence'=>$evidence],
            'collection_settlement','collection_settlement_preview'=>['kind'=>['required','in:claim,late_bank,late_cash,already_counted'],'id'=>$id,
                'destination'=>$id,'line_id'=>['nullable','integer','min:1'],'day'=>$day,
                'reference'=>['required','string','min:3','max:150'],'bank_reference'=>['nullable','string','max:150'],
                'evidence'=>$evidence,'issuer'=>['required','string','regex:/\A[a-z0-9][a-z0-9_-]{2,63}\z/'],
                'signature'=>['required','string','size:88'],'uuid'=>$uuid],
        };
        if ($operation==='collection_settlement_preview') unset($rules['signature']);
        if (array_diff(array_keys($args),array_keys($rules))!==[]) throw new DomainException('financial_authority_arguments_invalid');
        $a=\Illuminate\Support\Facades\Validator::make($args,$rules)->validate();
        foreach (['id','destination','line_id','subscriber_id','invoice_id','cash_session_id','meter_id'] as $key)
            if (isset($a[$key])) $a[$key]=(int)$a[$key];
        if ($operation==='collection_settlement_preview') {
            // Export only bytes to be signed by the independent evidence owner.
            // No permit issuance, private key, mutation or authorization here.
            $keys=config('financial_candidate.settlement_source_public_keys',[]);
            $encoded=is_array($keys)?($keys[$a['issuer']]??null):null;
            $key=is_string($encoded)?base64_decode($encoded,true):false;
            if ($key===false || strlen($key)!==SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || base64_encode($key)!==$encoded)
                throw new DomainException('settlement_signature_untrusted');
            $document=app(CollectionSettlementDocument::class)->locked($actor,$a['kind'],$a['id'],$a['destination'],
                $a['line_id']??null,$a['day'],$a['reference'],$a['bank_reference']??null,$a['evidence'],$connection);
            if ($document['source_uuid']!==$a['uuid']) throw new DomainException('collection_settlement_uuid');
            $statement=CollectionSettlementSignature::statement($document,$a['issuer']);
            return ['operation'=>$operation,'operation_uuid'=>$document['source_uuid'],'statement'=>$statement,
                'statement_sha256'=>hash('sha256',$statement),'issuer_key_fingerprint'=>hash('sha256',$key)];
        }
        if ($operation==='collection_settlement') {
            $result=app(CollectionSettlementPermitIssuer::class)->locked($actor,$a['kind'],$a['id'],$a['destination'],$a['line_id']??null,
                $a['day'],$a['reference'],$a['bank_reference']??null,$a['evidence'],$a['issuer'],$a['signature'],$connection);
            if ($result['operation_uuid']!==$a['uuid']) throw new DomainException('collection_settlement_uuid');
            return $result;
        }
        $service=str_starts_with($operation,'collection_claim_')?app(NonCashClaimService::class):app(LateReceiptReviewService::class);
        $ticket=$service->prepareWithinVerifierGate($actor,$operation,$a,$connection);
        return ['permit'=>$ticket,'operation'=>$operation,'subject'=>$a['sync_uuid']??(string)$a['id']];
    }
}
