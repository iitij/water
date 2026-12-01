<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** The UI is an authentication/read process, not another financial writer. */
final class FinancialAdminBridge
{
    public function execute(string $action,int $id,array $data): array
    {
        $request=request();
        $guard=Auth::guard('web');
        $actor=$guard->user();
        if (config('database.financial_admin_bridge_worker')!==true || DB::transactionLevel()!==0
            || !app()->environment(['testing','staging']) || !$request->hasSession()
            || $request->getRealMethod()!=='POST' || $request->bearerToken()!==null
            || !$actor instanceof User || (int)$request->session()->get($guard->getName())!==(int)$actor->id
            || $actor->isCurrentlyDisabled() || !$actor->hasRole('super_admin'))
            throw new DomainException('admin_bridge_session_required');
        app(FinancialAdminBridgeBoundaryService::class)->verify();
        $intent=FinancialAdminActionProof::intent($action,$id,$data);
        $preview=($intent['authority_preview']??false)===true;
        $url=config($preview?'financial_candidate.reading_invoice_authority_url':
            (($intent['bank_worker']??false)===true?'financial_candidate.admin_action_bank_origin':'financial_candidate.admin_action_runtime_origin'));
        $parts=is_string($url)?parse_url($url):false;
        if (!is_array($parts) || ($parts['scheme']??null)!=='https' || empty($parts['host'])
            || ($preview?($parts['path']??'')!=='/'.ReadingInvoiceAuthorityEndpoint::PATH:!in_array($parts['path']??'', ['', '/'],true))
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']))
            throw new DomainException('admin_bridge_runtime_origin');
        try {
            $proof=FinancialAdminActionProof::sign($actor,$intent);
            $response=Http::acceptJson()->asJson()->withHeaders([FinancialAdminActionProof::HEADER=>$proof])
                ->withoutRedirecting()->connectTimeout(3)->timeout(25)->post($preview?$url:rtrim($url,'/').'/'.$intent['path'],$intent['body']);
            $expected=match($action) {
                'receipt_void_request'=>202,
                'cash_receipt','subscriber_birth','meter_birth','meter_replace'=>201,
                default=>200,
            };
            if ($action==='reading_observation') $expected=201;
            if (($response->status()!==$expected && !($action==='reading_observation' && $response->status()===200))
                || !is_array($response->json()))
                throw new DomainException('admin_bridge_action_rejected');
            $result=$response->json();
            if ($preview && (($result['operation']??null)!=='collection_settlement_preview'
                || ($result['operation_uuid']??null)!==($intent['body']['financial_request']['arguments']['uuid']??null)
                || !is_string($result['statement']??null) || strlen($result['statement'])>8192
                || !hash_equals(hash('sha256',$result['statement']),(string)($result['statement_sha256']??''))
                || array_key_exists('permit',$result)))
                throw new DomainException('admin_collection_preview_rejected');
            return $result;
        } catch (\Throwable) {
            // No credential, private source proof, transport exception or
            // raw remote response is returned to the UI or written to logs.
            throw new DomainException('admin_bridge_action_unconfirmed');
        }
    }
}
