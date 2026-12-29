{{--
    Cola de acciones cargadas sin conexión (PWA, Fase 3 punto 15).

    La usan dos lugares:
      - las páginas del panel (render hook BODY_END, ver AppServiceProvider): refresca el
        catálogo y el token CSRF, y manda la cola cuando vuelve la red;
      - la pantalla /offline/accion (se precachea entera, así que el script va inline).

    Se guarda en localStorage:
      oi_acciones_pendientes  → cola de acciones cargadas sin señal
      oi_acciones_rechazadas  → las que el servidor rechazó (validación), para que el
                                usuario las vea y las corrija en vez de perderlas
      oi_catalogo_acciones    → indoor / plantas vivas / tipos de acción (se refresca con red)
      oi_csrf_token           → el último token visto en el panel (el HTML precacheado
                                puede traer uno viejo)

    El POST a /offline/acciones manda `clave` = id del item: el servidor lo usa para no
    duplicar si se corta la respuesta y el celular reintenta.
--}}
<div id="oi-offline-cola" hidden
    data-catalogo="{{ route('offline.catalogo') }}"
    data-acciones="{{ route('offline.acciones') }}"></div>

<script>
(function () {
    if (window.OiOfflineQueue) {
        return;
    }
    var cfg = document.getElementById('oi-offline-cola');
    if (!cfg) {
        return;
    }

    var KQ = 'oi_acciones_pendientes';
    var KR = 'oi_acciones_rechazadas';
    var KC = 'oi_catalogo_acciones';
    var KT = 'oi_csrf_token';
    var CAT_VENCE = 24 * 3600 * 1000;
    var KL = 'oi_offline_page_ts';
    // La página del panel que anda sin conexión (se ve igual que la app: menú y cabecera).
    var PAGINA_OFFLINE = '/tenant/accion-sin-conexion';
    var PAGINA_VENCE = 12 * 3600 * 1000;
    var URL_CATALOGO = cfg.getAttribute('data-catalogo');
    var URL_ACCIONES = cfg.getAttribute('data-acciones');
    var enviando = false;

    function leer(clave, porDefecto) {
        try {
            var raw = localStorage.getItem(clave);
            return raw ? JSON.parse(raw) : porDefecto;
        } catch (e) {
            return porDefecto;
        }
    }

    function escribir(clave, valor) {
        try {
            localStorage.setItem(clave, JSON.stringify(valor));
            return true;
        } catch (e) {
            return false;
        }
    }

    function token() {
        var m = document.querySelector('meta[name="csrf-token"]');
        if (m && m.getAttribute('content')) {
            try { localStorage.setItem(KT, m.getAttribute('content')); } catch (e) {}
            return m.getAttribute('content');
        }
        try {
            return (localStorage.getItem(KT) || '').replace(/"/g, '');
        } catch (e) {
            return '';
        }
    }

    function avisar(nombre, detalle) {
        try {
            window.dispatchEvent(new CustomEvent(nombre, { detail: detalle || {} }));
        } catch (e) {}
    }

    function leerCola() {
        var cola = leer(KQ, []);
        return Array.isArray(cola) ? cola : [];
    }

    function escribirCola(cola) {
        escribir(KQ, cola);
        avisar('oi-offline-cola', { total: cola.length });
    }

    function leerRechazadas() {
        var lista = leer(KR, []);
        return Array.isArray(lista) ? lista : [];
    }

    function encolar(datos, resumen) {
        var cola = leerCola();
        var id = 'a' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
        cola.push({
            id: id,
            datos: datos,
            resumen: resumen || '',
            creado: Date.now(),
            intentos: 0,
        });
        escribirCola(cola);
        return id;
    }

    function quitarDeCola(id) {
        var cola = leerCola().filter(function (item) { return item.id !== id; });
        escribirCola(cola);
        return cola;
    }

    function leerCatalogo() {
        var guardado = leer(KC, null);
        return guardado && guardado.datos ? guardado : null;
    }

    function actualizarCatalogo(forzar) {
        var guardado = leerCatalogo();
        if (!forzar && guardado && Date.now() - (guardado.ts || 0) < CAT_VENCE) {
            return Promise.resolve(guardado);
        }
        if (!navigator.onLine) {
            return Promise.resolve(guardado);
        }
        return fetch(URL_CATALOGO, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
        }).then(function (res) {
            if (!res.ok) {
                throw new Error('catalogo ' + res.status);
            }
            return res.json();
        }).then(function (datos) {
            var nuevo = { datos: datos, ts: Date.now() };
            escribir(KC, nuevo);
            avisar('oi-offline-catalogo', nuevo);
            return nuevo;
        }).catch(function () {
            return guardado;
        });
    }

    // Deja guardada la pantalla de «Crear Acción» sin conexión con el marco del panel (tal
    // como la ve este usuario): el service worker la sirve en /tenant/actions/create si no
    // hay red. Es la página del panel accion-sin-conexion, que se dibuja igual que la app;
    // sin esto sólo quedaría la copia suelta que se precachea en el login. Se refresca
    // cada 12 h.
    function refrescarPaginaOffline() {
        if (!('caches' in window) || !navigator.onLine) {
            return;
        }
        var meta = document.querySelector('meta[name="oi-sw-cache"]');
        if (!meta) {
            return;
        }
        var nombre = meta.getAttribute('content') || '';
        try {
            var ts = parseInt(localStorage.getItem(KL) || '0', 10);
            // Si cambió el caché del service worker (versión nueva de la app), se refresca ya.
            var antes = localStorage.getItem(KL + '_cache') || '';
            if (antes === nombre && ts && Date.now() - ts < PAGINA_VENCE) {
                return;
            }
        } catch (e) {}
        fetch(PAGINA_OFFLINE, { credentials: 'same-origin' }).then(function (res) {
            if (!res.ok) {
                return null;
            }
            return res.text().then(function (html) {
                return caches.open(meta.getAttribute('content')).then(function (cache) {
                    return cache.put(PAGINA_OFFLINE, new Response(html, {
                        headers: { 'Content-Type': 'text/html; charset=utf-8' },
                    }));
                });
            });
        }).then(function () {
            try {
                localStorage.setItem(KL, String(Date.now()));
                localStorage.setItem(KL + '_cache', nombre);
            } catch (e) {}
        }).catch(function () {});
    }

    function enviar() {
        var cola = leerCola();
        if (enviando || !cola.length || !navigator.onLine) {
            return Promise.resolve({ enviadas: 0, rechazadas: 0 });
        }
        enviando = true;
        var enviadas = 0;
        var rechazadas = 0;
        var detalle = [];

        var paso = function (i) {
            if (i >= cola.length) {
                return Promise.resolve();
            }
            var item = cola[i];
            return fetch(URL_ACCIONES, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': token(),
                },
                body: JSON.stringify({ datos: item.datos, clave: item.id }),
            }).then(function (res) {
                if (res.ok) {
                    enviadas++;
                    quitarDeCola(item.id);
                    return paso(i + 1);
                }
                if (res.status === 422 || res.status === 403) {
                    return res.json().catch(function () { return {}; }).then(function (json) {
                        rechazadas++;
                        var lista = leerRechazadas();
                        lista.push({
                            id: item.id,
                            datos: item.datos,
                            resumen: item.resumen,
                            motivo: json.message || ('Error ' + res.status),
                            cuando: Date.now(),
                        });
                        escribir(KR, lista.slice(-20));
                        quitarDeCola(item.id);
                        detalle.push(json.message || ('Error ' + res.status));
                        return paso(i + 1);
                    });
                }
                if (res.status === 419) {
                    // Sesión vencida: no tiene sentido seguir con las demás.
                    return Promise.reject(new Error('sesion'));
                }
                // 5xx u otro: dejarla para el próximo intento.
                return Promise.reject(new Error('http ' + res.status));
            }).catch(function (err) {
                item.intentos = (item.intentos || 0) + 1;
                escribirCola(cola.map(function (x) { return x.id === item.id ? item : x; }));
                throw err;
            });
        };

        return paso(0).catch(function () {
            // sin red o error del servidor: se reintenta con el próximo 'online' o tick
        }).then(function () {
            enviando = false;
            if (enviadas || rechazadas) {
                avisar('oi-offline-enviada', {
                    enviadas: enviadas,
                    rechazadas: rechazadas,
                    mensajes: detalle,
                    restantes: leerCola().length,
                });
            }
            return { enviadas: enviadas, rechazadas: rechazadas };
        });
    }

    window.OiOfflineQueue = {
        leerCola: leerCola,
        encolar: encolar,
        quitarDeCola: quitarDeCola,
        leerRechazadas: leerRechazadas,
        olvidarRechazadas: function () { escribir(KR, []); avisar('oi-offline-cola', { total: leerCola().length }); },
        leerCatalogo: leerCatalogo,
        actualizarCatalogo: actualizarCatalogo,
        enviar: enviar,
        avisar: avisar,
    };

    function arranque() {
        token();
        actualizarCatalogo(false);
        refrescarPaginaOffline();
        enviar();
    }

    window.addEventListener('load', arranque);
    window.addEventListener('online', function () {
        actualizarCatalogo(false);
        enviar();
    });

    // Mientras haya cola, un intento cada 45 s (por si el navegador no avisa que volvió la red).
    setInterval(function () {
        if (leerCola().length && navigator.onLine) {
            enviar();
        }
    }, 45000);
})();
</script>
