<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use DomainException;
use Illuminate\Http\Request;

/** Short-lived, exact-action delegation from the separately deployed web
 * authentication process. No bearer token, session cookie or DB credential
 * is shared with the runtime or source verifier. */
final class FinancialAdminActionProof
{
    public const HEADER='X-Water-Admin-Action';
    private const DOMAIN="water.admin-action.v1\n";

    public static function intent(string $action,int $id,array $data): array
    {
        if ($id<=0) throw new DomainException('admin_action_id');
        if (in_array($action,FinancialReviewEndpoint::ACTIONS,true))
            return FinancialReviewEndpoint::intent($action,$id,$data);
        if (in_array($action,['bank_statement_import','bank_statement_match','bank_fee_record'],true))
            return self::bankIntent($action,$id,$data);
        if (in_array($action,['collection_claim_clear','collection_late_bank_clear','collection_claim_preview','collection_late_bank_preview','collection_late_cash_clear','collection_late_cash_preview','collection_counted_clear','collection_counted_preview'],true))
            return self::collectionIntent($action,$id,$data);
        if (in_array($action,['held_assign','held_authorize','held_cancel','held_payout','held_credit',
            'held_release_propose','held_release_withdraw','held_release_activation'],true))
            return self::heldIntent($action,$id,$data);
        if ($action==='reading_observation') return self::readingIntent($id,$data);
        if ($action==='meter_replace') {
            $keys=['subscriber_id','unique_code','path_number','initial_reading','installed_at','status','sync_uuid','removed_at','reason'];
            if (array_diff($keys,array_keys($data))!==[] || array_diff(array_keys($data),$keys)!==[])
                throw new DomainException('admin_meter_replacement_fields');
            $body=MeterReplacementPermitIssuer::input(['old_meter_id'=>$id]+$data);
            return ['path'=>'api/meters/'.$id.'/replace','body'=>$body,'authority'=>['meter'=>$body]];
        }
        if ($action==='meter_birth') {
            $keys=['unique_code','path_number','initial_reading','installed_at','status','sync_uuid'];
            if (array_diff($keys,array_keys($data))!==[] || array_diff(array_keys($data),$keys)!==[])
                throw new DomainException('admin_meter_fields');
            $body=MeterBirthPermitIssuer::input(['subscriber_id'=>$id]+$data);
            return ['path'=>'api/meters','body'=>$body,'authority'=>['meter'=>$body]];
        }
        if ($action==='subscriber_birth') {
            $keys=['sync_uuid','name','phone','address','status','subscription_start_date'];
            if (array_diff($keys,array_keys($data))!==[] || array_diff(array_keys($data),$keys)!==[])
                throw new DomainException('admin_subscriber_fields');
            foreach ($data as $key=>$value) {
                if ($value===null && in_array($key,['phone','address','subscription_start_date'],true)) continue;
                if (!is_string($value)) throw new DomainException('admin_subscriber_fields');
                $data[$key]=trim($value);
                if ($data[$key]==='' && in_array($key,['phone','address','subscription_start_date'],true)) $data[$key]=null;
            }
            $body=SubscriberBirthPermitIssuer::input(['square_id'=>$id]+$data);
            return ['path'=>'api/subscribers','body'=>$body,'authority'=>['subscriber'=>$body]];
        }
        $keys=match($action) {
            'cash_count'=>['counted_amount','reference','evidence'],
            'cash_review'=>['accept','evidence'],
            'cash_adjustment'=>['operation_uuid','reference','classification','reason','evidence'],
            'cash_session_decision'=>['approve','notes'],
            'cash_handover'=>['operation_uuid','amount','reference','received_on','evidence','treasury_account_id'],
            'shortage_propose_recover'=>['account_id','amount','reference','evidence','operation_uuid'],
            'custody_shortage_recovery'=>['operation_uuid'],
            'shortage_propose_loss'=>['reason','evidence'],
            'shortage_approve_loss'=>[],
            'collection_late_reject'=>['approve','evidence'],
            'receipt_void_request'=>['intent_uuid','reason'],
            'receipt_void_immediate'=>['operation_uuid','reason'],
            'receipt_void_approve'=>['approve','request_id','operation_uuid','notes','request_reason'],
            'receipt_void_reject'=>['approve','request_id','notes'],
            'invoice_cancel'=>['operation_uuid','reason'],
            'receipt_refund'=>['operation_uuid','treasury_account_id','amount','disbursement_reference','method','disbursed_on','reason','evidence','disbursement_confirmed'],
            'receipt_transfer'=>['operation_uuid','to_subscriber_id','reason','evidence','no_new_cash_movement'],
            'cash_receipt'=>['sync_uuid','payment_date','cash_session_id','invoice_id','meter_id','amount','payment_method','reference_number','reason','notes'],
            default=>throw new DomainException('admin_action_kind'),
        };
        if (array_diff($keys,array_keys($data))!==[] || array_diff(array_keys($data),$keys)!==[])
            throw new DomainException('admin_action_fields');
        foreach ($data as $key=>$value) {
            if (in_array($key,['accept','approve','disbursement_confirmed','no_new_cash_movement'],true)) {
                if (!is_bool($value)) throw new DomainException('admin_action_fields');
            } elseif (in_array($key,['account_id','treasury_account_id','request_id','to_subscriber_id','cash_session_id','invoice_id','meter_id'],true)) {
                if ($value===null && in_array($key,['cash_session_id','invoice_id','meter_id'],true)) continue;
                if (!is_int($value) || $value<=0) throw new DomainException('admin_action_fields');
            } elseif ($value===null && (in_array($key,['notes','reference_number'],true) || ($action==='cash_receipt' && $key==='reason'))) {
                continue;
            } elseif (!is_string($value)) throw new DomainException('admin_action_fields');
            else $data[$key]=trim($value);
        }
        foreach (['operation_uuid','intent_uuid','sync_uuid'] as $key) if (isset($data[$key])) $data[$key]=strtolower($data[$key]);
        foreach (['notes','reference_number'] as $key) if (array_key_exists($key,$data) && $data[$key]==='') $data[$key]=null;
        if ($action==='cash_receipt' && $data['reason']==='') $data['reason']=null;
        if (($action==='receipt_void_approve' && $data['approve']!==true)
            || ($action==='receipt_void_reject' && $data['approve']!==false)
            || ($action==='receipt_refund' && ($data['disbursement_confirmed']!==true || !in_array($data['method'],['treasury_cash','bank_transfer'],true)))
            || ($action==='receipt_transfer' && $data['no_new_cash_movement']!==true)
            || ($action==='cash_receipt' && $data['payment_method']!=='cash')) throw new DomainException('admin_action_fields');
        if ($action==='collection_late_reject' && $data['approve']!==false) throw new DomainException('admin_action_fields');
        $path=match($action) {
            'cash_count'=>'api/treasury/accounts/'.$id.'/cash-counts',
            'cash_review'=>'api/treasury/cash-counts/'.$id.'/review',
            'cash_adjustment'=>'api/treasury/cash-counts/'.$id.'/adjustment',
            'cash_session_decision'=>'api/cash-sessions/'.$id.'/approve',
            'cash_handover'=>'api/cash-sessions/'.$id.'/handovers',
            'shortage_propose_recover'=>'api/cash-sessions/'.$id.'/shortage/recovery-proposals',
            'custody_shortage_recovery'=>'api/cash-sessions/'.$id.'/shortage/recovery-approval',
            'shortage_propose_loss'=>'api/cash-sessions/'.$id.'/shortage/loss-proposal',
            'shortage_approve_loss'=>'api/cash-sessions/'.$id.'/shortage/loss-approval',
            'collection_late_reject'=>'api/late-receipt-reviews/'.$id.'/decide',
            'receipt_void_request','receipt_void_immediate'=>'api/payments/'.$id.'/void',
            'receipt_void_approve','receipt_void_reject'=>'api/payments/'.$id.'/void-decision',
            'invoice_cancel'=>'api/invoices/'.$id.'/cancel',
            'receipt_refund'=>'api/payments/'.$id.'/refund',
            'receipt_transfer'=>'api/payments/'.$id.'/transfer-account',
            'cash_receipt'=>'api/payments',
        };
        $args=match($action) {
            'cash_count'=>['id'=>$id,'amount'=>$data['counted_amount'],'reference'=>$data['reference'],'evidence'=>$data['evidence']],
            'cash_review'=>['id'=>$id,'accept'=>$data['accept'],'evidence'=>$data['evidence']],
            'cash_adjustment'=>['id'=>$id,'uuid'=>$data['operation_uuid'],'reference'=>$data['reference'],'classification'=>$data['classification'],
                'reason'=>$data['reason'],'evidence'=>$data['evidence']],
            'cash_session_decision'=>['id'=>$id,'approve'=>$data['approve'],'notes'=>$data['notes']],
            'cash_handover'=>['uuid'=>$data['operation_uuid'],'day'=>$data['received_on'],
                'amount'=>\App\Support\CashCustodyAmounts::sessionDecimal(\App\Support\CashCustodyAmounts::input($data['amount'],'amount',\App\Support\DecimalDomain::D14,1)),
                'reference'=>$data['reference'],'evidence'=>$data['evidence'],'session_id'=>$id,'account_id'=>$data['treasury_account_id']],
            'shortage_propose_recover'=>['id'=>$id,'account_id'=>$data['account_id'],'reference'=>$data['reference'],
                'evidence'=>$data['evidence'],'uuid'=>$data['operation_uuid'],
                'minor'=>\App\Support\CashCustodyAmounts::input($data['amount'],'amount',minimum:1,digitsOnly:true)],
            'custody_shortage_recovery'=>['id'=>$id,'uuid'=>$data['operation_uuid']],
            'shortage_propose_loss'=>['id'=>$id,'reason'=>$data['reason'],'evidence'=>$data['evidence']],
            'shortage_approve_loss'=>['id'=>$id],
            'collection_late_reject'=>['id'=>$id,'evidence'=>$data['evidence']],
            'receipt_void_request'=>['id'=>$id,'uuid'=>$data['intent_uuid'],'reason'=>$data['reason']],
            'receipt_void_immediate'=>['id'=>$id,'uuid'=>$data['operation_uuid'],'reason'=>$data['reason'],'notes'=>null,'request_id'=>null],
            'receipt_void_approve'=>['id'=>$id,'uuid'=>$data['operation_uuid'],'reason'=>$data['request_reason'],'notes'=>$data['notes'],'request_id'=>$data['request_id']],
            'receipt_void_reject'=>['id'=>$id,'request_id'=>$data['request_id'],'notes'=>$data['notes']],
            'invoice_cancel'=>['id'=>$id,'uuid'=>$data['operation_uuid'],'reason'=>$data['reason']],
            'receipt_refund'=>['id'=>$id,'account'=>$data['treasury_account_id'],
                'minor'=>\App\Support\FinancialAmount::validated($data['amount'],'refund')->minor,
                'reference'=>$data['disbursement_reference'],'day'=>$data['disbursed_on'],'uuid'=>$data['operation_uuid'],
                'reason'=>$data['reason'],'evidence'=>$data['evidence']],
            'receipt_transfer'=>['id'=>$id,'destination'=>$data['to_subscriber_id'],'uuid'=>$data['operation_uuid'],
                'reason'=>$data['reason'],'evidence'=>$data['evidence']],
            'cash_receipt'=>['subscriber_id'=>$id,'amount'=>\App\Support\FinancialAmount::validated($data['amount'])->decimal(),
                'uuid'=>$data['sync_uuid'],'day'=>$data['payment_date'],'session_id'=>$data['cash_session_id'],
                'invoice_id'=>$data['invoice_id'],'meter_id'=>$data['meter_id'],'reference'=>$data['reference_number'],
                'reason'=>$data['reason'],'notes'=>$data['notes'],'deferred'=>false],
        };
        $operation=match($action) {
            'receipt_void_immediate','receipt_void_approve'=>'receipt_void',
            'receipt_refund'=>$data['method']==='treasury_cash'?'cash_refund':'bank_refund',
            default=>$action,
        };
        if ($action==='receipt_void_approve') unset($data['request_reason']);
        if ($action==='cash_receipt') $data['subscriber_id']=$id;
        return ['path'=>$path,'body'=>$data,'authority'=>['financial_request'=>['operation'=>$operation,'arguments'=>$args]]];
    }

    private static function heldIntent(string $action,int $id,array $data):array
    {
        $amount=['amount_minor','reference'];
        $extra=match($action) {
            'held_assign'=>[...$amount,'subscriber_id'],
            'held_authorize'=>[...$amount,'assignment_uuid','executor_id'],
            'held_payout','held_credit'=>[...$amount,'assignment_uuid'],
            'held_release_propose'=>[...$amount,'credit_id'],
            'held_release_activation'=>['proposal_uuid'],
            'held_cancel','held_release_withdraw'=>[],
        };
        $keys=['operation_uuid','evidence',...$extra];
        if (array_diff($keys,array_keys($data))!==[] || array_diff(array_keys($data),$keys)!==[])
            throw new DomainException('admin_held_fields');
        foreach ($data as $key=>$value) {
            if (in_array($key,['amount_minor','subscriber_id','executor_id','credit_id'],true)) {
                if (!is_int($value) || $value<=0) throw new DomainException('admin_held_fields');
            } else {
                if (!is_string($value)) throw new DomainException('admin_held_fields');
                $data[$key]=trim($value);
                if (str_ends_with($key,'uuid') && !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',$data[$key]))
                    throw new DomainException('admin_held_fields');
            }
        }
        $release=str_starts_with($action,'held_release_');
        $args=['uuid'=>$data['operation_uuid'],'evidence'=>$data['evidence']];
        if (!$release) $args['day']=now('Asia/Aden')->toDateString();
        if ($release) $args['account_id']=$id;
        if ($action==='held_assign') $args['liability_id']=$id;
        if (isset($data['assignment_uuid'])) {
            $assignment=\Illuminate\Support\Facades\DB::table('treasury_held_cash_assignments')
                ->where('operation_uuid',$data['assignment_uuid'])->first();
            if (!$assignment || (int)$assignment->liability_id!==$id) throw new DomainException('admin_held_assignment');
            $args['assignment_uuid']=$data['assignment_uuid'];
        }
        if ($action==='held_cancel') {
            $authorization=\Illuminate\Support\Facades\DB::table('treasury_held_cash_payout_authorizations as p')
                ->join('treasury_held_cash_assignments as a','a.operation_uuid','=','p.assignment_uuid')
                ->where('p.operation_uuid',$data['operation_uuid'])->where('a.liability_id',$id)->exists();
            if (!$authorization) throw new DomainException('admin_held_assignment');
        }
        foreach (['subscriber_id','executor_id','credit_id','proposal_uuid','reference'] as $key)
            if (array_key_exists($key,$data)) $args[$key]=$data[$key];
        if (isset($data['amount_minor'])) $args['minor']=$data['amount_minor'];
        $path=match($action) {
            'held_assign'=>'api/treasury/held-cash-liabilities/'.$id.'/assignments',
            'held_authorize'=>'api/treasury/held-cash/payout-authorizations',
            'held_cancel'=>'api/treasury/held-cash/payout-cancellations',
            'held_payout'=>'api/treasury/held-cash/payouts',
            'held_credit'=>'api/treasury/held-cash/credits',
            'held_release_propose'=>'api/treasury/accounts/'.$id.'/held-release-proposals',
            'held_release_withdraw'=>'api/treasury/accounts/'.$id.'/held-release-withdrawals',
            'held_release_activation'=>'api/treasury/accounts/'.$id.'/held-release-activations',
        };
        return ['path'=>$path,'body'=>$data,'authority'=>['financial_request'=>['operation'=>$action,'arguments'=>$args]]];
    }

    private static function collectionIntent(string $action,int $id,array $data): array
    {
        $late=in_array($action,['collection_late_bank_clear','collection_late_bank_preview'],true);
        $preview=str_ends_with($action,'_preview');
        $cash=str_starts_with($action,'collection_late_cash_');
        $counted=str_starts_with($action,'collection_counted_');
        $keys=$cash?['treasury_account_id','received_on','evidence_reference','evidence','authorization']
            :($counted?['evidence_reference','evidence','authorization']:($late?['statement_id','line_id','evidence_reference','bank_clearance_reference','evidence','authorization']
            :['statement_id','line_id','reference','evidence','authorization']));
        if (array_diff($keys,array_keys($data))!==[] || array_diff(array_keys($data),$keys)!==[])
            throw new DomainException('admin_collection_fields');
        foreach ($data as $key=>$value) {
            if (in_array($key,['statement_id','line_id','treasury_account_id'],true)) {
                if (!is_int($value) || $value<=0) throw new DomainException('admin_collection_fields');
            } elseif ($key==='authorization') {
                if (!is_array($value) || count($value)!==($preview?1:2) || !is_string($value['issuer']??null)
                    || !preg_match('/\A[a-z0-9][a-z0-9_-]{2,63}\z/',$value['issuer'])
                    || (!$preview && (!is_string($value['signature']??null) || strlen($value['signature'])!==88
                    || !preg_match('/\A[A-Za-z0-9+\/]{86}==\z/',$value['signature']))))
                    throw new DomainException('admin_collection_signature');
            } else {
                if (!is_string($value)) throw new DomainException('admin_collection_fields');
                $data[$key]=trim($value);
            }
        }
        // Derive the posting day and UUID from stored evidence, not UI input.
        // The independent authority revalidates all facts under its own locks.
        $source=\Illuminate\Support\Facades\DB::table(($late || $cash || $counted)?'late_receipt_reviews':'noncash_collection_claims')->find($id);
        if (!$source) throw new DomainException('admin_collection_source');
        if ($cash || $counted) {
            if ($source->payment_method!=='cash') throw new DomainException('admin_collection_source');
            $destination=$cash?$data['treasury_account_id']:(int)$source->cash_session_id;
            $day=$cash?$data['received_on']:$source->payment_date;
            $lineId=null;
        } else {
            $line=\Illuminate\Support\Facades\DB::table('bank_statement_lines')->where('bank_statement_id',$data['statement_id'])
                ->find($data['line_id']);
            if (!$line) throw new DomainException('admin_collection_source');
            $destination=$data['statement_id'];
            $day=$line->booked_on;
            $lineId=$data['line_id'];
        }
        $args=['kind'=>$cash?'late_cash':($counted?'already_counted':($late?'late_bank':'claim')),
            'id'=>$id,'destination'=>$destination,'line_id'=>$lineId,
            'day'=>$day,'reference'=>($late || $cash || $counted)?$data['evidence_reference']:$data['reference'],
            'bank_reference'=>$late?$data['bank_clearance_reference']:null,'evidence'=>$data['evidence'],
            'issuer'=>$data['authorization']['issuer'],'uuid'=>$source->sync_uuid];
        if ($preview) {
            $body=['financial_request'=>['operation'=>'collection_settlement_preview','arguments'=>$args]];
            return ['path'=>ReadingInvoiceAuthorityEndpoint::PATH,'body'=>$body,'authority'=>$body,'authority_preview'=>true];
        }
        $args['signature']=$data['authorization']['signature'];
        $path=$cash?'api/late-receipt-reviews/'.$id.'/clear-cash':($counted?'api/late-receipt-reviews/'.$id.'/decide':
            ($late?'api/late-receipt-reviews/'.$id.'/clear-bank':'api/noncash-claims/'.$id.'/clear'));
        if ($counted) $data+=['approve'=>true,'settlement_method'=>'already_counted'];
        return ['path'=>$path,'body'=>$data,'authority'=>['financial_request'=>['operation'=>'collection_settlement','arguments'=>$args]]];
    }

    private static function bankIntent(string $action,int $id,array $data): array
    {
        $fields=match($action) {
            'bank_statement_import'=>['reference','from_date','to_date','opening_amount','closing_amount','evidence','lines'],
            'bank_statement_match'=>['line_id','posting_id','evidence'],
            'bank_fee_record'=>['line_id','reference','reason','evidence','operation_uuid'],
        };
        if (array_diff($fields,array_keys($data))!==[] || array_diff(array_keys($data),$fields)!==[])
            throw new DomainException('admin_bank_fields');
        foreach ($data as $key=>$value) {
            if (in_array($key,['line_id','posting_id'],true)) {
                if (!is_int($value) || $value<=0) throw new DomainException('admin_bank_fields');
            } elseif ($key==='lines') {
                if (!is_array($value) || !array_is_list($value) || count($value)>1000)
                    throw new DomainException('admin_bank_fields');
                foreach ($value as $index=>$line) {
                    if (!is_array($line) || array_diff(['bank_reference','booked_on','amount'],array_keys($line))!==[]
                        || array_diff(array_keys($line),['bank_reference','booked_on','amount','description'])!==[])
                        throw new DomainException('admin_bank_fields');
                    $line+=['description'=>null];
                    foreach ($line as $k=>$v) {
                        if ($k==='description' && $v===null) continue;
                        if (!is_string($v)) throw new DomainException('admin_bank_fields');
                        $line[$k]=trim($v);
                    }
                    if ($line['description']==='') $line['description']=null;
                    $data['lines'][$index]=$line;
                }
            } else {
                if (!is_string($value)) throw new DomainException('admin_bank_fields');
                $data[$key]=trim($value);
            }
        }
        if (isset($data['operation_uuid'])) $data['operation_uuid']=strtolower($data['operation_uuid']);
        $path=match($action) {
            'bank_statement_import'=>'api/treasury/accounts/'.$id.'/bank-statements',
            'bank_statement_match'=>'api/treasury/bank-statements/'.$id.'/matches',
            'bank_fee_record'=>'api/treasury/bank-statements/'.$id.'/fees',
        };
        // Bank worker independently issues and executes its own narrow permit.
        // No authority continuation is delegated to the general runtime.
        return ['path'=>$path,'body'=>$data,'authority'=>[],'bank_worker'=>true];
    }

    private static function readingIntent(int $meterId,array $data): array
    {
        $keys=['sync_uuid','reading_date','current_reading','notes','image_base64'];
        if (array_diff($keys,array_keys($data))!==[] || array_diff(array_keys($data),$keys)!==[])
            throw new DomainException('admin_reading_fields');
        $uuid=$data['sync_uuid'];
        $date=$data['reading_date'];
        $current=$data['current_reading'];
        $notes=$data['notes'];
        $image=$data['image_base64'];
        if (!is_string($uuid) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',$uuid)
            || !is_string($date) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/',$date)
            || !is_string($current) || !preg_match('/\A\d{1,10}(?:\.\d{1,2})?\z/',$current)
            || ($notes!==null && !is_string($notes)) || ($image!==null && !is_string($image)))
            throw new DomainException('admin_reading_fields');
        $notes=$notes===null?null:trim($notes);
        if ($notes==='') $notes=null;
        $path=null;
        if ($image!==null) {
            $bytes=strlen($image)<=6990508?base64_decode($image,true):false;
            $format=is_string($bytes) && strlen($bytes)<=5*1024*1024?@getimagesizefromstring($bytes):false;
            $ext=$format?(['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif','image/bmp'=>'bmp'][$format['mime']]??null):null;
            if ($ext===null || base64_encode($bytes)!==$image) throw new DomainException('admin_reading_image');
            $path='readings/'.$uuid.'-'.hash('sha256',$bytes).'.'.$ext;
        }
        $current=\App\Support\ReadingQuantity::decimal(\App\Support\ReadingQuantity::validated($current,'current_reading'));
        $body=['meter_id'=>$meterId,'reading_date'=>$date,'actual_reading_date'=>$date,'current_reading'=>$current,
            'sync_uuid'=>$uuid,'notes'=>$notes,'image_base64'=>$image];
        $observation=['meter_id'=>$meterId,'reading_date'=>$date,'actual_reading_date'=>$date,'current_reading'=>$current,
            'submitted_period_start'=>null,'submitted_period_end'=>null,'sync_uuid'=>$uuid,'notes'=>$notes,'image_path'=>$path];
        return ['path'=>'api/readings','body'=>$body,'authority'=>['observation'=>$observation],
            'reading_continuation'=>self::hash($observation),'reading_sync_uuid'=>$uuid];
    }

    private static function canonical(array $value): array
    {
        if (!array_is_list($value)) ksort($value,SORT_STRING);
        foreach ($value as &$item) if (is_array($item)) $item=self::canonical($item);
        unset($item);
        return $value;
    }

    private static function hash(array $value): string
    {
        return hash('sha256',json_encode(self::canonical($value),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }

    private static function key(string $config,int $length): string
    {
        $encoded=config('financial_candidate.'.$config);
        $key=is_string($encoded)?base64_decode($encoded,true):false;
        if ($key===false || strlen($key)!==$length || base64_encode($key)!==$encoded)
            throw new DomainException('admin_action_key');
        return $key;
    }

    private static function audience(): string
    {
        $audience=config('financial_candidate.admin_action_audience');
        if (!is_string($audience) || !preg_match('/\A[A-Za-z0-9_.:-]{8,128}\z/',$audience))
            throw new DomainException('admin_action_audience');
        return $audience;
    }

    public static function sign(User $actor,array $intent): string
    {
        if (config('database.financial_admin_bridge_worker')!==true || !app()->environment(['testing','staging']))
            throw new DomainException('admin_action_signer_role');
        $secret=self::key('admin_action_secret_key',SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
        if (!hash_equals(self::key('admin_action_public_key',SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES),
            sodium_crypto_sign_publickey_from_secretkey($secret))) throw new DomainException('admin_action_key_pair');
        $now=now()->timestamp;
        $claims=['v'=>1,'aud'=>self::audience(),'actor'=>(int)$actor->id,'issued'=>$now,'expires'=>$now+60,
            'nonce'=>bin2hex(random_bytes(16)),'runtime'=>self::hash(['path'=>$intent['path'],'body'=>$intent['body']]),
            'authority'=>self::hash($intent['authority'])];
        if (isset($intent['reading_sync_uuid'],$intent['reading_continuation'])) {
            $claims['reading_sync_uuid']=$intent['reading_sync_uuid'];
            $claims['reading_continuation']=$intent['reading_continuation'];
        }
        $payload=json_encode($claims,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        return base64_encode($payload).'.'.base64_encode(sodium_crypto_sign_detached(self::DOMAIN.$payload,$secret));
    }

    private static function decode(Request $request): array
    {
        if (!app()->environment(['testing','staging']) || config('financial_candidate.admin_action_secret_key')!==null
            || $request->getRealMethod()!=='POST' || $request->method()!=='POST' || !$request->isJson()
            || $request->query->count()!==0 || $request->files->count()!==0 || $request->bearerToken()!==null)
            throw new DomainException('admin_action_context');
        $proof=$request->header(self::HEADER);
        if (!is_string($proof) || strlen($proof)>2048 || substr_count($proof,'.')!==1)
            throw new DomainException('admin_action_proof');
        [$raw,$sig]=explode('.',$proof,2);
        $payload=base64_decode($raw,true);
        $signature=base64_decode($sig,true);
        if ($payload===false || $signature===false || strlen($signature)!==SODIUM_CRYPTO_SIGN_BYTES
            || base64_encode($payload)!==$raw || base64_encode($signature)!==$sig
            || !sodium_crypto_sign_verify_detached($signature,self::DOMAIN.$payload,self::key('admin_action_public_key',SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)))
            throw new DomainException('admin_action_signature');
        $p=json_decode($payload,true,16,JSON_THROW_ON_ERROR);
        $now=now()->timestamp;
        if (!is_array($p) || !in_array(count($p),[8,10],true) || ($p['v']??null)!==1 || ($p['aud']??null)!==self::audience()
            || !is_int($p['actor']??null) || $p['actor']<=0 || !is_int($p['issued']??null) || !is_int($p['expires']??null)
            || $p['issued']>$now+2 || $p['expires']<=$now || $p['expires']-$p['issued']!==60
            || !is_string($p['nonce']??null) || !preg_match('/\A[0-9a-f]{32}\z/',$p['nonce'])
            || !is_string($p['runtime']??null) || !is_string($p['authority']??null))
            throw new DomainException('admin_action_expired_or_invalid');
        if (count($p)===10 && (!is_string($p['reading_sync_uuid']??null) || !\Illuminate\Support\Str::isUuid($p['reading_sync_uuid'])
            || !is_string($p['reading_continuation']??null) || !preg_match('/\A[0-9a-f]{64}\z/',$p['reading_continuation'])))
            throw new DomainException('admin_reading_continuation');
        return $p;
    }

    /** A continuation can only refer to the exact observation already
     * persisted by this actor, not an arbitrary reading ID. The invoice
     * issuer independently validates its durable, original billing intent. */
    private static function readingContinuation(array $p,array $body): bool
    {
        if (!isset($p['reading_sync_uuid'],$p['reading_continuation']) || array_keys($body)!==['reading_id']
            || !is_int($body['reading_id']) || $body['reading_id']<=0) return false;
        $reading=\App\Models\Reading::query()->find($body['reading_id']);
        if (!$reading || (int)$reading->created_by!==$p['actor'] || $reading->sync_uuid!==$p['reading_sync_uuid']) return false;
        $doc=['meter_id'=>(int)$reading->meter_id,'reading_date'=>$reading->reading_date->toDateString(),
            'actual_reading_date'=>$reading->actual_reading_date->toDateString(),'current_reading'=>(string)$reading->current_reading,
            'submitted_period_start'=>$reading->submitted_period_start===null?null:\Illuminate\Support\Carbon::parse($reading->submitted_period_start)->toDateString(),
            'submitted_period_end'=>$reading->submitted_period_end===null?null:\Illuminate\Support\Carbon::parse($reading->submitted_period_end)->toDateString(),
            'sync_uuid'=>$reading->sync_uuid,'notes'=>null,'image_path'=>$reading->image_path];
        $intent=\App\Models\AuditEvent::query()->where('event','financial.reading_auto_invoice_intent')
            ->where('entity_type',\App\Models\Reading::class)->where('entity_id',(string)$reading->id)->sole();
        $doc['notes']=$intent->after['notes']??null;
        // The persisted decimal can have a different scale from the
        // submitted value; use a canonical quantity on both sides.
        $doc['current_reading']=\App\Support\ReadingQuantity::decimal(\App\Support\ReadingQuantity::validated($doc['current_reading'],'current_reading'));
        return hash_equals($p['reading_continuation'],self::hash($doc));
    }

    public static function runtimeActor(Request $request): int
    {
        $bank=config('database.financial_bank_import_worker')===true;
        if ($bank === (config('database.financial_http_write_worker')===true))
            throw new DomainException('admin_action_runtime_role');
        $p=self::decode($request);
        $bankPath=preg_match('/\Aapi\/treasury\/(?:accounts\/[1-9][0-9]*\/bank-statements|bank-statements\/[1-9][0-9]*\/(?:matches|fees))\z/',$request->path())===1;
        if ($bank) {
            if (!$bankPath || !hash_equals($p['authority'],self::hash([]))
                || !hash_equals($p['runtime'],self::hash(['path'=>$request->path(),'body'=>$request->json()->all()])))
                throw new DomainException('admin_bank_action_binding');
            return $p['actor'];
        }
        if ($bankPath) throw new DomainException('admin_bank_worker_required');
        if (!preg_match('/\Aapi\/(?:treasury\/(?:accounts\/[1-9][0-9]*\/(?:cash-counts|held-release-(?:proposals|withdrawals|activations))|cash-counts\/[1-9][0-9]*\/(?:review|adjustment)|held-cash-liabilities\/[1-9][0-9]*\/assignments|held-cash\/(?:payout-authorizations|payout-cancellations|payouts|credits))|cash-sessions\/[1-9][0-9]*\/(?:approve|handovers|shortage\/(?:recovery-proposals|recovery-approval|loss-proposal|loss-approval))|late-receipt-reviews\/[1-9][0-9]*\/(?:decide|clear-bank|clear-cash)|noncash-claims\/[1-9][0-9]*\/clear|payments(?:\/[1-9][0-9]*\/(?:void|void-decision|refund|transfer-account))?|invoices\/[1-9][0-9]*\/cancel|readings|subscribers|meters(?:\/[1-9][0-9]*\/replace)?)\z/',$request->path())
            || !hash_equals($p['runtime'],self::hash(['path'=>$request->path(),'body'=>$request->json()->all()])))
            throw new DomainException('admin_action_runtime_binding');
        return $p['actor'];
    }

    public static function reviewActor(Request $request): int
    {
        if (config('database.financial_review_worker')!==true || $request->path()!==FinancialReviewEndpoint::PATH)
            throw new DomainException('admin_review_worker_required');
        $p=self::decode($request);
        if (count($p)!==8 || !hash_equals($p['authority'],self::hash([]))
            || !hash_equals($p['runtime'],self::hash(['path'=>$request->path(),'body'=>$request->json()->all()])))
            throw new DomainException('admin_review_action_binding');
        return $p['actor'];
    }

    public static function authorityActor(Request $request,array $body): int
    {
        if (config('database.financial_refund_verifier_worker')!==true || $request->path()!==ReadingInvoiceAuthorityEndpoint::PATH)
            throw new DomainException('admin_action_authority_role');
        $p=self::decode($request);
        if (isset($p['reading_sync_uuid'])) {
            $raw=$request->json()->all();
            if (isset($body['observation']) && hash_equals($p['authority'],self::hash($body))
                && hash_equals($p['authority'],self::hash($raw))) return $p['actor'];
            if ($raw===$body && self::readingContinuation($p,$body)) return $p['actor'];
            throw new DomainException('admin_reading_authority_binding');
        }
        if (isset($body['meter']) && count($body)===1 && isset($body['meter']['sync_uuid'])
            && hash_equals($p['authority'],self::hash($body))
            && hash_equals($p['authority'],self::hash($request->json()->all()))) return $p['actor'];
        if (isset($body['subscriber']) && count($body)===1 && isset($body['subscriber']['sync_uuid'])
            && hash_equals($p['authority'],self::hash($body))
            && hash_equals($p['authority'],self::hash($request->json()->all()))) return $p['actor'];
        if (!in_array($body['financial_request']['operation']??null,['cash_count','cash_review','cash_adjustment','cash_session_decision','cash_handover',
                'shortage_propose_recover','custody_shortage_recovery','shortage_propose_loss','shortage_approve_loss','collection_late_reject','collection_settlement','collection_settlement_preview',
                'receipt_void_request','receipt_void','receipt_void_reject','invoice_cancel','cash_refund','bank_refund','receipt_transfer','cash_receipt',
                'held_assign','held_authorize','held_cancel','held_payout','held_credit','held_release_propose','held_release_withdraw','held_release_activation'],true)
            || !hash_equals($p['authority'],self::hash($body)) || !hash_equals($p['authority'],self::hash($request->json()->all())))
            throw new DomainException('admin_action_authority_binding');
        return $p['actor'];
    }

    public static function assertReadingReplay(Request $request,\App\Models\Reading $reading): void
    {
        if (!self::readingContinuation(self::decode($request),['reading_id'=>(int)$reading->id]))
            throw new DomainException('admin_reading_replay_mismatch');
    }

    public static function forwardingProof(Request $request,User $actor,array $body): string
    {
        if (self::runtimeActor($request)!==(int)$actor->id) throw new DomainException('admin_action_actor');
        $p=self::decode($request);
        if (!hash_equals($p['authority'],self::hash($body)) && !self::readingContinuation($p,$body))
            throw new DomainException('admin_action_authority_binding');
        return $request->header(self::HEADER);
    }
}
