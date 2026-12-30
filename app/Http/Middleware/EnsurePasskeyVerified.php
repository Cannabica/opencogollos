<?php

namespace App\Http\Middleware;

use App\Filament\Pages\Security;
use App\Filament\Pages\VerifyPasskey;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Segundo factor obligatorio (passkey / WebAuthn) para el panel superadmin.
 *
 * Reglas, en orden:
 *  1. Sólo aplica a superadmins (usuario sin tenant). El panel tenant no lo usa.
 *  2. Sin ninguna passkey registrada: se lo manda a "Seguridad" a registrar una
 *     (bootstrap: el primer login con contraseña obliga al alta). Es la única página
 *     del panel que puede ver en ese estado.
 *  3. Con passkey registrada y sesión sin verificar (login por contraseña): se lo manda
 *     a "Verificar identidad" (ceremonia WebAuthn con su passkey). No puede ver ni
 *     "Seguridad" ni el resto del panel: con la contraseña sola no se llega a ningún lado.
 *  4. La sesión queda verificada cuando la ceremonia de passkey ocurre
 *     (listeners de PasskeyUsedToAuthenticateEvent / PasskeyRegisteredEvent); cualquier
 *     login nuevo la borra (listener de Login).
 */
class EnsurePasskeyVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $user->tenant_id !== null) {
            return $next($request);
        }

        // El logout se permite siempre (también desde la pantalla de verificación).
        if ($request->routeIs('filament.superadmin.auth.logout')) {
            return $next($request);
        }

        $hasPasskeys = $user->passkeys()->exists();

        if (! $hasPasskeys) {
            return $request->routeIs('filament.superadmin.pages.security')
                ? $next($request)
                : redirect()->to(Security::getUrl(panel: 'superadmin'));
        }

        if ($request->session()->has('passkey_verified_at')) {
            return $next($request);
        }

        return $request->routeIs('filament.superadmin.pages.verify-passkey')
            ? $next($request)
            : redirect()->to(VerifyPasskey::getUrl(panel: 'superadmin'));
    }
}
