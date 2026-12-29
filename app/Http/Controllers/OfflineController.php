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
 *  - `accion` (`/offline/accion`): el formulario para cargar una acción sin conexión.
 *    También es autónomo (CSS y JS inline, sin build ni Livewire): el service worker lo
 *    precachea y el catálogo (indoor, plantas, tipos) sale de localStorage, que se
 *    actualiza mientras hay red. Lo que se carga ahí queda en una cola en el celular y
 *    se manda solo al volver la señal (ver OfflineActionsController).
 */
class OfflineController extends Controller
{
    public function __invoke(): View
    {
        return view('pwa.offline');
    }

    public function accion(): View
    {
        return view('pwa.offline-action');
    }
}
