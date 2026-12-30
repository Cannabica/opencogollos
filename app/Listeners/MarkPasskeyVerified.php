<?php

namespace App\Listeners;

use Illuminate\Support\Facades\Log;
use Spatie\LaravelPasskeys\Events\PasskeyUsedToAuthenticateEvent;

/**
 * El usuario se autenticó con su passkey (botón «Entrar con passkey» o la página de
 * verificación del superadmin): se marca la sesión como verificada para que
 * EnsurePasskeyVerified deje operar el panel.
 */
class MarkPasskeyVerified
{
    public function handle(PasskeyUsedToAuthenticateEvent $event): void
    {
        $passkey = $event->passkey;

        if ((int) auth()->id() !== (int) $passkey->getAttribute('authenticatable_id')) {
            return;
        }

        session()->put('passkey_verified_at', now()->getTimestamp());

        Log::info('passkeys.verified', [
            'user_id' => $passkey->getAttribute('authenticatable_id'),
            'passkey_id' => $passkey->id,
            'ip' => request()->ip(),
        ]);
    }
}
