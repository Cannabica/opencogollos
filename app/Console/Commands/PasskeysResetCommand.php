<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Borra TODAS las passkeys de un usuario. Es el break-glass del superadmin: si pierde
 * el único dispositivo, desde SSH (no desde la web) se le borran las passkeys y el
 * próximo login con contraseña lo obliga a registrar una nueva (EnsurePasskeyVerified).
 */
class PasskeysResetCommand extends Command
{
    protected $signature = 'passkeys:reset {email : Email del usuario} {--force : No preguntar}';

    protected $description = 'Borra todas las passkeys (WebAuthn) de un usuario (break-glass del superadmin)';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error('No existe un usuario con ese email.');

            return self::FAILURE;
        }

        $count = $user->passkeys()->count();

        if ($count === 0) {
            $this->info("El usuario {$user->email} no tiene passkeys registradas.");

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Borrar las {$count} passkey(s) de {$user->email}?")) {
            return self::SUCCESS;
        }

        $user->passkeys()->delete();

        $this->info("Borradas {$count} passkey(s) de {$user->email}.");
        $this->line('El próximo login con contraseña va a pedir registrar una nueva.');

        return self::SUCCESS;
    }
}
