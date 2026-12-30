<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;

/**
 * "Seguridad" del panel superadmin: gestión de passkeys (WebAuthn) de la cuenta.
 *
 * Para el superadmin es una página obligatoria: el middleware EnsurePasskeyVerified
 * manda acá a registrar la primera passkey y bloquea el resto del panel hasta que
 * exista una. Ver app/Http/Middleware/EnsurePasskeyVerified.php.
 */
class Security extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-key';

    protected static ?string $navigationLabel = 'Seguridad';

    protected static ?string $title = 'Seguridad';

    protected static ?string $slug = 'security';

    protected static ?int $navigationSort = 90;

    protected static string $view = 'filament.pages.security';
}
