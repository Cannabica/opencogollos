<?php

namespace App\Telegram\Commands;

use App\Models\Tenant;
use App\Telegram\Commands\ChecksTelegramExpiration;
use App\Telegram\Presenters\PlantsListPresenter;
use Log;
use Telegram\Bot\Commands\Command;
use Telegram\Bot\Commands\CommandBus;

class PlantsListCommand extends Command
{
    use ChecksTelegramExpiration;

    protected string $name = 'plantslist';
    protected string $description = 'Lista todas las plantas del tenant';

    public function getCommandBus(): CommandBus
    {
        return $this->telegram->getCommandBus();
    }

    public function handle()
    {
        try {
            $telegramUserId = $this->getUpdate()->getMessage()->getFrom()->getId();

            // Check for valid (non-expired) association
            $existingAssociation = $this->checkTelegramAssociation($telegramUserId);
            if (!$existingAssociation) {
                return;
            }

            $tenant = Tenant::find($existingAssociation->tenant_id);

            if (!$tenant) {
                $this->replyWithMessage([
                    'text' => '❌ Primero debes autenticarte con /auth TU_TOKEN',
                    'parse_mode' => 'HTML'
                ]);
                return;
            }

            $rendered = app(PlantsListPresenter::class)->render($tenant, 0);

            if ($rendered === null) {
                $this->replyWithMessage([
                    'text' => "🌱 Todavía no tenés plantas cargadas.\nPodés agregarlas desde el panel web para empezar a registrar acciones.",
                    'parse_mode' => 'HTML'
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
                'text' => '❌ Error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'),
                'parse_mode' => 'HTML'
            ]);
            Log::error('PlantsListCommand error: ' . $e->getMessage());
        }
    }
}
