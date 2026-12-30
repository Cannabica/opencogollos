{{--
    Botón "Entrar con passkey" debajo del formulario de login de Filament.
    La ceremonia WebAuthn la hace <x-authenticate-passkey> (spatie/laravel-passkeys):
    pide las opciones al server, el navegador elige la passkey y postea la aserción a
    passkeys/authenticate, que loguea al usuario y redirige a $redirect (el panel).

    Los estilos del separador van en un <style> propio con prefijo `fi-passkey-login`:
    el panel superadmin usa el CSS precompilado de Filament (no tiene theme de Vite) y
    varias utilidades de Tailwind (mb-3, h-px, bg-gray-200) no existen ahí — quedaban sin
    margen ni línea, con la «o» pegada al botón.
--}}
@vite('resources/js/passkeys.js')

<style>
    .fi-passkey-login {
        margin-top: .75rem;
        text-align: center;
    }

    .fi-passkey-login__divider {
        display: flex;
        align-items: center;
        gap: .5rem;
        margin-bottom: 1rem;
        color: rgb(113 113 122);
        font-size: .75rem;
        line-height: 1rem;
    }

    .fi-passkey-login__divider::before,
    .fi-passkey-login__divider::after {
        content: '';
        flex: 1;
        height: 1px;
        background-color: rgb(228 228 231);
    }

    .dark .fi-passkey-login__divider {
        color: rgb(161 161 170);
    }

    .dark .fi-passkey-login__divider::before,
    .dark .fi-passkey-login__divider::after {
        background-color: rgba(255 255 255 / .1);
    }
</style>

<div class="fi-passkey-login">
    <div class="fi-passkey-login__divider">
        <span>o</span>
    </div>

    <x-authenticate-passkey :redirect="$redirect">
        <x-filament::button type="button" color="gray" icon="heroicon-o-key" class="w-full">
            Entrar con passkey
        </x-filament::button>
    </x-authenticate-passkey>
</div>
