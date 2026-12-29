{{--
    Runtime de la PWA en el panel (Fase 2):
      - Registra el service worker (`GET /sw.js`, scope `/`).
      - Muestra una barra fija «Sin conexión — los cambios no se van a guardar» cuando el
        navegador pierde la red o cuando falla un POST a /livewire (el panel es Livewire:
        el submit no llega y sin aviso el usuario cree que guardó).
    Los estilos de la barra van inline en un <style> creado por el script para que la barra
    funcione en cualquier página del panel sin depender de un rebuild de CSS.
--}}
<script data-navigate-once>
(function () {
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(function () {});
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
        var texto = document.createElement('span');
        texto.textContent = TEXTO;
        barra.appendChild(texto);
        // Sin señal se puede seguir cargando una acción: el formulario offline queda
        // precacheado y manda la cola cuando vuelva la red.
        var enlace = document.createElement('a');
        enlace.href = '/offline/accion';
        enlace.textContent = '{{ __('Offline form') }}';
        enlace.style.cssText = 'margin-left:.5rem;color:inherit;font-weight:700;text-decoration:underline;white-space:nowrap';
        barra.appendChild(enlace);
        document.body.appendChild(barra);
    }

    function ocultarBarra() {
        var barra = document.getElementById(BARRA_ID);
        if (barra) {
            barra.remove();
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
