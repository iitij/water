<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Models\Meter;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

final class MeterBirthPermitIssuer
{
    public const OPERATION='meter_birth';

    public static function input(array $data): array
    {
        $a=Validator::make($data,[
            'subscriber_id'=>['required','integer','min:1'],
            'unique_code'=>['required','string','max:50'],
            'path_number'=>['nullable','integer','min:0','max:2147483647'],
            'initial_reading'=>['required','regex:/^\d{1,10}(?:\.\d{1,2})?$/D'],
            'installed_at'=>['required','date_format:Y-m-d'],
            'status'=>['required','in:active,inactive'],
            'sync_uuid'=>['required','uuid'],
        ])->validate();
        return ['subscriber_id'=>(int)$a['subscriber_id'],'unique_code'=>trim($a['unique_code']),
            'path_number'=>isset($a['path_number'])?(int)$a['path_number']:null,
            'initial_reading'=>\App\Support\ReadingQuantity::decimal(\App\Support\ReadingQuantity::validated((string)$a['initial_reading'],'initial_reading')),
            'installed_at'=>$a['installed_at'],'status'=>$a['status'],'sync_uuid'=>strtolower($a['sync_uuid'])];
    }

    public function locked(User $actor,array $input,?int $connection=null): array
    {
        if (DB::transactionLevel()!==1 || !DB::connection()->getPdo()->inTransaction()) throw new DomainException('meter_birth_context');
        if ($connection!==null) app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        $data=self::input($input);
        $day=now('Asia/Aden')->toDateString();
        $scope=DB::table('financial_scopes')->where('scope_key','water')->lockForUpdate()->first();
        $period=DB::table('financial_periods')->where('scope_key','water')->where('start_on','<=',$day)
            ->where('next_on','>',$day)->lockForUpdate()->first();
        if (!$scope || $scope->mode!=='ACTIVE' || $scope->active_freeze_uuid!==null || $scope->currency!=='YER'
            || $scope->timezone!=='Asia/Aden' || (int)$scope->calendar_version!==1 || !$period || $period->state!=='OPEN'
            || DB::table('financial_period_closures')->where('period_id',$period->id)->exists()
            || DB::table('financial_close_commands')->where('period_id',$period->id)->where('action','approve')->exists())
            throw new DomainException('meter_birth_period');
        $actor=User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_unless(!$actor->isDisabled() && $actor->hasRole('super_admin'),403);
        $subscriber=DB::table('subscribers')->where('id',$data['subscriber_id'])->whereNull('deleted_at')->lockForUpdate()->first();
        if (!$subscriber || !DB::table('squares')->where('id',$subscriber->square_id)->lockForUpdate()->first())
            throw new DomainException('meter_birth_subscriber');
        $uuid=$data['sync_uuid'];
        unset($data['sync_uuid']);
        return ['operation'=>self::OPERATION,'scope'=>'water','currency'=>'YER','actor_id'=>(int)$actor->id,
            'period_id'=>(int)$period->id,'period_version'=>(int)$period->version,'fence_epoch'=>(int)$scope->fence_epoch,
            'effective_on'=>$day,'birth_uuid'=>$uuid,'arguments'=>array_values($data)];
    }
}
