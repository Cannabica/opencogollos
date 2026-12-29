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
    /**
     * Script mínimo que se agrega a una copia guardada (sin red) de una pantalla del panel
     * que sea anterior a un cambio del marco: en el celular el menú lateral no trae botón
     * para cerrarse y queda abierto tapando todo. Cierra el menú y agrega el botón; si la
     * página ya lo trae, no hace nada.
     */
    public static function ajusteSinRed(): string
    {
        return <<<'JS'
<script data-oi-ajuste="1">(function(){function ir(){try{
if(window.innerWidth>=1024){return;}
try{localStorage.setItem("isOpen","false");}catch(e){}
var A=window.Alpine&&window.Alpine.store&&window.Alpine.store("sidebar");
if(A&&A.close&&A.isOpen){A.close();}
var sb=document.querySelector(".fi-sidebar");
if(sb&&sb.className.indexOf("fi-sidebar-open")!==-1&&!(A&&A.close)){sb.style.transform="translateX(-100%)";}
var nav=document.querySelector(".fi-sidebar-nav");
if(!nav||document.getElementById("oi-cerrar-menu")){return;}
var botones=nav.querySelectorAll("button");
for(var i=0;i<botones.length;i++){if(botones[i].getAttribute("aria-label")==="Cerrar menú"){return;}}
var b=document.createElement("button");b.id="oi-cerrar-menu";b.type="button";b.setAttribute("aria-label","Cerrar menú");
b.textContent="\u2715 Cerrar menú";
b.style.cssText="min-height:44px;display:inline-flex;align-items:center;gap:.5rem;margin-bottom:.75rem;padding:0 .75rem;border:1px solid #d1d5db;border-radius:.5rem;background:#fff;color:#374151;font-size:.875rem;font-weight:600;cursor:pointer";
b.addEventListener("click",function(){var s=window.Alpine&&window.Alpine.store&&window.Alpine.store("sidebar");if(s&&s.close){s.close();}if(sb){sb.style.transform="";sb.classList.remove("fi-sidebar-open");}});
nav.insertBefore(b,nav.firstChild);
}catch(e){}}if(document.readyState==="complete"){setTimeout(ir,50);}else{window.addEventListener("load",function(){setTimeout(ir,150);});}})();</script>
JS;
    }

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
        $ajuste = json_encode(self::ajusteSinRed(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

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
            .then(async (keys) => {
                const viejos = keys.filter((k) => k !== CACHE && !k.endsWith(VERSION));
                const nuevo = await caches.open(CACHE);
                for (const k of viejos) {
                    // Las páginas ya visitadas pasan a la versión nueva antes de tirar el
                    // caché viejo: al cambiar el build, sin esto el usuario se quedaba sin
                    // ninguna pantalla del panel sin red hasta volver a entrar con señal.
                    try {
                        const viejo = await caches.open(k);
                        const claves = await viejo.keys();
                        for (const req of claves) {
                            const ruta = new URL(req.url).pathname;
                            if (PRECACHE.includes(ruta)) {
                                continue;
                            }
                            if (!(await nuevo.match(req))) {
                                const res = await viejo.match(req);
                                if (res) {
                                    await nuevo.put(req, res);
                                }
                            }
                        }
                    } catch (e) {}
                    await caches.delete(k);
                }
            })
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

// Ajuste que se mete en la copia guardada de una pantalla del panel que sea anterior a
// un cambio del marco (como el botón para cerrar el menú en el celular): si no, sin red
// esa copia queda con el menú abierto tapando todo y no se puede cerrar.
const AJUSTE_SIN_RED = {$ajuste};

// Mete el ajuste en una copia guardada de una pantalla del panel (HTML).
function arreglarCopiaGuardada(res) {
    if (!res) {
        return res;
    }
    const tipo = res.headers.get('content-type') || '';
    if (tipo.indexOf('text/html') === -1) {
        return res;
    }
    return res.text().then((html) => {
        if (html.indexOf('fi-sidebar') === -1 || html.indexOf('oi-cerrar-menu') !== -1) {
            return new Response(html, { status: res.status, headers: res.headers });
        }
        const corte = html.lastIndexOf('</body>');
        const conAjuste = corte === -1 ? html + AJUSTE_SIN_RED : html.slice(0, corte) + AJUSTE_SIN_RED + html.slice(corte);
        return new Response(conAjuste, { status: res.status, headers: res.headers });
    });
}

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
                }).then((res) => arreglarCopiaGuardada(res)))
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
