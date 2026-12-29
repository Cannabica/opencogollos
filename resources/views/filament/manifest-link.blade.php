{{--
    Manifest de la PWA (WS4 · T4.6 · hallazgo H1 resuelto en T9.5).

    La ruta `manifest` (GET /manifest.json → ManifestController) devuelve el JSON
    dinamico con `name`/`short_name` = config('app.name'), asi que la misma
    instalacion ve el nombre de su producto. Lo que faltaba era DECLARARLO: el
    unico `rel="manifest"` vivia en resources/views/welcome.blade.php, una vista
    muerta sin referencias (la ruta `/` redirige a /tenant/login), por lo que
    ningun navegador lo descubria.

    Se registra por render hook en el HEAD de los paneles Filament (tenant y
    superadmin), que son las paginas que si se renderizan.
--}}
<link rel="manifest" href="{{ route('manifest') }}">

{{-- Barra de estado del celular con el azul de marca (claro) / slate (oscuro). --}}
<meta name="theme-color" content="#2369B5" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0F172A" media="(prefers-color-scheme: dark)">

{{-- iOS no lee los iconos del manifest: este link pone el icono en la pantalla principal. --}}
<link rel="apple-touch-icon" sizes="180x180" href="/apple-icon-180x180.png">
<link rel="apple-touch-icon" href="/apple-icon-180x180.png">

{{-- viewport-fit=cover: la app instalada (standalone) dibuja detrás del notch y del gesto;
     Filament emite su <meta name="viewport"> al principio del head sin ese valor, así que
     lo completamos acá (es el único del documento). --}}
<script data-navigate-once>
    (function () {
        var m = document.querySelector('meta[name="viewport"]');
        if (m && m.content.indexOf('viewport-fit') === -1) {
            m.content = m.content + ', viewport-fit=cover';
        }
    })();
</script>

{{-- PWA: beforeinstallprompt se dispara antes de que exista la tarjeta «Instalá la app»;
     guardamos el evento para que la tarjeta lo use con un botón (prompt() nativo). --}}
<script data-navigate-once>
    window.__oiInstall = window.__oiInstall || { event: null };
    window.addEventListener('beforeinstallprompt', function (e) {
        e.preventDefault();
        window.__oiInstall.event = e;
        document.dispatchEvent(new CustomEvent('oi-install-disponible'));
    });
    window.addEventListener('appinstalled', function () {
        window.__oiInstall.event = null;
        document.dispatchEvent(new CustomEvent('oi-install-hecha'));
    });
</script>
