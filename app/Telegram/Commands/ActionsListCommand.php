<?php

namespace App\Telegram\Commands;

use App\Models\Tenant;
use App\Telegram\Commands\ChecksTelegramExpiration;
use App\Telegram\Presenters\ActionsListPresenter;
use Log;
use Telegram\Bot\Commands\Command;

class ActionsListCommand extends Command
{
    use ChecksTelegramExpiration;

    protected string $name = 'acciones';
    protected string $description = 'Lista todas las acciones organizadas por indoor';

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

            $rendered = app(ActionsListPresenter::class)->render($tenant);

            if ($rendered === null) {
                $this->replyWithMessage([
                    'text' => "📋 Todavía no hay acciones registradas.\nMandá una foto para crear tu primera observación o agregá acciones desde el panel web.",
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
            Log::error('ActionsListCommand error: ' . $e->getMessage());
        }
    }
}
