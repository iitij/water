<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Validator;

final class MeterReplacementPermitIssuer
{
    public const OPERATION='meter_replace';

    public static function input(array $data): array
    {
        $base=MeterBirthPermitIssuer::input($data);
        $extra=Validator::make($data,[
            'old_meter_id'=>['required','integer','min:1'],
            'removed_at'=>['required','date_format:Y-m-d'],
            'reason'=>['required','string','min:3','max:500'],
        ])->validate();
        return $base+['old_meter_id'=>(int)$extra['old_meter_id'],'removed_at'=>$extra['removed_at'],
            'reason'=>trim($extra['reason'])];
    }

    public function locked(User $actor,array $input,?int $connection=null): array
    {
        $data=self::input($input);
        $document=app(MeterBirthPermitIssuer::class)->locked($actor,$data,$connection);
        $document['operation']=self::OPERATION;
        $document['arguments']=array_merge($document['arguments'],[$data['old_meter_id'],$data['removed_at'],$data['reason']]);
        return $document;
    }
}
