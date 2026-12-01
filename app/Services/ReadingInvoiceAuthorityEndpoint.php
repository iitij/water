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
            'reading_id'=>['required_without_all:observation,subscriber','prohibits:observation,subscriber','integer','min:1'],
            'observation'=>['required_without_all:reading_id,subscriber','prohibits:reading_id,subscriber','array:meter_id,reading_date,actual_reading_date,current_reading,submitted_period_start,submitted_period_end,sync_uuid,notes,image_path'],
            'subscriber'=>['required_without_all:reading_id,observation','prohibits:reading_id,observation','array:square_id,name,phone,address,status,subscription_start_date'],
        ]);
        $bearer=$request->bearerToken();
        abort_unless(is_string($bearer) && strlen($bearer)<=512 && str_contains($bearer,'|'),401);
        [$id,$secret]=explode('|',$bearer,2);
        abort_unless(ctype_digit($id) && $secret!=='',401);
        try {
            $result=DB::transaction(function () use ($id,$secret,$data,$request,$issuer,$connection): array {
                // Acquire the common scope before locks on identity or reading data.
                $issuer->assertLocked($connection);
                $scope=DB::table('financial_scopes')->where('scope_key','water')->lockForUpdate()->first();
                if (! $scope || $scope->mode!=='ACTIVE' || $scope->active_freeze_uuid!==null) {
                    throw new DomainException('invoice_authority_scope');
                }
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
            });
        } catch (DomainException) {
            abort(409,'Reading invoice authorization rejected.');
        }
        return response()->json($result,200,['Cache-Control'=>'no-store','Pragma'=>'no-cache']);
    }
}
