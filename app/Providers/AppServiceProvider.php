<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Support\Facades\Auth::extend('financial-read-only-session', function ($app,$name,$config) {
            if (config('database.financial_admin_bridge_worker')!==true || !app()->environment(['testing','staging']))
                throw new \DomainException('admin_bridge_process_context');
            $guard=new \App\Auth\ReadOnlyAdminSessionGuard($name,
                $app['auth']->createUserProvider($config['provider']??null),$app['session.store'],
                rehashOnLogin:false,timeboxDuration:$app['config']->get('auth.timebox_duration',200000),
                hashKey:$app['config']->get('app.key'));
            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);
            $guard->setRequest($app->refresh('request',$guard,'setRequest'));
            return $guard;
        });
        \Illuminate\Support\Number::useLocale('ar-u-nu-latn');
        \Filament\Tables\Table::configureUsing(function (\Filament\Tables\Table $table) {
            $table->defaultNumberLocale('ar-u-nu-latn');
        });
    }
}
