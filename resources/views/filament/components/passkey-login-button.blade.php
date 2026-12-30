{{--
    Botón "Entrar con passkey" debajo del formulario de login de Filament.
    La ceremonia WebAuthn la hace <x-authenticate-passkey> (spatie/laravel-passkeys):
    pide las opciones al server, el navegador elige la passkey y postea la aserción a
    passkeys/authenticate, que loguea al usuario y redirige a $redirect (el panel).
--}}
@vite('resources/js/passkeys.js')

<div class="fi-passkey-login mt-3 text-center">
    <div class="mb-3 flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
        <span class="h-px flex-1 bg-gray-200 dark:bg-white/10"></span>
        <span>o</span>
        <span class="h-px flex-1 bg-gray-200 dark:bg-white/10"></span>
    </div>

    <x-authenticate-passkey :redirect="$redirect">
        <x-filament::button type="button" color="gray" icon="heroicon-o-key" class="w-full">
            Entrar con passkey
        </x-filament::button>
    </x-authenticate-passkey>
</div>
