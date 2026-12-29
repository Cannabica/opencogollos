<?php

namespace App\Filament\Tenant\Pages;

use Filament\Pages\Page;

/**
 * Pantalla «Crear Acción» que anda sin conexión (PWA, Fase 3 punto 15).
 *
 * Es una página del panel (no aparece en el menú: se entra por «Registrar acción» cuando
 * no hay red). El service worker la precachea con el marco del panel y la sirve en
 * /tenant/actions/create si la red falla, así se ve la app tal cual y el usuario no
 * cambia de pantalla; el formulario trabaja con el catálogo que quedó en el celular y
 * deja la acción en la cola (ver OfflineActionsController y pwa/offline-queue).
 */
class AccionSinConexion extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-plus-circle';

    protected static bool $shouldRegisterNavigation = false;

    protected static string $view = 'filament.tenant.pages.accion-sin-conexion';

    protected static ?string $slug = 'accion-sin-conexion';

    public function getHeading(): string
    {
        return 'Crear Acción';
    }

    public function getSubheading(): ?string
    {
        return 'Sin conexión — lo que cargues queda en el celular y se sube solo cuando vuelva la señal.';
    }
}
