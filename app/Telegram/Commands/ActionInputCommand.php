<?php

namespace App\Telegram\Commands;

use App\Services\TelegramActionFlowService;
use Log;
use Telegram\Bot\Commands\Command;

class ActionInputCommand extends Command
{
    use ChecksTelegramExpiration;

    protected string $name = 'actioninput';
    protected string $description = 'Recibe texto libre de un flujo de registro de acción (interno)';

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
                return;
            }

            $text = (string) ($message->text ?? '');
            app(TelegramActionFlowService::class)->handleText($message, (int) $association->tenant_id, $text);
        } catch (\Throwable $e) {
            Log::error('ActionInputCommand error: '.$e->getMessage());
        }
    }
}
