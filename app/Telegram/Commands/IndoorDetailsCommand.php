<?php

namespace App\Telegram\Commands;

use App\Models\Tenant;
use App\Telegram\Presenters\IndoorDetailsPresenter;
use Log;
use Telegram\Bot\Commands\Command;

class IndoorDetailsCommand extends Command
{
    use ChecksTelegramExpiration;

    protected string $name = 'indoordetails';
    protected string $description = 'Muestra lista de indoors o detalles de uno específico';

    public function handle()
    {
        try {
            $telegramUserId = $this->getUpdate()->getMessage()->getFrom()->getId();

            $existingAssociation = $this->checkTelegramAssociation($telegramUserId);
            if (!$existingAssociation) {
                $this->replyWithMessage([
                    'text' => '🔒 Tu asociación venció o no existe. Renovala con /auth TU_TOKEN.',
                    'parse_mode' => 'HTML',
                ]);
                return;
            }

            $tenant = Tenant::find($existingAssociation->tenant_id);
            $rendered = $tenant ? app(IndoorDetailsPresenter::class)->renderList($tenant) : null;

            Log::debug('IndoorDetailsCommand executed', [
                'update_id' => $this->getUpdate()?->getUpdateId(),
                'user_id' => $telegramUserId,
                'tenant_id' => $existingAssociation->tenant_id,
                'has_indoors' => $rendered !== null,
            ]);

            if ($rendered === null) {
                $this->replyWithMessage([
                    'text' => "🏠 Todavía no tenés indoors cargados.\nPodés crear tu primer indoor desde el panel web para organizar tus plantas.",
                    'parse_mode' => 'HTML',
                ]);
                return;
            }

            $this->replyWithMessage([
                'text' => $rendered['text'],
                'parse_mode' => 'HTML',
                'reply_markup' => $rendered['keyboard'],
            ]);
        } catch (\Exception $e) {
            $this->replyWithMessage([
                'text' => '❌ Error: '.htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'),
                'parse_mode' => 'HTML',
            ]);
        }
    }
}
