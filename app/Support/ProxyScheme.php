<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Detección de HTTPS cuando la request llega por un proxy TLS.
 *
 * Por qué existe: en QA la app se publica con un túnel de Cloudflare que le habla a Caddy por
 * HTTP. Cloudflared manda `X-Forwarded-Proto: http` (el salto al origen) y `CF-Visitor:
 * {"scheme":"https"}` (el esquema que ve el navegador). Si Laravel no lo detecta, Filament arma
 * las URLs de sus componentes Alpine (`x-load-src`, p. ej. el Choices.js del Select) en `http://`
 * y el navegador las bloquea por **mixed content**: el Select searchable queda vacío y chiquito
 * (síntoma: "los planes de cultivo no se cargan en el desplegable").
 *
 * Se evalúa en `AppServiceProvider::register()`, antes de que `TenantPanelProvider::panel()` llame
 * a `asset()`: `TrustProxies` corre en middleware y llega tarde para esas URLs.
 */
final class ProxyScheme
{
    public static function isHttps(Request $request): bool
    {
        if ($request->isSecure()) {
            return true;
        }

        if (str_contains(strtolower((string) $request->header('X-Forwarded-Proto', '')), 'https')) {
            return true;
        }

        // Cloudflare: `CF-Visitor: {"scheme":"https"}`.
        return str_contains(strtolower((string) $request->header('CF-Visitor', '')), '"https"');
    }
}
