<?php

namespace App\Http\Controllers;

use App\Support\Pwa\ServiceWorker;
use Illuminate\Http\Response;

/**
 * Sirve el service worker de la PWA en la raíz del sitio (`GET /sw.js`).
 *
 * Tiene que estar en la raíz y con `Service-Worker-Allowed: /` para que su scope
 * cubra `/tenant` (donde vive el panel). `no-cache` para que el navegador siempre
 * vea la versión nueva al revalidar.
 */
class ServiceWorkerController extends Controller
{
    public function __invoke(): Response
    {
        return response(ServiceWorker::script(), 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Service-Worker-Allowed' => '/',
        ]);
    }
}
