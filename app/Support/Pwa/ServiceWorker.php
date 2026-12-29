<?php

namespace App\Support\Pwa;

/**
 * Genera el service worker de la PWA (Fase 2 de la entrega Mobile/PWA).
 *
 * Se sirve por ruta Laravel (`GET /sw.js`) y no como archivo estático de `public/`:
 * así la lista de assets a precachear sale del `public/build/manifest.json` real de
 * la instalación (Vite cambia los hashes en cada build y un sw.js a mano quedaría
 * desinflado), se puede testear con PHPUnit y no hace falta copiarlo al volumen de
 * QA.
 *
 * Estrategias:
 *  - Navegación (HTML): network-first; si no hay red devuelve la última copia de esa
 *    URL o, si nunca se visitó, la pantalla `/offline`.
 *  - Assets del mismo origen: cache-first con revalidación en segundo plano.
 *  - Nunca toca POST ni rutas `/livewire/*` (el panel es Livewire: cachear esos
 *    requests dejaría la UI congelada).
 *  - La versión del caché incluye el hash del build: al cambiar los assets, el
 *    worker nuevo borra los cachés viejos.
 */
class ServiceWorker
{
    /** Pantalla de fallback (siempre en caché). */
    public const OFFLINE_URL = '/offline';

    /** Formulario para cargar una acción sin conexión (siempre en caché). */
    public const OFFLINE_ACTION_URL = '/offline/accion';

    /**
     * URLs que se precachean en la instalación del worker.
     *
     * @return list<string>
     */
    public static function precache(): array
    {
        $urls = [
            self::OFFLINE_URL,
            self::OFFLINE_ACTION_URL,
            '/manifest.json',
            '/android-icon-192x192.png',
            '/android-icon-512x512.png',
            '/android-icon-512x512-maskable.png',
            '/apple-icon-180x180.png',
        ];

        $manifestPath = public_path('build/manifest.json');
        if (is_file($manifestPath)) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true);
            if (is_array($manifest)) {
                foreach ($manifest as $entry) {
                    if (is_array($entry) && isset($entry['file']) && is_string($entry['file'])) {
                        $urls[] = '/build/' . ltrim($entry['file'], '/');
                    }
                }
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * Versión del caché: cambia con los assets del build y con las pantallas offline.
     *
     * Las pantallas offline (y el script de la cola de acciones) van precacheadas: si se
     * cambia su HTML y la versión no cambia, el celular seguiría usando la copia vieja
     * hasta que el usuario entre a la app con red. Por eso la versión también mira el
     * contenido de esas vistas.
     */
    public static function version(): string
    {
        $semilla = implode('|', self::precache());

        foreach ([
            'pwa/offline.blade.php',
            'pwa/offline-action.blade.php',
            'pwa/offline-queue.blade.php',
            'pwa/partials/offline-action-form.blade.php',
            'filament/tenant/pages/accion-sin-conexion.blade.php',
            'filament/pwa-runtime.blade.php',
        ] as $vista) {
            $ruta = resource_path('views/' . $vista);
            $semilla .= '|' . (is_file($ruta) ? md5_file($ruta) : '');
        }

        return substr(md5($semilla), 0, 12);
    }

    public static function script(): string
    {
        $version = self::version();
        $precache = json_encode(self::precache(), JSON_UNESCAPED_SLASHES);
        $offline = self::OFFLINE_URL;
        $offlineAccion = self::OFFLINE_ACTION_URL;

        return <<<JS
/* Service worker de la PWA — generado por App\\Support\\Pwa\\ServiceWorker. */
const VERSION = '{$version}';
const CACHE = 'oi-' + VERSION;
const OFFLINE_URL = '{$offline}';
const OFFLINE_ACTION_URL = '{$offlineAccion}';
// Pantallas que sin red se sirven con una vista propia en la MISMA URL: «Crear Acción»
// se puede cargar sin señal con el formulario precacheado (arma todo en el celular y
// deja la acción en cola; ver OfflineActionsController). El usuario no cambia de sitio.
// Para cada ruta, en orden: primero la página del panel (se ve igual que la app: la
// guarda la cola cuando hay sesión) y si no está, el formulario suelto precacheado.
const RUTAS_OFFLINE = { '/tenant/actions/create': ['/tenant/accion-sin-conexion', OFFLINE_ACTION_URL] };
const PRECACHE = {$precache};

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE)
            .then((cache) => cache.addAll(PRECACHE))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(
                keys.filter((k) => k !== CACHE && !k.endsWith(VERSION)).map((k) => caches.delete(k))
            ))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('message', (event) => {
    if (event.data === 'SKIP_WAITING') {
        self.skipWaiting();
    }
});

// Web Push (Fase 4): muestra la notificación que llega del servidor y, al tocarla,
// enfoca la pestaña abierta (o abre una nueva) en la URL que trae el payload.
self.addEventListener('push', (event) => {
    let datos = {};
    try {
        datos = event.data ? event.data.json() : {};
    } catch (e) {
        datos = { body: event.data ? event.data.text() : '' };
    }

    const titulo = datos.title || 'Notificación';
    event.waitUntil(self.registration.showNotification(titulo, {
        body: datos.body || '',
        icon: datos.icon || '/android-icon-192x192.png',
        badge: '/android-icon-192x192.png',
        tag: datos.tag || undefined,
        data: { url: datos.url || '/tenant' },
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const destino = (event.notification.data && event.notification.data.url) || '/tenant';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientes) => {
            for (const cliente of clientes) {
                if (cliente.url.indexOf(self.location.origin) === 0 && 'focus' in cliente) {
                    if (typeof cliente.navigate === 'function') {
                        cliente.navigate(destino).catch(() => {});
                    }
                    return cliente.focus();
                }
            }
            return self.clients.openWindow(destino);
        })
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;

    // POST (formularios, /livewire/update) y otros métodos: a la red, sin pasar por caché.
    if (req.method !== 'GET') {
        return;
    }

    const url = new URL(req.url);
    if (url.origin !== self.location.origin) {
        return;
    }
    if (url.pathname.startsWith('/livewire') || url.pathname === '/sw.js') {
        return;
    }

    // Navegación: red primero; si falla, la vista offline de esa ruta (si la tiene), la
    // última copia de esa página o la pantalla offline.
    if (req.mode === 'navigate') {
        event.respondWith(
            fetch(req)
                .then((res) => {
                    const copia = res.clone();
                    caches.open(CACHE).then((cache) => cache.put(url.pathname, copia));
                    return res;
                })
                .catch(() => caches.open(CACHE).then((cache) => {
                    const candidatas = RUTAS_OFFLINE[url.pathname] || [];
                    return candidatas
                        .reduce((previo, ruta) => previo.then((res) => res || cache.match(ruta)), Promise.resolve())
                        .then((res) => res || cache.match(url.pathname))
                        .then((res) => res || cache.match(OFFLINE_URL));
                }))
                .then((res) => res || Response.error())
        );
        return;
    }

    // Assets: lo que está en caché sale al toque y se revalida en segundo plano.
    event.respondWith(
        caches.open(CACHE).then((cache) => cache.match(req).then((guardada) => {
            const red = fetch(req).then((res) => {
                if (res && res.ok) {
                    cache.put(req, res.clone());
                }
                return res;
            }).catch(() => null);

            return guardada || red.then((res) => res || Response.error());
        }))
    );
});
JS;
    }
}
