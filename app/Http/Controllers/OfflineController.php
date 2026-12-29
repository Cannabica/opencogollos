<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;

/**
 * Pantalla offline de la PWA (Fase 2).
 *
 * `__invoke` (`/offline`) la sirve el service worker cuando no hay red y esa página
 * nunca se visitó antes. Es autónoma a propósito: HTML + CSS inline + la ilustración
 * SVG generada en PHP, sin pedir ni un asset más (si dependiera del build, justamente
 * sin red no cargaría).
 */
class OfflineController extends Controller
{
    public function __invoke(): View
    {
        return view('pwa.offline');
    }
}
