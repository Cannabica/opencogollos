<?php

namespace App\Listeners;

use Illuminate\Support\Facades\Log;
use Spatie\LaravelPasskeys\Events\PasskeyRegisteredEvent;

/**
 * El usuario acaba de registrar una passkey (la ceremonia WebAuthn verificó su
 * autenticador): cuenta como verificación de la sesión. Es lo que permite que el
 * primer login del superadmin (sin passkeys todavía) complete el alta obligatoria y
 * entre al panel sin pedirle una segunda ceremonia en el mismo minuto.
 */
class MarkPasskeyVerifiedOnRegister
{
    public function handle(PasskeyRegisteredEvent $event): void
    {
        $passkey = $event->passkey;

        if ((int) auth()->id() !== (int) $passkey->getAttribute('authenticatable_id')) {
            return;
        }

        session()->put('passkey_verified_at', now()->getTimestamp());

        Log::info('passkeys.registered', [
            'user_id' => $passkey->getAttribute('authenticatable_id'),
            'passkey_id' => $passkey->id,
            'ip' => request()->ip(),
        ]);
    }
}
