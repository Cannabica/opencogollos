<?php

namespace App\Telegram\Commands;

use App\Models\Indoor;
use App\Support\ActionText;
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
                    'text' => '❌ Tu asociación ha expirado o no existe. Por favor autentícate nuevamente con /auth TU_TOKEN',
                    'parse_mode' => 'HTML',
                ]);
                return;
            }

            $indoors = Indoor::withCount([
                'plants as active_plants_count' => fn ($query) => $query->where('state', '!=', 'muerta'),
                'actions',
            ])
                ->where('tenant_id', $existingAssociation->tenant_id)
                ->orderBy('name')
                ->get();

            Log::debug('IndoorDetailsCommand executed', [
                'update_id' => $this->getUpdate()?->getUpdateId(),
                'user_id' => $telegramUserId,
                'tenant_id' => $existingAssociation->tenant_id,
                'indoors_count' => $indoors->count(),
            ]);

            if ($indoors->isEmpty()) {
                $this->replyWithMessage([
                    'text' => "🏠 Todavía no tenés indoors cargados.\nPodés crear tu primer indoor desde el panel web para organizar tus plantas.",
                    'parse_mode' => 'HTML',
                ]);
                return;
            }

            $totalPlants = $indoors->sum('active_plants_count');
            $totalActions = $indoors->sum('actions_count');
            $indoorsWord = $indoors->count() === 1 ? 'indoor' : 'indoors';

            $message = '🏠 <b>Mis indoors</b> · '.$indoors->count().' '.$indoorsWord
                .' · '.$totalPlants.' '.($totalPlants === 1 ? 'planta' : 'plantas')
                .' · '.$totalActions.' '.($totalActions === 1 ? 'acción' : 'acciones')
                ."\n\n";

            foreach ($indoors as $indoor) {
                $message .= '🏠 <b>'.e($indoor->name).'</b>'."\n";

                $dimensions = ActionText::number($indoor->large).'×'
                    .ActionText::number($indoor->width).'×'
                    .ActionText::number($indoor->height).' cm';
                $message .= '📏 '.e($dimensions).' · 🌱 '.$indoor->active_plants_count
                    .' '.($indoor->active_plants_count === 1 ? 'planta activa' : 'plantas activas')
                    .' · 📋 '.$indoor->actions_count.' '.($indoor->actions_count === 1 ? 'acción' : 'acciones')."\n";

                $equipment = [];
                $lamps = is_array($indoor->lamps) ? $indoor->lamps : [];
                if ($lamps !== []) {
                    $lampParts = [];
                    foreach ($lamps as $lamp) {
                        if (!is_array($lamp)) {
                            continue;
                        }
                        $power = !empty($lamp['power']) ? ActionText::number($lamp['power']).'W' : '';
                        $tech = !empty($lamp['technology']) ? mb_strtoupper((string) $lamp['technology']) : '';
                        $lampParts[] = trim($power.' '.$tech);
                    }
                    if ($lampParts !== []) {
                        $equipment[] = '💡 '.e(implode(', ', array_filter($lampParts)));
                    }
                }

                $fans = is_array($indoor->fans) ? $indoor->fans : [];
                if ($fans !== []) {
                    $sizes = [];
                    foreach ($fans as $fan) {
                        if (is_array($fan) && !empty($fan['inches'])) {
                            $sizes[] = ActionText::number($fan['inches']).'″';
                        }
                    }
                    $equipment[] = '🌀 '.count($fans).' '.(count($fans) === 1 ? 'ventilador' : 'ventiladores')
                        .($sizes !== [] ? ' ('.implode(', ', $sizes).')' : '');
                }

                $equipment[] = '💧 Higrómetro: '.($indoor->hygometer ? 'sí' : 'no');
                $equipment[] = '💨 Humidificador: '.($indoor->humidifier ? 'sí' : 'no');

                $message .= '⚙️ '.implode(' · ', $equipment)."\n";

                $schedule = [];
                if ($indoor->scheduled_time !== null) {
                    $schedule[] = $indoor->scheduled_time.' min de apertura';
                }
                if ($indoor->times_a_day !== null) {
                    $schedule[] = $indoor->times_a_day.' '.($indoor->times_a_day === 1 ? 'vez' : 'veces').' por día';
                }
                if ($indoor->peak_quantity !== null) {
                    $schedule[] = $indoor->peak_quantity.' '.($indoor->peak_quantity === 1 ? 'pico' : 'picos').' por planta';
                }
                $days = is_array($indoor->scheduled_days) ? array_values(array_filter($indoor->scheduled_days)) : [];
                if ($days !== []) {
                    $schedule[] = 'días: '.implode(', ', array_map(fn ($d) => mb_strtolower((string) $d), $days));
                }

                if ($schedule !== []) {
                    $message .= '⏰ Programación: '.e(implode(' · ', $schedule))."\n";
                } else {
                    $message .= "⏰ Programación: sin configurar\n";
                }

                $message .= "\n";
            }

            $this->replyWithMessage([
                'text' => trim($message),
                'parse_mode' => 'HTML',
            ]);

        } catch (\Exception $e) {
            $this->replyWithMessage([
                'text' => '❌ Error: '.htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'),
                'parse_mode' => 'HTML',
            ]);
        }
    }
}
