{{--
    Pantalla mínima para cargar una acción sin conexión (fallback sin sesión).

    La pantalla real que ve el usuario es la página del panel `AccionSinConexion`
    (/tenant/accion-sin-conexion), que el service worker sirve en /tenant/actions/create
    cuando falla la red y que se ve igual que la app (menú, cabecera, colores). Esta de acá
    sólo se usa si el precache se hizo sin sesión (login) o si se abre /offline/accion
    a mano: mismo formulario, sin el marco del panel.
--}}
<!DOCTYPE html>
<html lang="es-AR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#2369B5" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0F172A" media="(prefers-color-scheme: dark)">
    <meta name="robots" content="noindex">
    <title>Crear Acción — {{ config('platform.brand_name') ?: config('app.name') }}</title>
    <style>
        :root { color-scheme: light dark; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 0 0 calc(1.5rem + env(safe-area-inset-bottom));
            background: #F6FAFE;
            color: #0F172A;
            font-family: Inter, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            line-height: 1.4;
        }
        main { max-width: 34rem; margin: 0 auto; padding: 1rem; }
        .cabecera { display: flex; align-items: center; gap: .75rem; margin-bottom: 1rem; }
        .cabecera .marca { width: 2.25rem; height: 2.25rem; border-radius: .625rem; background: #2369B5; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: .875rem; flex: none; }
        h1 { margin: 0; font-size: 1.25rem; line-height: 1.25; }
        .subtitulo { margin: 0; font-size: .8125rem; color: #4b5563; }
        @media (prefers-color-scheme: dark) {
            body { background: #0F172A; color: #F8FAFC; }
            .subtitulo { color: #CBD5E1; }
        }
    </style>
</head>
<body>
<main role="main">
    <div class="cabecera">
        <span class="marca" aria-hidden="true">{{ mb_substr(config('platform.brand_name') ?: config('app.name'), 0, 1) }}</span>
        <div>
            <h1>Crear Acción</h1>
            <p class="subtitulo">Sin conexión — lo que cargues queda en el celular y se sube solo cuando vuelva la señal.</p>
        </div>
    </div>

    @include('pwa.partials.offline-action-form')
</main>
</body>
</html>
