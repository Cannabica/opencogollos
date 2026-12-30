<div>
    @vite('resources/js/passkeys.js')

    <form wire:submit="validatePasskeyProperties" class="flex flex-wrap items-end gap-3">
        <div class="grow">
            <label for="passkey-name" class="block text-sm font-medium text-gray-950 dark:text-white">
                Nombre del dispositivo
            </label>
            <input
                id="passkey-name"
                type="text"
                wire:model="name"
                autocomplete="off"
                placeholder="Notebook, celular, llave…"
                class="fi-input mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5 dark:text-white"
            >
            @error('name')
                <span class="mt-1 block text-sm text-danger-600 dark:text-danger-400">{{ $message }}</span>
            @enderror
        </div>

        <x-filament::button type="submit" icon="heroicon-o-plus">
            Agregar passkey
        </x-filament::button>
    </form>

    <div class="mt-6">
        @forelse ($passkeys as $passkey)
            <div
                wire:key="passkey-{{ $passkey->id }}"
                class="flex items-center justify-between gap-4 border-b border-gray-200 py-3 last:border-0 dark:border-white/10"
            >
                <div>
                    <p class="font-medium text-gray-950 dark:text-white">{{ $passkey->name }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        {{ $passkey->last_used_at ? 'Último uso: ' . $passkey->last_used_at->diffForHumans() : 'Sin usar todavía' }}
                        · creada {{ $passkey->created_at?->diffForHumans() }}
                    </p>
                </div>

                <x-filament::button
                    color="danger"
                    size="sm"
                    wire:click="deletePasskey({{ $passkey->id }})"
                    wire:confirm="¿Eliminar esta passkey?"
                >
                    Eliminar
                </x-filament::button>
            </div>
        @empty
            <p class="text-sm text-gray-500 dark:text-gray-400">
                Todavía no tenés ninguna passkey registrada.
            </p>
        @endforelse
    </div>

    @script
        <script>
            Livewire.on('passkeyPropertiesValidated', async function (eventData) {
                const passkeyOptions = eventData[0].passkeyOptions;

                let passkey;

                try {
                    passkey = await window.startRegistration({ optionsJSON: passkeyOptions });
                } catch (error) {
                    if (window.FilamentNotification) {
                        new window.FilamentNotification()
                            .title('No se completó la ceremonia de la passkey')
                            .danger()
                            .send();
                    }

                    return;
                }

                await $wire.storePasskey(JSON.stringify(passkey));
            });
        </script>
    @endscript
</div>
