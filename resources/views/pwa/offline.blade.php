<!DOCTYPE html>
<html lang="es-AR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#2369B5" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0F172A" media="(prefers-color-scheme: dark)">
    <meta name="robots" content="noindex">
    <title>{{ __('Offline') }} — {{ config('platform.brand_name') ?: config('app.name') }}</title>
    <style>
        :root { color-scheme: light dark; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            background: #F6FAFE;
            color: #0F172A;
            font-family: Inter, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        }
        .oi-offline {
            width: 100%;
            max-width: 22rem;
            text-align: center;
        }
        .oi-offline svg { width: 100%; height: auto; display: block; margin: 0 auto 1.25rem; }
        h1 { margin: 0 0 0.5rem; font-size: 1.25rem; line-height: 1.25; }
        p { margin: 0 0 1.25rem; font-size: 0.9375rem; line-height: 1.5; color: #4b5563; }
        button {
            min-height: 44px;
            padding: 0 1.25rem;
            border: 0;
            border-radius: 0.5rem;
            background: #2369B5;
            color: #ffffff;
            font: inherit;
            font-weight: 600;
            cursor: pointer;
        }
        button:hover { background: #1A4F88; }
        button:focus-visible { outline: 2px solid #1A4F88; outline-offset: 2px; }
        @media (prefers-color-scheme: dark) {
            body { background: #0F172A; color: #F8FAFC; }
            p { color: #CBD5E1; }
            a { color: #8EBAEE !important; }
            button { background: #5E9CE6; color: #0B1220; }
            button:hover { background: #8EBAEE; }
        }
    </style>
</head>
<body>
    <main class="oi-offline" role="main">
        {!! \App\Support\Pwa\OfflineIllustration::svg() !!}

        <h1>{{ __('You are offline') }}</h1>
        <p>{{ __('We could not reach the server. When the connection comes back, try again.') }}</p>

        <button type="button" onclick="location.reload()">{{ __('Retry') }}</button>

        <p style="margin-top:1.5rem">
            <a href="/offline/accion" style="display:inline-flex;align-items:center;min-height:44px;color:#2369B5;font-size:.9375rem;font-weight:600">
                Cargar una acción sin conexión
            </a>
        </p>
    </main>
</body>
</html>
