<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use DomainException;

/** No credential mutations or persistent authentication on a SQL reader. */
final class ReadOnlyAdminSessionGuard extends SessionGuard
{
    public function login(Authenticatable $user, $remember = false)
    {
        parent::login($user,false);
    }

    protected function userFromRecaller($recaller)
    {
        return null;
    }

    public function logout()
    {
        // The framework's full logout rotates the database remember token.
        // End only this file session; this identity has no credential DML.
        parent::logoutCurrentDevice();
    }

    public function logoutOtherDevices(#[\SensitiveParameter] $password)
    {
        throw new DomainException('admin_bridge_credential_mutation_forbidden');
    }
}
