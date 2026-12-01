<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\FinancialAdminBridgeBoundaryService;
use Closure;
use Illuminate\Http\Request;
use Livewire\Mechanisms\HandleComponents\Checksum;
use Symfony\Component\HttpFoundation\Response;

/** Narrow pilot: no general Livewire/admin dispatch on the financial runtime. */
final class FinancialAdminBridgeBoundary
{
    public function handle(Request $request,Closure $next): Response
    {
        try {
            app(FinancialAdminBridgeBoundaryService::class)->verify();
        } catch (\Throwable) {
            abort(503);
        }
        abort_if($request->bearerToken()!==null || $request->hasHeader(\App\Services\FinancialAdminActionProof::HEADER),403);
        $path=$request->path();
        $method=$request->getRealMethod();
        abort_unless($method===$request->method(),403);
        $pages=['admin','admin/login','admin/treasury-cash-adjustments','admin/cash-sessions','admin/payments','admin/payments/create','admin/invoices','admin/readings','admin/readings/create','admin/subscribers','admin/subscribers/create','admin/treasury-bank-reconciliation','admin/financial-review-documents'];
        if ($method==='GET' && in_array($path,$pages,true)) return $next($request);
        if ($method==='POST' && $path==='admin/logout') return $next($request);
        $prefix=ltrim(app('livewire')->getUriPrefix(),'/');
        if ($method==='GET' && in_array($path,[$prefix.'/livewire.js',$prefix.'/livewire.min.js'],true)) return $next($request);
        if ($method==='POST' && $path===ltrim(app('livewire')->getUpdateUri(),'/') && $request->isJson()) {
            $components=$request->input('components');
            abort_unless(is_array($components) && array_is_list($components) && count($components)>=1 && count($components)<=8,403);
            foreach ($components as $component) {
                try {
                    $snapshot=json_decode($component['snapshot']??'',true,512,JSON_THROW_ON_ERROR);
                    // Only accept real framework-signed snapshots created on
                    // one of the pilot pages; Livewire verifies again and
                    // applies persistent authentication and CSRF middleware.
                    Checksum::verify($snapshot);
                    $original=trim((string)($snapshot['memo']['path']??''),'/');
                    if (!in_array($original,$pages,true) || ($snapshot['memo']['method']??null)!=='GET')
                        abort(403);
                } catch (\Throwable) {
                    abort(403);
                }
            }
            return $next($request);
        }
        abort(403);
    }
}
