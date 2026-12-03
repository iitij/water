<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Subscriber;
use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/** A new account only, with zero balance. Never imports historical balances. */
final class SubscriberBirthPermitIssuer
{
    public const OPERATION='subscriber_birth';

    public static function input(array $data): array
    {
        $data=Validator::make($data,[
            'sync_uuid'=>['sometimes','required','uuid'],
            'square_id'=>['required','integer','min:1'],
            'name'=>['required','string','max:255'],
            'phone'=>['nullable','string','max:50'],
            'address'=>['nullable','string'],
            'status'=>['nullable','in:active,inactive,suspended'],
            'subscription_start_date'=>['nullable','date'],
        ])->validate();
        $normalized=['square_id'=>(int)$data['square_id'],'name'=>$data['name'],'phone'=>$data['phone']??null,
            'address'=>$data['address']??null,'status'=>$data['status']??'active',
            'subscription_start_date'=>isset($data['subscription_start_date'])?Carbon::parse($data['subscription_start_date'])->toDateString():null];
        if (isset($data['sync_uuid'])) $normalized['sync_uuid']=strtolower($data['sync_uuid']);
        return $normalized;
    }

    public function locked(User $actor,array $input,?int $connection=null): array
    {
        if (DB::transactionLevel()!==1 || !DB::connection()->getPdo()->inTransaction()) {
            throw new DomainException('subscriber_birth_authority_context');
        }
        if ($connection!==null) app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        $data=self::input($input);
        $day=now('Asia/Aden')->toDateString();
        $scope=DB::table('financial_scopes')->where('scope_key','water')->lockForUpdate()->first();
        $period=DB::table('financial_periods')->where('scope_key','water')->where('start_on','<=',$day)
            ->where('next_on','>',$day)->lockForUpdate()->first();
        if (!$scope || $scope->mode!=='ACTIVE' || $scope->active_freeze_uuid!==null || $scope->currency!=='YER'
            || $scope->timezone!=='Asia/Aden' || (int)$scope->calendar_version!==1 || !$period || $period->state!=='OPEN'
            || DB::table('financial_period_closures')->where('period_id',$period->id)->exists()
            || DB::table('financial_close_commands')->where('period_id',$period->id)->where('action','approve')->exists()) {
            throw new DomainException('subscriber_birth_authority_period');
        }
        $actor=User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_unless(!$actor->isDisabled() && ($actor->hasRole('super_admin') || Gate::forUser($actor)->allows('create',Subscriber::class)),403);
        if (!DB::table('squares')->where('id',$data['square_id'])->lockForUpdate()->first()) {
            throw new DomainException('subscriber_birth_square_invalid');
        }
        $uuid=$data['sync_uuid']??null;
        unset($data['sync_uuid']);
        $document=['operation'=>self::OPERATION,'scope'=>'water','currency'=>'YER','actor_id'=>(int)$actor->id,
            'period_id'=>(int)$period->id,'period_version'=>(int)$period->version,'fence_epoch'=>(int)$scope->fence_epoch,
            'effective_on'=>$day,'arguments'=>array_values($data)];
        if ($uuid!==null) $document['birth_uuid']=$uuid;
        return $document;
    }
}
