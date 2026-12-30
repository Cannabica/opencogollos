<?php

namespace App\Livewire;

use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyRegisterOptionsAction;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Support\Config;
use Throwable;

/**
 * Alta y baja de passkeys (WebAuthn) del usuario logueado, con la estética de Filament.
 *
 * Envuelve las acciones de spatie/laravel-passkeys: el JS (resources/js/passkeys.js
 * expone startRegistration) hace la ceremonia en el navegador y devuelve la
 * credencial para que StorePasskeyAction la verifique y la guarde.
 */
class PasskeysManager extends Component
{
    #[Validate('required|string|max:120')]
    public string $name = '';

    public function render(): View
    {
        return view('livewire.passkeys-manager', [
            'passkeys' => auth()->user()?->passkeys()->latest()->get() ?? collect(),
        ]);
    }

    public function validatePasskeyProperties(): void
    {
        $this->validate();

        /** @var GeneratePasskeyRegisterOptionsAction $action */
        $action = Config::getAction('generate_passkey_register_options', GeneratePasskeyRegisterOptionsAction::class);

        $options = $action->execute(auth()->user());

        session()->put('passkey-registration-options', $options);

        $this->dispatch('passkeyPropertiesValidated', ['passkeyOptions' => json_decode($options)]);
    }

    public function storePasskey(string $passkey): void
    {
        try {
            /** @var StorePasskeyAction $action */
            $action = Config::getAction('store_passkey', StorePasskeyAction::class);

            $action->execute(
                auth()->user(),
                $passkey,
                session()->pull('passkey-registration-options'),
                request()->getHost(),
                ['name' => $this->name],
            );
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages([
                'name' => 'No se pudo crear la passkey. Probá de nuevo.',
            ])->errorBag('passkeyForm');
        }

        $this->name = '';

        Notification::make()
            ->title('Passkey creada')
            ->body('Ya podés usarla para entrar a la plataforma.')
            ->success()
            ->send();

        $this->dispatch('passkey-stored');
    }

    public function deletePasskey(int|string $passkeyId): void
    {
        $user = auth()->user();

        // Un superadmin con una sola passkey no puede quedarse sin ninguna:
        // perdería el segundo factor obligatorio. Primero registra otra.
        if ($user && $user->tenant_id === null && $user->passkeys()->count() <= 1) {
            Notification::make()
                ->title('No se puede eliminar la última passkey')
                ->body('Registrá otra antes de borrar esta: el panel de administración la exige.')
                ->danger()
                ->send();

            return;
        }

        $user?->passkeys()->whereKey($passkeyId)->delete();

        Notification::make()
            ->title('Passkey eliminada')
            ->success()
            ->send();
    }
}
