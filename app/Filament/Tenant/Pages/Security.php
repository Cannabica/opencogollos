<?php

namespace App\Filament\Tenant\Pages;

use Filament\Pages\Page;

/**
 * "Passkeys" del panel tenant: alta/baja de passkeys del propio usuario (opcional).
 * En el panel tenant las passkeys son un método de entrada alternativo (sin contraseña);
 * el único panel donde son obligatorias es el superadmin.
 */
class Security extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-key';

    protected static ?string $navigationLabel = 'Passkeys';

    protected static ?string $title = 'Passkeys (claves de acceso)';

    protected static ?string $slug = 'security';

    protected static ?string $navigationGroup = 'Grupo de trabajo';

    protected static ?int $navigationSort = 997;

    protected static string $view = 'filament.pages.security';
}
