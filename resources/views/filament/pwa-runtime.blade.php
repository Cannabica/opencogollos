{{--
    Runtime de la PWA en el panel (Fase 2):
      - Registra el service worker (`GET /sw.js`, scope `/`).
      - Muestra una barra fija «Sin conexión — los cambios no se van a guardar» cuando el
        navegador pierde la red o cuando falla un POST a /livewire (el panel es Livewire:
        el submit no llega y sin aviso el usuario cree que guardó).
    Los estilos de la barra van inline en un <style> creado por el script para que la barra
    funcione en cualquier página del panel sin depender de un rebuild de CSS.
--}}
{{-- Nombre del caché del service worker: la cola de acciones sin conexión lo usa para
     guardar la copia de /offline/accion ya renderizada con el marco del panel. --}}
<meta name="oi-sw-cache" content="oi-{{ \App\Support\Pwa\ServiceWorker::version() }}">

<script data-navigate-once>
(function () {
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register('/sw.js', { scope: '/' }).then(function (reg) {
                // Al entrar con red, buscar si hay versión nueva del worker (sino el celular
                // puede quedarse hasta 24 h con la copia vieja de las pantallas sin conexión).
                try {
                    var ultima = parseInt(localStorage.getItem('oi_sw_update') || '0', 10);
                    if (Date.now() - ultima > 3600 * 1000) {
                        localStorage.setItem('oi_sw_update', String(Date.now()));
                        reg.update().catch(function () {});
                    }
                } catch (e) {}
            }).catch(function () {});
        });
    }

    var BARRA_ID = 'oi-sin-conexion';
    var TEXTO = '{{ __('Offline — changes will not be saved') }}';

    function estilos() {
        if (document.getElementById('oi-sin-conexion-style')) {
            return;
        }
        var s = document.createElement('style');
        s.id = 'oi-sin-conexion-style';
        s.textContent = '#oi-sin-conexion{position:fixed;top:0;left:0;right:0;z-index:9999;'
            + 'padding:calc(.5rem + env(safe-area-inset-top, 0px)) calc(1rem + env(safe-area-inset-right, 0px)) .5rem calc(1rem + env(safe-area-inset-left, 0px));text-align:center;font-size:.8125rem;line-height:1.4;'
            + 'background:#fff3e0;color:#9a3412;border-bottom:1px solid #ff9800;}'
            + '@media (prefers-color-scheme: dark){#oi-sin-conexion{background:#422006;color:#ffd9a8;'
            + 'border-bottom-color:rgba(255,152,0,.45);}}';
        document.head.appendChild(s);
    }

    function mostrarBarra() {
        if (document.getElementById(BARRA_ID)) {
            return;
        }
        // El script corre en el head: si todavía no hay body (página cargada desde el
        // caché del service worker sin red), esperamos a que el documento termine.
        if (!document.body) {
            document.addEventListener('DOMContentLoaded', mostrarBarra, { once: true });
            return;
        }
        estilos();
        var barra = document.createElement('div');
        barra.id = BARRA_ID;
        barra.setAttribute('role', 'status');
        barra.setAttribute('aria-live', 'polite');
        barra.textContent = TEXTO;
        document.body.appendChild(barra);
        // Empuja el contenido: si no, la barra tapa la cabecera del panel (y la hamburguesa
        // del menú en el celular) y la pantalla sin red parece otro sitio.
        try {
            var alto = barra.getBoundingClientRect().height || 0;
            document.body.style.paddingTop = alto + 'px';
            var espacio = document.getElementById(BARRA_ID + '-espacio');
            if (!espacio) {
                espacio = document.createElement('style');
                espacio.id = BARRA_ID + '-espacio';
                document.head.appendChild(espacio);
            }
            espacio.textContent = '.fi-topbar{top:' + alto + 'px !important;}'
                + '.fi-sidebar{top:' + alto + 'px !important;height:calc(100vh - ' + alto + 'px) !important;}';
        } catch (e) {}
    }

    function ocultarBarra() {
        var barra = document.getElementById(BARRA_ID);
        if (barra) {
            barra.remove();
        }
        var espacio = document.getElementById(BARRA_ID + '-espacio');
        if (espacio) {
            espacio.remove();
        }
        if (document.body) {
            document.body.style.paddingTop = '';
        }
    }

    window.addEventListener('offline', mostrarBarra);
    window.addEventListener('online', ocultarBarra);

    if (navigator.onLine === false) {
        mostrarBarra();
    }

    // Fallo de un request de Livewire sin red: el submit no llegó al servidor.
    var original = window.fetch;
    if (original && !original.__oiSinConexion) {
        var envuelto = function (input, init) {
            var url = '';
            try {
                url = typeof input === 'string' ? input : (input && input.url) || '';
            } catch (e) {}

            return original.apply(this, arguments).catch(function (err) {
                if (String(url).indexOf('/livewire') !== -1) {
                    mostrarBarra();
                }
                throw err;
            });
        };
        envuelto.__oiSinConexion = true;
        window.fetch = envuelto;
    }
})();
</script>
