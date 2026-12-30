<?php

namespace App\Console\Commands;

use App\Models\User;
use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Spatie\LaravelPasskeys\Models\Passkey;

/**
 * Lista las passkeys (WebAuthn) registradas de un usuario. Sirve para el soporte
 * ("¿qué dispositivos tiene?"): id, nombre del dispositivo, último uso y alta.
 *
 * Break-glass: desde SSH, en el server.
 */
class PasskeysListCommand extends Command
{
    protected $signature = 'passkeys:list {email : Email del usuario}';

    protected $description = 'Lista las passkeys (WebAuthn) registradas de un usuario';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error('No existe un usuario con ese email.');

            return self::FAILURE;
        }

        /** @var Collection<int, Passkey> $passkeys */
        $passkeys = $user->passkeys()->latest()->get();

        if ($passkeys->isEmpty()) {
            $this->warn("El usuario {$user->email} no tiene passkeys registradas.");

            return self::SUCCESS;
        }

        $rows = [];

        foreach ($passkeys as $passkey) {
            $createdAt = $passkey->getAttribute('created_at');
            $lastUsedAt = $passkey->getAttribute('last_used_at');

            $rows[] = [
                $passkey->getKey(),
                (string) $passkey->getAttribute('name'),
                $createdAt instanceof DateTimeInterface ? $createdAt->format('Y-m-d H:i:s') : '',
                $lastUsedAt instanceof DateTimeInterface ? $lastUsedAt->format('Y-m-d H:i:s') : 'nunca',
            ];
        }

        $this->table(['ID', 'Nombre', 'Creada', 'Último uso'], $rows);

        return self::SUCCESS;
    }
}
