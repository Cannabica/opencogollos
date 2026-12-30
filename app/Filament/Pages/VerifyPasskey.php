<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;

/**
 * "Verificar identidad": segundo paso del login de un superadmin que ya tiene passkey
 * registrada. El middleware EnsurePasskeyVerified redirige acá tras el login con
 * contraseña; la ceremonia WebAuthn (botón) marca la sesión como verificada y deja
 * volver al panel.
 */
class VerifyPasskey extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Verificar identidad';

    protected static ?string $slug = 'verify-passkey';

    protected static string $view = 'filament.pages.verify-passkey';

    public static function getPanelUrl(): string
    {
        return url(filament()->getPanel('superadmin')->getPath());
    }
}
