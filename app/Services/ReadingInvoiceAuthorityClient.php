<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Reading;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Runtime has only a fixed HTTPS authority URL, never its DB credentials.
 * Bearer authentication is forwarded only to the configured trusted origin.
 * No redirects, response details or ticket logging. */
final class ReadingInvoiceAuthorityClient
{
    public function permit(Reading $reading, User $actor, string $uuid): string
    {
        return $this->requestPermit($actor,['reading_id'=>(int)$reading->id],'operation_uuid',$uuid);
    }

    public function observation(User $actor,array $document): string
    {
        return $this->requestPermit($actor,['observation'=>$document],'sync_uuid',$document['sync_uuid']);
    }

    public function meter(User $actor,array $document): string
    {
        return $this->requestPermit($actor,['meter'=>$document],'operation',MeterBirthPermitIssuer::OPERATION);
    }

    public function meterReplacement(User $actor,array $document): string
    {
        return $this->requestPermit($actor,['meter'=>$document],'operation',MeterReplacementPermitIssuer::OPERATION);
    }

    public function subscriber(User $actor,array $document): string
    {
        return $this->requestPermit($actor,['subscriber'=>$document],'operation',SubscriberBirthPermitIssuer::OPERATION);
    }

    /** A persisted operation must pass the existing locked replay checks,
     * not request a fresh permit. The existence check grants no authority. */
    public function forNewOperation(User $actor,string $operation,array $arguments,?string $permit): ?string
    {
        if ($permit!==null || config('database.financial_http_write_worker')!==true
            || !is_string(config('financial_candidate.reading_invoice_authority_url'))
            || config('financial_candidate.reading_invoice_authority_url')===''
            || DB::table('financial_posting_operations')->where('operation_uuid',$arguments['uuid'])->exists()) {
            return $permit;
        }
        return $this->financialOperation($actor,$operation,$arguments);
    }

    public function available(): bool
    {
        return config('database.financial_http_write_worker')===true
            && is_string(config('financial_candidate.reading_invoice_authority_url'))
            && config('financial_candidate.reading_invoice_authority_url')!=='';
    }

    public function rejection(User $actor,int $id,int $requestId,?string $notes): string
    {
        return $this->requestPermit($actor,['financial_request'=>['operation'=>'receipt_void_reject',
            'arguments'=>['id'=>$id,'request_id'=>$requestId,'notes'=>$notes]]],
            'request_id',(string)$requestId,'receipt_void_reject');
    }

    public function evidenceOperation(User $actor,string $operation,array $arguments,string $subject,?string $permit): ?string
    {
        if ($permit!==null || !$this->available()) return $permit;
        return $this->requestPermit($actor,['financial_request'=>['operation'=>$operation,'arguments'=>$arguments]],'subject',$subject,$operation);
    }

    public function financialOperation(User $actor,string $operation,array $arguments): string
    {
        return $this->requestPermit($actor,['financial_request'=>['operation'=>$operation,'arguments'=>$arguments]],
            'operation_uuid',$arguments['uuid'],$operation);
    }

    private function requestPermit(User $actor,array $body,string $identityKey,string $uuid,?string $operation=null): string
    {
        if (DB::transactionLevel()!==0 || config('database.financial_http_write_worker')!==true
            || config('database.financial_refund_verifier_worker')===true) {
            throw new DomainException('invoice_authority_runtime_context');
        }
        $url=config('financial_candidate.reading_invoice_authority_url');
        $parts=is_string($url) ? parse_url($url) : false;
        if (! is_array($parts) || ($parts['scheme'] ?? null)!=='https'
            || empty($parts['host']) || ($parts['path'] ?? '')!=='/'.ReadingInvoiceAuthorityEndpoint::PATH
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new DomainException('invoice_authority_url_unavailable');
        }
        $request=request();
        $bearer=$request->bearerToken();
        $adminProof=$request->hasHeader(FinancialAdminActionProof::HEADER)
            ?FinancialAdminActionProof::forwardingProof($request,$actor,$body):null;
        if ((int)$request->user()?->id!==(int)$actor->id || ($adminProof===null && (!is_string($bearer) || $bearer===''))) {
            throw new DomainException('invoice_authority_actor_unavailable');
        }
        try {
            $client=Http::acceptJson()->asJson()->withoutRedirecting()->connectTimeout(3)->timeout(10);
            $client=$adminProof===null?$client->withToken($bearer):$client->withHeaders([FinancialAdminActionProof::HEADER=>$adminProof]);
            $device=$request->header('X-Device-Id');
            if (is_string($device) && $device!=='') $client=$client->withHeaders(['X-Device-Id'=>$device]);
            $response=$client->post($url,$body);
            $ticket=$response->json('permit');
            if ($response->status()!==200 || $response->json($identityKey)!==$uuid
                || ($operation!==null && $response->json('operation')!==$operation)
                || ! is_string($ticket) || ! preg_match('/\A[0-9a-f]{64}\z/',$ticket)) {
                throw new DomainException('invoice_authority_response_invalid');
            }
            return $ticket;
        } catch (\Throwable) {
            throw new DomainException('invoice_authority_request_rejected');
        }
    }
}
