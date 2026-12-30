<?php

namespace App\Listeners;

use Illuminate\Auth\Events\Login;

/**
 * Un login nuevo (contraseña o passkey) arranca sin la verificación de passkey en la
 * sesión. Si el login fue por passkey, acto seguido PasskeyUsedToAuthenticateEvent la
 * vuelve a marcar (ver MarkPasskeyVerified).
 */
class ClearPasskeyVerification
{
    public function handle(Login $event): void
    {
        session()->forget('passkey_verified_at');
    }
}
