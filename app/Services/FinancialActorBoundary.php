<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;

/** Bind the authenticated HTTP actor to the actor used by the writer.
 * Existing operation permissions, counterparty rules and replay checks
 * remain mandatory. This does not authenticate arbitrary database SQL. */
final class FinancialActorBoundary
{
    public static function assertHttpActor(User $actor): void
    {
        if (config('database.financial_http_write_worker') !== true) return;
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $authenticated = request()->user();
        abort_unless($authenticated instanceof User && $authenticated->exists
            && $actor->exists && (int) $authenticated->getKey() > 0
            && (int) $authenticated->getKey() === (int) $actor->getKey()
            && ! $authenticated->isDisabled(), 403);
    }

    public static function lock(User $actor): User
    {
        self::assertHttpActor($actor);
        $fresh = User::query()->lockForUpdate()->findOrFail($actor->id);
        if (config('database.financial_http_write_worker') === true) abort_if($fresh->isDisabled(), 403);
        return $fresh;
    }
}
