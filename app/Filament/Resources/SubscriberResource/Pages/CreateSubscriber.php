<?php

namespace App\Filament\Resources\SubscriberResource\Pages;

use App\Filament\Resources\SubscriberResource;
use Filament\Resources\Pages\CreateRecord;

class CreateSubscriber extends CreateRecord
{
    protected static string $resource = SubscriberResource::class;

    protected function handleRecordCreation(array $data): \Illuminate\Database\Eloquent\Model
    {
        if (config('database.financial_admin_bridge_worker')!==true) return parent::handleRecordCreation($data);
        \Illuminate\Support\Facades\Gate::authorize('create',\App\Models\Subscriber::class);
        try {
            $reply=app(\App\Services\FinancialAdminBridge::class)->execute('subscriber_birth',(int)$data['square_id'],[
                'sync_uuid'=>$data['sync_uuid'],'name'=>$data['name'],'phone'=>$data['phone']??null,
                'address'=>$data['address']??null,'status'=>$data['status']??'active',
                'subscription_start_date'=>$data['subscription_start_date']??null]);
            return \App\Models\Subscriber::query()->findOrFail($reply['subscriber']['id']);
        } catch (\DomainException $error) {
            throw \Illuminate\Validation\ValidationException::withMessages(['data'=>$error->getMessage()]);
        }
    }

    protected function getRedirectUrl(): string
    {
        if (config('database.financial_admin_bridge_worker')===true) return SubscriberResource::getUrl('index');
        return parent::getRedirectUrl();
    }
}





