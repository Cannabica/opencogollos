<?php

namespace App\Telegram\Commands;

use App\Models\Action;
use App\Support\ActionText;
use App\Support\PlantState;
use App\Support\TelegramDate;
use Log;
use Telegram\Bot\Commands\Command;
use Telegram\Bot\Keyboard\Keyboard;

class ActionDetailsCommand extends Command
{
    use ChecksTelegramExpiration;

    protected string $name = 'actiondetails';
    // ⚠️ OJO con la sintaxis: el SDK (3.16) NO soporta `{arg?:patrón}` — genera la regex
    // `(?:/)(?:actiondetails)(?:@\w*bot)?\s+`, se come el argumento y no captura nada, así que
    // `/actiondetails 5` contestaba SIEMPRE "Debes especificar un ID de acción válido" (medido
    // 2026-09-28 con `makeRegexPattern()` por reflection). Con `{action_id}` el grupo se arma bien
    // (`(?<action_id>[^ ]++)?`) y la validación numérica la hace el `handle()`.
    protected string $pattern = '{action_id}';
    protected string $description = 'Muestra detalles de una acción específica';

    public function handle()
    {
        $telegramUser = $this->getUpdate()->getMessage()->getFrom();
        $telegramUserId = $this->getUpdate()->getCallbackQuery()
            ? $this->getUpdate()->getCallbackQuery()->getFrom()->getId()
            : $telegramUser->getId();

        Log::info('ActionDetailsCommand triggered', [
            'telegram_user_id' => $telegramUserId,
        ]);

        $association = $this->checkTelegramAssociation($telegramUserId);
        if (!$association) {
            Log::warning('Unauthorized access attempt', ['telegram_user_id' => $telegramUserId]);
            return;
        }

        $actionId = $this->getUpdate()->getCallbackQuery()
            ? explode(':', $this->getUpdate()->getCallbackQuery()->getData())[1]
            : $this->argument('action_id');

        if (!$actionId || !is_numeric($actionId)) {
            $keyboard = Keyboard::make()->inline();
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '📋 Ver últimas acciones',
                    'callback_data' => 'actions_page:0',
                ]),
            ]);

            $this->replyWithMessage([
                'text' => "❌ <b>Falta el ID de la acción</b>\nElegí una acción desde /acciones o tocá el botón de abajo.",
                'parse_mode' => 'HTML',
                'reply_markup' => $keyboard,
            ]);
            return;
        }

        $action = Action::where('id', $actionId)
            ->where('tenant_id', $association->tenant_id)
            ->with(['indoor', 'action_type', 'plants.seedType'])
            ->first();

        if (!$action) {
            $keyboard = Keyboard::make()->inline();
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '📋 Ver últimas acciones',
                    'callback_data' => 'actions_page:0',
                ]),
            ]);

            $this->replyWithMessage([
                'text' => "❌ <b>Acción no encontrada</b>\nLa acción que buscás no existe o no pertenece a tu cultivo.",
                'parse_mode' => 'HTML',
                'reply_markup' => $keyboard,
            ]);
            Log::warning('Action not found', ['action_id' => $actionId]);
            return;
        }

        $indoorName = $action->indoor ? $action->indoor->name : 'Sin ubicación';
        $date = TelegramDate::dateOnly($action->action_date);
        $typeId = (int) $action->action_type_id;
        $typeLabel = ActionText::typeLabel($typeId, $action->action_type?->name);

        $messageParts = [
            ActionText::typeIcon($typeId).' <b>'.e($typeLabel).'</b>',
            '',
            '📅 <b>Fecha:</b> '.$date,
            '🏠 <b>Indoor:</b> '.e($indoorName),
        ];

        $data = is_array($action->data) ? $action->data : [];
        $images = [];
        $details = [];

        switch ($typeId) {
            case 1:
                $irrigation = $data['irrigation'] ?? [];
                if (($irrigation['irrigation_type'] ?? null) === 'timer') {
                    $details[] = '⏱️ <b>Duración:</b> '.ActionText::amount(null, isset($irrigation['timer']) ? (int) $irrigation['timer'] : null);
                } else {
                    $details[] = '💦 <b>Cantidad:</b> '.ActionText::amount(isset($irrigation['liters']) ? (float) $irrigation['liters'] : null);
                }
                $details[] = '🚰 <b>Tipo:</b> '.(($irrigation['irrigation_type'] ?? null) === 'timer' ? 'Por tiempo' : 'Por litros');
                break;

            case 2:
                $pruning = ActionText::pruningTypes($data['pruning']['pruning_type'] ?? []);
                $details[] = '✂️ <b>Tipo de poda:</b> '.($pruning !== '' ? e($pruning) : 'Sin detalle');
                break;

            case 3:
                $app = $data['product_application'] ?? [];
                $details[] = '🌿 <b>Aplicación:</b> '.e(ActionText::applicationType($app['application_type'] ?? null));
                $observation = trim((string) ($app['observation'] ?? ''));
                if ($observation !== '') {
                    $details[] = '📝 <b>Producto / notas:</b> '.e($observation);
                }
                break;

            case 4:
                $transplant = $data['transplant'] ?? [];
                $pot = trim((string) ($transplant['new_flowerpot'] ?? $transplant['new_pot_size'] ?? ''));
                $capacity = $transplant['new_capacity'] ?? null;
                $parts = [];
                if ($pot !== '') {
                    $parts[] = e($pot);
                }
                if ($capacity !== null && $capacity !== '') {
                    $parts[] = ActionText::number($capacity).' L';
                }
                $details[] = '🪴 <b>Nueva maceta:</b> '.($parts !== [] ? implode(' · ', $parts) : 'Sin detalle');
                break;

            case 5:
                $observation = $data['observation'] ?? [];
                $comments = trim((string) ($observation['comments'] ?? ''));
                $details[] = '📝 <b>Comentario:</b> '.($comments !== '' ? e($comments) : 'Sin descripción');
                if (isset($observation['image'])) {
                    $images = is_array($observation['image']) ? $observation['image'] : [$observation['image']];
                    $details[] = '🖼️ <b>Fotos:</b> '.count($images);
                }
                break;

            case 6:
                $details[] = '🥀 La planta se marcó como muerta.';
                break;

            case 7:
                $details[] = '🔄 <b>Nuevo estado:</b> '.PlantState::label($data['change_state']['state'] ?? null, true);
                break;
        }

        if ($details !== []) {
            $messageParts[] = '';
            $messageParts[] = '🗒️ <b>Detalles:</b>';
            foreach ($details as $detail) {
                $messageParts[] = '• '.$detail;
            }
        }

        $messageParts[] = '';
        $plants = $action->plants;

        if ($plants->isEmpty()) {
            $messageParts[] = '🌱 <b>Plantas:</b> sin plantas asociadas';
        } else {
            $messageParts[] = '🌱 <b>Plantas ('.$plants->count().'):</b>';
            foreach ($plants as $plant) {
                $line = '• <b>'.e($plant->name).'</b> — '.PlantState::label($plant->state, true);
                $age = PlantState::ageDays($plant->germination_date);
                if ($age !== null) {
                    $line .= ' · día '.$age;
                }
                $messageParts[] = $line;
            }
        }

        if ($action->user) {
            $messageParts[] = '';
            $messageParts[] = '👤 <b>Registrada por:</b> '.e($action->user->name);
        }

        $message = implode("\n", $messageParts);

        $keyboard = Keyboard::make()->inline();

        foreach ($plants->take(6) as $plant) {
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '🌱 Ver '.e($plant->name),
                    'callback_data' => 'plantdetails:'.$plant->id,
                ]),
            ]);
        }

        if ($typeId === 1) {
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '💧 Repetir este riego',
                    'callback_data' => 'repeat_irrigation:'.$action->id,
                ]),
            ]);
        }

        $keyboard->row([
            Keyboard::inlineButton([
                'text' => '⬅️ Volver a acciones',
                'callback_data' => 'actions_page:0',
            ]),
        ]);

        $this->replyWithMessage([
            'text' => $message,
            'parse_mode' => 'HTML',
            'reply_markup' => $keyboard,
        ]);

        if ($typeId === 5 && !empty($images)) {
            foreach ($images as $imagePath) {
                try {
                    $fullPath = (string) storage_path('app/public/'.$imagePath);
                    $storagePath = storage_path('app/public/'.dirname($imagePath));
                    if (!is_dir($storagePath)) {
                        mkdir($storagePath, 0755, true);
                    }

                    if (file_exists($fullPath)) {
                        $this->replyWithPhoto([
                            'photo' => \Telegram\Bot\FileUpload\InputFile::create(
                                $fullPath,
                                basename($imagePath)
                            ),
                            'caption' => '📷 Observación · '.$date,
                        ]);
                    } else {
                        Log::error('Observation photo not found', [
                            'action_id' => $actionId,
                            'image_path' => $fullPath,
                        ]);
                    }
                } catch (\Exception $e) {
                    Log::error('Failed to send observation photo', [
                        'action_id' => $actionId,
                        'error' => $e->getMessage(),
                        'image_path' => $imagePath,
                    ]);
                }
            }
        }

        Log::info('Action details sent', [
            'action_id' => $actionId,
            'tenant_id' => $association->tenant_id,
        ]);
    }
}
