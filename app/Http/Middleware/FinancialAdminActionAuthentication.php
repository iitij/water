<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\FinancialAdminActionProof;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Only the fixed runtime API accepts the separately signed admin action. */
final class FinancialAdminActionAuthentication
{
    public function handle(Request $request,Closure $next): Response
    {
        if (!$request->hasHeader(FinancialAdminActionProof::HEADER)) return $next($request);
        try {
            $id=FinancialAdminActionProof::runtimeActor($request);
        } catch (\Throwable) {
            abort(403);
        }
        $actor=User::query()->find($id);
        abort_unless($actor && !$actor->isDisabled() && $actor->hasRole('super_admin'),403);
        auth('sanctum')->setUser($actor);
        try {
            return $next($request);
        } finally {
            app('auth')->forgetGuards();
        }
    }
}
