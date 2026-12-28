<?php

namespace App\Telegram\Commands;

use App\Models\Action;
use App\Models\Plant;
use App\Support\ActionText;
use App\Support\PlantState;
use App\Support\TelegramDate;
use Log;
use Telegram\Bot\Commands\Command;
use Telegram\Bot\Keyboard\Keyboard;

class PlantDetailsCommand extends Command
{
    use ChecksTelegramExpiration;

    protected string $name = 'plantdetails';
    // ⚠️ OJO con la sintaxis: el SDK (3.16) NO soporta `{arg?:patrón}` (ver ActionDetailsCommand).
    protected string $pattern = '{plant_id}';
    protected string $description = 'Muestra detalles de una planta específica';

    protected function translateIndicesToLabels($data, array $options): string
    {
        if (empty($data)) {
            return '';
        }

        if (is_array($data)) {
            $indices = $data;
        } elseif (is_string($data)) {
            $decoded = json_decode($data, true);
            $indices = is_array($decoded) ? $decoded : [$data];
        } else {
            $indices = [$data];
        }

        $labels = [];
        foreach ($indices as $index) {
            if (is_numeric($index) && isset($options[intval($index)])) {
                $labels[] = $options[intval($index)];
            } elseif (is_string($index) && in_array($index, $options)) {
                $labels[] = $index;
            }
        }

        return implode(', ', array_unique($labels));
    }

    public function handle()
    {
        $telegramUser = $this->getUpdate()->getMessage()->getFrom();
        $telegramUserId = $this->getUpdate()->getCallbackQuery()
            ? $this->getUpdate()->getCallbackQuery()->getFrom()->getId()
            : $telegramUser->getId();

        Log::info('PlantDetailsCommand triggered', [
            'telegram_user_id' => $telegramUserId,
        ]);

        $association = $this->checkTelegramAssociation($telegramUserId);
        if (!$association) {
            Log::warning('Unauthorized access attempt', ['telegram_user_id' => $telegramUserId]);
            return;
        }

        $plantId = $this->getUpdate()->getCallbackQuery()
            ? explode(':', $this->getUpdate()->getCallbackQuery()->getData())[1]
            : $this->argument('plant_id');

        if (!$plantId || !is_numeric($plantId)) {
            $keyboard = Keyboard::make()->inline();
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '🌱 Ver mis plantas',
                    'callback_data' => 'plants_page:0',
                ]),
            ]);

            $this->replyWithMessage([
                'text' => "❌ <b>Falta el ID de la planta</b>\nElegí una planta desde /plantslist o tocá el botón de abajo.",
                'parse_mode' => 'HTML',
                'reply_markup' => $keyboard,
            ]);
            return;
        }

        $plant = Plant::where('id', $plantId)
            ->whereHas('indoor', fn ($query) => $query->where('tenant_id', $association->tenant_id))
            ->with(['indoor', 'seedType'])
            ->first();

        if (!$plant) {
            $keyboard = Keyboard::make()->inline();
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '🌱 Ver mis plantas',
                    'callback_data' => 'plants_page:0',
                ]),
            ]);

            $this->replyWithMessage([
                'text' => "❌ <b>Planta no encontrada</b>\nLa planta que buscás no existe o no pertenece a tu cultivo.",
                'parse_mode' => 'HTML',
                'reply_markup' => $keyboard,
            ]);
            Log::warning('Plant not found', ['plant_id' => $plantId]);
            return;
        }

        $actions = Action::where('tenant_id', $association->tenant_id)
            ->whereHas('plants', function ($query) use ($plantId) {
                $query->where('plant_id', $plantId);
            })
            ->with(['action_type', 'indoor'])
            ->orderByDesc('action_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->take(5)
            ->get();

        $actionStats = Action::where('tenant_id', $association->tenant_id)
            ->whereHas('plants', function ($query) use ($plantId) {
                $query->where('plant_id', $plantId);
            })
            ->selectRaw('action_type_id, count(*) as count')
            ->groupBy('action_type_id')
            ->with('action_type')
            ->get();

        $totalActions = $actionStats->sum('count');

        $indoorName = $plant->indoor ? $plant->indoor->name : 'Sin ubicación';
        $state = PlantState::label($plant->state, true);

        $messageParts = [
            '🌱 <b>'.e($plant->name).'</b>',
            '',
            '📋 <b>Estado:</b> '.$state,
            '🏠 <b>Indoor:</b> '.e($indoorName),
        ];

        $potParts = [];
        if ($plant->flowerpot) {
            $potParts[] = e($plant->flowerpot);
        }
        if ($plant->capacity) {
            $potParts[] = ActionText::number($plant->capacity).' L';
        }
        if ($potParts !== []) {
            $messageParts[] = '🪴 <b>Maceta:</b> '.implode(' · ', $potParts);
        }

        if ($plant->base_floor) {
            $baseFloor = $this->translateIndicesToLabels(
                $plant->base_floor,
                \App\Filament\Tenant\Resources\PlantsResource::BASE_FLOOR_OPTIONS
            );
            if ($baseFloor !== '') {
                $messageParts[] = '🪨 <b>Sustrato:</b> '.e($baseFloor);
            }
        }

        if ($plant->soil_enrichment) {
            $soilEnrichment = $this->translateIndicesToLabels(
                $plant->soil_enrichment,
                \App\Filament\Tenant\Resources\PlantsResource::SOIL_ENRICHMENT_OPTIONS
            );
            if ($soilEnrichment !== '') {
                $messageParts[] = '🌾 <b>Enriquecimiento:</b> '.e($soilEnrichment);
            }
        }

        if ($plant->seedType) {
            $seedLine = '🌱 <b>Semilla:</b> '.e($plant->seedType->name);
            $seedParts = [];
            if ($plant->seedType->ratio_thc) {
                $seedParts[] = 'THC '.ActionText::number($plant->seedType->ratio_thc).'%';
            }
            if ($plant->seedType->ratio_cbd) {
                $seedParts[] = 'CBD '.ActionText::number($plant->seedType->ratio_cbd).'%';
            }
            if ($plant->seedType->flowering_time) {
                $seedParts[] = 'Floración '.ActionText::number($plant->seedType->flowering_time).' sem.';
            }
            if ($seedParts !== []) {
                $seedLine .= "\n   ".e(implode(' · ', $seedParts));
            }
            $messageParts[] = $seedLine;
        }

        if ($plant->germination_date) {
            $germination = date('d/m/Y', strtotime($plant->germination_date));
            $age = PlantState::ageDays($plant->germination_date);
            $messageParts[] = '📅 <b>Germinación:</b> '.$germination.($age !== null ? ' · día '.$age : '');
        }

        if ($actionStats->isNotEmpty()) {
            $messageParts[] = '';
            $messageParts[] = '📊 <b>Acciones ('.$totalActions.'):</b>';
            foreach ($actionStats as $stat) {
                $percentage = $totalActions > 0 ? round(($stat->count / $totalActions) * 100) : 0;
                $icon = ActionText::typeIcon((int) $stat->action_type_id);
                $label = ActionText::typeLabel((int) $stat->action_type_id, $stat->action_type?->name);
                $messageParts[] = '• '.$icon.' '.e($label).': '.$stat->count.' ('.$percentage.'%)';
            }
        }

        if ($actions->isNotEmpty()) {
            $messageParts[] = '';
            $messageParts[] = '⏳ <b>Últimas acciones:</b>';
            foreach ($actions as $action) {
                $when = TelegramDate::dateOnlyRelative($action->action_date);
                $messageParts[] = '• 🕒 '.$when.' — '.ActionText::headline($action);
            }
        } else {
            $messageParts[] = '';
            $messageParts[] = 'Todavía no hay acciones registradas para esta planta.';
        }

        $message = implode("\n", $messageParts);

        $keyboard = Keyboard::make()->inline();
        $keyboard->row([
            Keyboard::inlineButton([
                'text' => '⬅️ Volver a plantas',
                'callback_data' => 'plants_page:0',
            ]),
        ]);

        $this->replyWithMessage([
            'text' => $message,
            'parse_mode' => 'HTML',
            'reply_markup' => $keyboard,
        ]);

        Log::info('Plant details sent', [
            'plant_id' => $plantId,
            'tenant_id' => $association->tenant_id,
        ]);
    }
}
