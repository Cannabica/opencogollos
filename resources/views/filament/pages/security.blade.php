<x-filament-panels::page>
    <x-filament::section
        heading="Passkeys (claves de acceso)"
        description="Con una passkey entrás sin contraseña (Face ID, Touch ID, Windows Hello o una llave de seguridad). En el panel de administración además es el segundo factor obligatorio: la contraseña sola no alcanza."
    >
        @livewire('passkeys-manager')
    </x-filament::section>

    <x-filament::section
        heading="Recomendaciones"
        collapsed
    >
        <ul class="list-disc space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
            <li>Registrá al menos dos passkeys (notebook y celular) para no depender de un solo dispositivo.</li>
            <li>Las passkeys quedan guardadas en tu gestor de contraseñas (iCloud, Google, 1Password) o en la llave física: no viajan al servidor.</li>
            <li>Si perdés todos los dispositivos, un administrador por SSH puede resetearlas (<code>php artisan passkeys:reset tu@email</code>).</li>
            <li>La última passkey de un administrador no se puede borrar: primero registrá otra.</li>
        </ul>
    </x-filament::section>
</x-filament-panels::page>
