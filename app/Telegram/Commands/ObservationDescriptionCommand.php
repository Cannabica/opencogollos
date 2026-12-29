<?php

namespace App\Telegram\Commands;

use App\Services\TelegramObservationService;
use Illuminate\Support\Facades\Log;
use Telegram\Bot\Commands\Command;
use Telegram\Bot\Commands\CommandInterface;
use Throwable;

/**
 * Completa el flujo foto -> observación cuando el usuario manda texto en el paso
 * "¿agregás una descripción?".
 *
 * El router (`App\Telegram\UpdateRouter`) manda acá cualquier texto que no sea un comando
 * mientras el estado de la observación esté en `ask_description`, además de `/skip` y
 * `/cancelar`.
 *
 * - texto libre  => crea la observación con esa descripción
 * - /skip        => crea la observación sin descripción
 * - /cancelar    => descarta el flujo y limpia el estado
 */
class ObservationDescriptionCommand extends Command implements CommandInterface
{
    use ChecksTelegramExpiration;

    protected string $name = 'observationdescription';
    protected string $description = 'Completa la descripción de una observación con foto';

    public function handle()
    {
        try {
            $update = $this->getUpdate();
            $message = $update->message;

            if (! $message || ! $message->from) {
                return;
            }

            $telegramUserId = (int) $message->from->id;
            $association = $this->checkTelegramAssociation($telegramUserId);
            if (! $association) {
                return;
            }

            $text = trim((string) ($message->text ?? ''));
            $lower = mb_strtolower($text);

            if ($lower === '/cancelar') {
                cache()->forget(TelegramObservationService::CACHE_PREFIX.$telegramUserId);

                $this->replyWithMessage([
                    'text' => '❌ Observación cancelada. No se guardó ninguna acción.',
                ]);

                return;
            }

            $description = in_array($lower, ['/skip', 'skip'], true) ? '' : $text;

            $service = app(TelegramObservationService::class);
            $result = $service->createFromCache($telegramUserId, (int) $association->tenant_id, $description);

            if (! $result['ok']) {
                Log::warning('ObservationDescriptionCommand: no se pudo crear la observación', [
                    'user_id' => $telegramUserId,
                    'error' => $result['error'] ?? 'desconocido',
                ]);

                $this->replyWithMessage([
                    'text' => '⚠️ No hay una observación en curso o ya expiró. Mandá la foto nuevamente para empezar de nuevo.',
                ]);

                return;
            }

            $this->replyWithMessage([
                'text' => $service->successMessage($result, $description),
                'parse_mode' => 'HTML',
            ]);
        } catch (Throwable $e) {
            Log::error('ObservationDescriptionCommand error', [
                'error' => $e->getMessage(),
                'exception' => $e,
            ]);

            $this->replyWithMessage([
                'text' => '⚠️ Ocurrió un error inesperado. Por favor intenta nuevamente.',
            ]);
        }
    }
}
