<?php

namespace App\Telegram\Commands;

use App\Models\Tenant;
use App\Services\TelegramActionFlowService;
use Log;
use Telegram\Bot\Commands\Command;

class RegisterActionCommand extends Command
{
    use ChecksTelegramExpiration;

    protected string $name = 'registrar';
    protected string $description = 'Registra una acción desde el chat (riego, poda, aplicación, trasplante, baja, estado)';

    public function handle()
    {
        try {
            $message = $this->getUpdate()->message;
            if (! $message || ! $message->from) {
                return;
            }
            $telegramUserId = (int) $message->from->id;
            $association = $this->checkTelegramAssociation($telegramUserId);
            if (! $association) {
                $this->replyWithMessage([
                    'text' => '🔒 Tu asociación venció o no existe. Renovala con /auth TU_TOKEN.',
                    'parse_mode' => 'HTML',
                ]);

                return;
            }

            $tenant = Tenant::find($association->tenant_id);
            if (! $tenant) {
                $this->replyWithMessage([
                    'text' => '❌ No encontré tu grupo. Probá /start.',
                    'parse_mode' => 'HTML',
                ]);

                return;
            }

            $view = app(TelegramActionFlowService::class)->start($telegramUserId, (int) $tenant->id);

            $this->replyWithMessage([
                'text' => $view['text'],
                'parse_mode' => 'HTML',
                'reply_markup' => $view['keyboard'],
            ]);
        } catch (\Throwable $e) {
            Log::error('RegisterActionCommand error: '.$e->getMessage());
            $this->replyWithMessage([
                'text' => '❌ No pude abrir el registro de acciones. Probá de nuevo en un momento.',
                'parse_mode' => 'HTML',
            ]);
        }
    }
}
