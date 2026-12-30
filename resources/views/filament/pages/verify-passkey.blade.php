<x-filament-panels::page>
    <x-filament::section
        heading="Verificá tu identidad con tu passkey"
        description="El panel de administración exige la passkey además de la contraseña. Tocá el botón y confirmá con Face ID / Touch ID / Windows Hello (o tu llave de seguridad)."
    >
        @vite('resources/js/passkeys.js')

        <x-authenticate-passkey :redirect="\App\Filament\Pages\VerifyPasskey::getPanelUrl()">
            <x-filament::button type="button" icon="heroicon-o-finger-print">
                Verificar con passkey
            </x-filament::button>
        </x-authenticate-passkey>

        <p class="mt-4 text-xs text-gray-500 dark:text-gray-400">
            ¿Perdiste el dispositivo? Pedile a quien administra el servidor que resetee tus passkeys
            (<code>php artisan passkeys:reset</code>): el próximo login con contraseña te va a pedir registrar una nueva.
        </p>
    </x-filament::section>
</x-filament-panels::page>
