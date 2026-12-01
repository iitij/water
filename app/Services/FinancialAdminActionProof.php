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
            default=>throw new DomainException('admin_action_kind'),
        };
        if (array_diff($keys,array_keys($data))!==[] || array_diff(array_keys($data),$keys)!==[])
            throw new DomainException('admin_action_fields');
        foreach ($data as $key=>$value) {
            if (in_array($key,['accept','approve'],true)) {
                if (!is_bool($value)) throw new DomainException('admin_action_fields');
            } elseif (in_array($key,['account_id','treasury_account_id'],true)) {
                if (!is_int($value) || $value<=0) throw new DomainException('admin_action_fields');
            } elseif ($key==='notes' && $value===null) {
                continue;
            } elseif (!is_string($value)) throw new DomainException('admin_action_fields');
            else $data[$key]=trim($value);
        }
        if (isset($data['operation_uuid'])) $data['operation_uuid']=strtolower($data['operation_uuid']);
        if (array_key_exists('notes',$data) && $data['notes']==='') $data['notes']=null;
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
        };
        return ['path'=>$path,'body'=>$data,'authority'=>['financial_request'=>['operation'=>$action,'arguments'=>$args]]];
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
        $payload=json_encode(['v'=>1,'aud'=>self::audience(),'actor'=>(int)$actor->id,'issued'=>$now,'expires'=>$now+60,
            'nonce'=>bin2hex(random_bytes(16)),'runtime'=>self::hash(['path'=>$intent['path'],'body'=>$intent['body']]),
            'authority'=>self::hash($intent['authority'])],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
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
        if (!is_array($p) || count($p)!==8 || ($p['v']??null)!==1 || ($p['aud']??null)!==self::audience()
            || !is_int($p['actor']??null) || $p['actor']<=0 || !is_int($p['issued']??null) || !is_int($p['expires']??null)
            || $p['issued']>$now+2 || $p['expires']<=$now || $p['expires']-$p['issued']!==60
            || !is_string($p['nonce']??null) || !preg_match('/\A[0-9a-f]{32}\z/',$p['nonce'])
            || !is_string($p['runtime']??null) || !is_string($p['authority']??null))
            throw new DomainException('admin_action_expired_or_invalid');
        return $p;
    }

    public static function runtimeActor(Request $request): int
    {
        if (config('database.financial_http_write_worker')!==true) throw new DomainException('admin_action_runtime_role');
        $p=self::decode($request);
        if (!preg_match('/\Aapi\/(?:treasury\/(?:accounts\/[1-9][0-9]*\/cash-counts|cash-counts\/[1-9][0-9]*\/(?:review|adjustment))|cash-sessions\/[1-9][0-9]*\/(?:approve|handovers|shortage\/(?:recovery-proposals|recovery-approval|loss-proposal|loss-approval))|late-receipt-reviews\/[1-9][0-9]*\/decide)\z/',$request->path())
            || !hash_equals($p['runtime'],self::hash(['path'=>$request->path(),'body'=>$request->json()->all()])))
            throw new DomainException('admin_action_runtime_binding');
        return $p['actor'];
    }

    public static function authorityActor(Request $request,array $body): int
    {
        if (config('database.financial_refund_verifier_worker')!==true || $request->path()!==ReadingInvoiceAuthorityEndpoint::PATH)
            throw new DomainException('admin_action_authority_role');
        $p=self::decode($request);
        if (!in_array($body['financial_request']['operation']??null,['cash_count','cash_review','cash_adjustment','cash_session_decision','cash_handover',
                'shortage_propose_recover','custody_shortage_recovery','shortage_propose_loss','shortage_approve_loss','collection_late_reject'],true)
            || !hash_equals($p['authority'],self::hash($body)) || !hash_equals($p['authority'],self::hash($request->json()->all())))
            throw new DomainException('admin_action_authority_binding');
        return $p['actor'];
    }

    public static function forwardingProof(Request $request,User $actor,array $body): string
    {
        if (self::runtimeActor($request)!==(int)$actor->id) throw new DomainException('admin_action_actor');
        $p=self::decode($request);
        if (!hash_equals($p['authority'],self::hash($body))) throw new DomainException('admin_action_authority_binding');
        return $request->header(self::HEADER);
    }
}
