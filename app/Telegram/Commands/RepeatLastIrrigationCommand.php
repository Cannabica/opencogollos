<?php

namespace App\Telegram\Commands;

use App\Models\Action;
use App\Support\ActionText;
use App\Support\TelegramDate;
use Log;
use Telegram\Bot\Commands\Command;
use Telegram\Bot\Keyboard\Keyboard;

class RepeatLastIrrigationCommand extends Command
{
    use ChecksTelegramExpiration;

    protected string $name = 'repetirriego';
    protected string $description = 'Repite el último riego realizado';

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

            $lastIrrigation = Action::with(['plants', 'indoor'])
                ->where('tenant_id', $existingAssociation->tenant_id)
                ->where('action_type_id', 1)
                ->orderByDesc('action_date')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            if (!$lastIrrigation) {
                $this->replyWithMessage([
                    'text' => "💧 Todavía no hay riegos registrados.\nCuando registres uno desde el panel web, vas a poder repetirlo desde acá.",
                    'parse_mode' => 'HTML',
                ]);
                return;
            }

            $indoorName = $lastIrrigation->indoor->name ?? 'Sin indoor';

            $lines = [
                '💧 <b>Repetir último riego</b>',
                '',
                '🏠 <b>Indoor:</b> '.e($indoorName),
                '📅 <b>Fecha:</b> '.TelegramDate::dateOnly($lastIrrigation->action_date),
                '💦 <b>Riego:</b> '.e(ActionText::detail($lastIrrigation)),
                '',
            ];

            $plants = $lastIrrigation->plants;
            $lines[] = '🌱 <b>Plantas ('.$plants->count().'):</b>';
            if ($plants->isEmpty()) {
                $lines[] = '• Sin plantas asociadas';
            } elseif ($plants->count() <= 10) {
                foreach ($plants as $plant) {
                    $lines[] = '• '.e($plant->name);
                }
            } else {
                $lines[] = '• '.$plants->count().' plantas en total';
            }

            $lines[] = '';
            $lines[] = '¿Querés registrar este riego de nuevo?';

            $keyboard = Keyboard::make()->inline();
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '✅ Sí, repetir riego',
                    'callback_data' => 'repeat_irrigation:'.$lastIrrigation->id,
                ]),
                Keyboard::inlineButton([
                    'text' => '❌ Cancelar',
                    'callback_data' => 'cancel_repeat_irrigation',
                ]),
            ]);

            $this->replyWithMessage([
                'text' => implode("\n", $lines),
                'reply_markup' => $keyboard,
                'parse_mode' => 'HTML',
            ]);

        } catch (\Exception $e) {
            Log::error('RepeatLastIrrigationCommand error', [
                'error' => $e->getMessage(),
            ]);

            $this->replyWithMessage([
                'text' => '❌ Error: '.htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'),
                'parse_mode' => 'HTML',
            ]);
        }
    }
}
