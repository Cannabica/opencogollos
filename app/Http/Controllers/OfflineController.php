<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;

/**
 * Pantallas offline de la PWA (Fase 2 y Fase 3).
 *
 *  - `__invoke` (`/offline`): la sirve el service worker cuando no hay red y esa página
 *    nunca se visitó antes. Es autónoma a propósito: HTML + CSS inline + la ilustración
 *    SVG generada en PHP, sin pedir ni un asset más (si dependiera del build, justamente
 *    sin red no cargaría).
 *  - `accion` (`/offline/accion`): el formulario suelto para cargar una acción sin
 *    conexión (fallback del que se usa realmente: la página del panel AccionSinConexion).
 *    También es autónomo (CSS y JS inline, sin build ni Livewire) y trabaja con el
 *    catálogo que quedó en localStorage; lo cargado va a la cola del celular y se manda
 *    solo al volver la señal (ver OfflineActionsController).
 */
class OfflineController extends Controller
{
    public function __invoke(): View
    {
        return view('pwa.offline');
    }

    public function accion(): View
    {
        // Fallback sin el marco del panel: la pantalla real es la página del panel
        // AccionSinConexion (/tenant/accion-sin-conexion), que el service worker sirve en
        // /tenant/actions/create sin red y se ve igual que la app.
        return view('pwa.offline-action');
    }
}
