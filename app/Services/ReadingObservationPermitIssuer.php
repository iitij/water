<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Meter;
use App\Models\Reading;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\ReadingQuantity;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** The independent authority signs the physical observation, not an invoice.
 * The current recording period is the permit fence; observed dates remain
 * physical provenance. No caller-supplied previous value or period is trusted. */
final class ReadingObservationPermitIssuer
{
    public const OPERATION='reading_observation';

    public function locked(User $actor,array $data,?int $connection=null): array
    {
        if (DB::transactionLevel()!==1 || !DB::connection()->getPdo()->inTransaction()) {
            throw new DomainException('reading_observation_authority_context');
        }
        if ($connection!==null) app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        $data=Validator::make($data,[
            'meter_id'=>['required','integer','min:1'],
            'reading_date'=>['required','date_format:Y-m-d'],
            'actual_reading_date'=>['required','date_format:Y-m-d'],
            'current_reading'=>['required','numeric','min:0','max:9999999999.99','decimal:0,2'],
            'submitted_period_start'=>['nullable','date_format:Y-m-d'],
            'submitted_period_end'=>['nullable','date_format:Y-m-d'],
            'sync_uuid'=>['required','uuid'],
            'notes'=>['nullable','string'],
            'image_path'=>['nullable','string','max:255'],
        ])->validate();
        $uuid=strtolower($data['sync_uuid']);
        $path=$data['image_path']??null;
        if ($path!==null && !preg_match('/\Areadings\/'.preg_quote($uuid,'/').'-[0-9a-f]{64}\.(jpg|png|webp|gif|bmp)\z/',$path)) {
            throw new DomainException('reading_observation_image_identity');
        }
        $day=now('Asia/Aden')->toDateString();
        $scope=DB::table('financial_scopes')->where('scope_key','water')->lockForUpdate()->first();
        $period=DB::table('financial_periods')->where('scope_key','water')->where('start_on','<=',$day)
            ->where('next_on','>',$day)->lockForUpdate()->first();
        if (!$scope || $scope->mode!=='ACTIVE' || $scope->active_freeze_uuid!==null || $scope->currency!=='YER'
            || $scope->timezone!=='Asia/Aden' || (int)$scope->calendar_version!==1 || !$period || $period->state!=='OPEN'
            || DB::table('financial_period_closures')->where('period_id',$period->id)->exists()
            || DB::table('financial_close_commands')->where('period_id',$period->id)->where('action','approve')->exists()) {
            throw new DomainException('reading_observation_authority_period');
        }
        $actor=User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_unless(!$actor->isDisabled() && ($actor->hasRole('super_admin') || $actor->can('Create:Reading')),403);
        $candidate=Meter::query()->findOrFail($data['meter_id']);
        Subscriber::query()->lockForUpdate()->findOrFail($candidate->subscriber_id);
        $meter=Meter::query()->lockForUpdate()->findOrFail($candidate->id);
        if ((int)$meter->subscriber_id!==(int)$candidate->subscriber_id || Reading::withTrashed()->where('sync_uuid',$uuid)->exists()) {
            throw new DomainException('reading_observation_authority_source');
        }
        $service=app(ReadingService::class);
        $last=$service->latestReading((int)$meter->id);
        $previous=ReadingQuantity::validated($last?$last->getRawOriginal('current_reading'):$meter->getRawOriginal('initial_reading'),'previous_reading');
        $current=ReadingQuantity::validated($data['current_reading'],'current_reading');
        $interval=$service->calculateReadingPeriod((int)$meter->id,$data['actual_reading_date']);
        app(CurrentMeterReadingGuard::class)->assertCanCreate($meter,ReadingQuantity::decimal($current),
            $interval['period_start'],$interval['period_end'],$data['actual_reading_date']);
        return ['operation'=>self::OPERATION,'scope'=>'water','currency'=>'YER','actor_id'=>(int)$actor->id,
            'period_id'=>(int)$period->id,'period_version'=>(int)$period->version,'fence_epoch'=>(int)$scope->fence_epoch,
            'effective_on'=>$day,'arguments'=>[(int)$meter->id,(int)$meter->subscriber_id,$previous,$current,
                $data['reading_date'],$data['actual_reading_date'],$interval['period_start'],$interval['period_end'],
                $data['submitted_period_start']??null,$data['submitted_period_end']??null,$uuid,$data['notes']??null,$path]];
    }

    public function prepare(User $actor,array $data): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $issuer=app(RefundSourcePermitIssuer::class);
        $connection=$issuer->enter();
        return DB::transaction(function () use ($issuer,$connection,$actor,$data): string {
            $doc=$this->locked($actor,$data,$connection);
            return $issuer->issueLocked($connection,$doc['actor_id'],$doc['period_id'],
                CashRefundPermitIssuer::payload($doc),self::OPERATION);
        });
    }
}
