<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use Filament\Auth\Pages\Login;
use Filament\Schemas\Components\Component;

/** Present only session login; guard independently refuses persistent login. */
final class ReadOnlyAdminLogin extends Login
{
    protected function getRememberFormComponent(): Component
    {
        return parent::getRememberFormComponent()->default(false)->hidden()->dehydrated(false);
    }
}
