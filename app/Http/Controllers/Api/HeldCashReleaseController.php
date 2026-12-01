<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Services\HeldCashReleaseProposalService;
use App\Services\TreasuryHeldCashLiabilityService;
use App\Models\User;
use App\Services\ReadingInvoiceAuthorityClient;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Only the restricted financial runtime may dispatch these exact commands. */
final class HeldCashReleaseController extends ApiController
{
    private const UUID = 'regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    private function input(Request $request,array $extra): array
    {
        abort_unless(app()->environment(['testing','staging'])
            && config('database.financial_http_write_worker')===true
            && app(ReadingInvoiceAuthorityClient::class)->available(),503);
        abort_unless($request->isJson() && $request->query->count()===0 && $request->files->count()===0,422);
        $rules=['operation_uuid'=>['required','string',self::UUID],
            'evidence'=>['required','string','min:20','max:4000']]+$extra;
        $data=$request->json()->all();
        if (array_diff(array_keys($data),array_keys($rules))!==[])
            throw ValidationException::withMessages(['request'=>'Unexpected fields.']);
        $data=Validator::make($data,$rules)->validate();
        foreach (['credit_id','amount_minor','subscriber_id','executor_id'] as $key) {
            if (array_key_exists($key,$data) && !is_int($data[$key]))
                throw ValidationException::withMessages([$key=>'A positive JSON integer is required.']);
        }
        return $data;
    }

    private function respond(callable $work)
    {
        try {
            return response()->json($work());
        } catch (DomainException $error) {
            throw new ConflictHttpException($error->getMessage(),$error);
        }
    }

    private function amountFields():array
    {
        return ['amount_minor'=>['required','integer','min:1','max:999999999999'],
            'reference'=>['required','string','min:3','max:150']];
    }

    public function assign(Request $request,int $id,TreasuryHeldCashLiabilityService $service)
    {
        $d=$this->input($request,$this->amountFields()+['subscriber_id'=>['required','integer','min:1']]);
        $now=now('Asia/Aden');
        return $this->respond(fn()=>$service->assign($request->user(),$id,$d['subscriber_id'],$d['amount_minor'],
            $d['reference'],$d['evidence'],$d['operation_uuid'],$now->toDateString(),$now->toDateTimeImmutable()));
    }

    public function authorizePayout(Request $request,TreasuryHeldCashLiabilityService $service)
    {
        $d=$this->input($request,$this->amountFields()+['assignment_uuid'=>['required','string',self::UUID],
            'executor_id'=>['required','integer','min:1']]);
        $executor=User::query()->findOrFail($d['executor_id']);
        $now=now('Asia/Aden');
        return $this->respond(fn()=>$service->authorizePayout($request->user(),$executor,$d['assignment_uuid'],$d['amount_minor'],
            $d['reference'],$d['evidence'],$d['operation_uuid'],$now->toDateString(),$now->toDateTimeImmutable()));
    }

    public function cancelPayout(Request $request,TreasuryHeldCashLiabilityService $service)
    {
        $d=$this->input($request,[]);
        $now=now('Asia/Aden');
        return $this->respond(fn()=>$service->cancelPayoutAuthorization($request->user(),$d['operation_uuid'],
            $d['evidence'],$now->toDateString(),$now->toDateTimeImmutable()));
    }

    public function payout(Request $request,TreasuryHeldCashLiabilityService $service)
    {
        $d=$this->input($request,$this->amountFields()+['assignment_uuid'=>['required','string',self::UUID]]);
        $now=now('Asia/Aden');
        return $this->respond(fn()=>$service->payout($request->user(),$d['assignment_uuid'],$d['amount_minor'],
            $d['reference'],$d['evidence'],$d['operation_uuid'],$now->toDateString(),$now->toDateTimeImmutable()));
    }

    public function credit(Request $request,TreasuryHeldCashLiabilityService $service)
    {
        $d=$this->input($request,$this->amountFields()+['assignment_uuid'=>['required','string',self::UUID]]);
        $now=now('Asia/Aden');
        return $this->respond(fn()=>$service->credit($request->user(),$d['assignment_uuid'],$d['amount_minor'],
            $d['reference'],$d['evidence'],$d['operation_uuid'],$now->toDateString(),$now->toDateTimeImmutable()));
    }

    public function propose(Request $request,int $id,HeldCashReleaseProposalService $service)
    {
        $d=$this->input($request,['credit_id'=>['required','integer','min:1'],
            'amount_minor'=>['required','integer','min:1','max:999999999999'],
            'reference'=>['required','string','min:3','max:150']]);
        return $this->respond(fn()=>$service->propose($request->user(),$id,$d['credit_id'],$d['amount_minor'],
            $d['operation_uuid'],$d['reference'],$d['evidence'],now()->toDateTimeImmutable()));
    }

    public function withdraw(Request $request,int $id,HeldCashReleaseProposalService $service)
    {
        $d=$this->input($request,[]);
        return $this->respond(fn()=>$service->withdraw($request->user(),$id,$d['operation_uuid'],
            $d['evidence'],now()->toDateTimeImmutable()));
    }

    public function activate(Request $request,int $id,HeldCashReleaseProposalService $service)
    {
        $d=$this->input($request,['proposal_uuid'=>['required','string',self::UUID]]);
        return $this->respond(fn()=>$service->recordActiveRelease($request->user(),$id,$d['proposal_uuid'],
            $d['operation_uuid'],$d['evidence'],now()->toDateTimeImmutable()));
    }
}
