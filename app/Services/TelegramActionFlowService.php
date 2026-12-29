<?php

namespace App\Services;

use App\Models\Action;
use App\Models\ActionType;
use App\Models\Indoor;
use App\Models\Plant;
use App\Models\Tenant;
use App\Support\ActionText;
use App\Support\PlantState;
use App\Support\TelegramDate;
use App\Support\WeatherText;
use App\Services\Weather\WeatherService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Telegram\Bot\Keyboard\Keyboard;
use Telegram\Bot\Laravel\Facades\Telegram;
use Throwable;

/**
 * Flujo guiado para registrar acciones generales desde el chat (sin foto):
 * riego, poda, aplicación, trasplante, baja y cambio de estado.
 *
 * El estado vive en cache (`action_flow_<telegram_user_id>`) para que los toques
 * de botones no dependan del texto del mensaje y el flujo sobra doble tap.
 *
 * Reglas:
 * - siempre se valida indoor/plantas contra el tenant de la asociación;
 * - la sesión se consume antes de crear la acción (idempotencia);
 * - cambio de estado a floración respeta el límite legal de 9 plantas.
 */
class TelegramActionFlowService
{
    public const CACHE_PREFIX = 'action_flow_';

    public const FLOWERING_LIMIT = 9;

    public const PRUNING_OPTIONS = [
        'excess' => 'Excedente de hojas',
        'dry' => 'Hojas amarillentas o secas',
        'apical' => 'Apical',
        'topping' => 'Topping',
        'scrog' => 'Scrog',
    ];

    public const APPLICATION_OPTIONS = [
        'vege' => '🌿 Vegetativo',
        'flora' => '🌸 Floración',
        'plantula' => '🌱 Plántula',
        'plague' => '🛡️ Anti-plaga',
        'soap' => '🧼 Lavado con jabón potásico',
        'other' => '🧪 Otro',
    ];

    public const TRANSPLANT_POTS = [
        'geo' => 'Geotextiles',
        'plastic' => 'Plásticas',
        'bag' => 'Bolsones',
    ];

    public const TRANSPLANT_CAPACITIES = [3, 5, 7, 10, 12, 15, 20, 30, 40, 50, 75];

    public const STATE_OPTIONS = [
        'germinacion' => ['label' => '🌱 Germinación', 'db' => 'Etapa de Germinación'],
        'plantula' => ['label' => '🌿 Plántula', 'db' => 'Etapa de Plantula'],
        'vegetativa' => ['label' => '🌿 Vegetativa', 'db' => 'Etapa Vegetativa'],
        'floracion' => ['label' => '🌸 Floración', 'db' => 'Etapa Floracion'],
    ];

    private const TYPE_NAMES = [
        1 => '💧 Riego',
        2 => '✂️ Poda',
        3 => '🧪 Aplicación',
        4 => '🪴 Trasplante',
        5 => '📷 Observación',
        6 => '🥀 Baja de planta',
        7 => '🔄 Cambio de estado',
    ];

    // ------------------------------------------------------------------
    // Entrada desde comando / botón
    // ------------------------------------------------------------------

    /**
     * @return array{text: string, keyboard: Keyboard}
     */
    public function start(int $telegramUserId, int $tenantId): array
    {
        $session = $this->freshSession($tenantId);
        $this->saveSession($telegramUserId, $session);

        return $this->typeMenu($session);
    }

    // ------------------------------------------------------------------
    // Callbacks flow:*
    // ------------------------------------------------------------------

    public function handleCallback($callbackQuery, string $data, int $tenantId): void
    {
        $userId = (int) $callbackQuery->from->id;
        $chatId = (int) $callbackQuery->message->chat->id;
        $messageId = (int) $callbackQuery->message->message_id;
        $parts = explode(':', $data);
        $action = $parts[1] ?? '';

        try {
            if ($action === 'start' || $action === 'type_menu') {
                $session = $this->freshSession($tenantId);
                $this->saveSession($userId, $session);
                $view = $this->typeMenu($session);
                $this->answer($callbackQuery, '➕ Registrar acción');
                $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

                return;
            }

            if ($action === 'cancel') {
                cache()->forget(self::CACHE_PREFIX.$userId);
                $this->answer($callbackQuery, '❌ Acción cancelada');
                $this->edit($chatId, $messageId, "❌ Acción cancelada.\nNo se registró nada.");

                return;
            }

            $session = $this->getSession($userId, $tenantId);
            if ($session === null) {
                $this->answer($callbackQuery, '⚠️ La sesión expiró. Tocá «Registrar acción» de nuevo.', true);

                return;
            }

            switch ($action) {
                case 'type':
                    $typeId = (int) ($parts[2] ?? 0);
                    if ($typeId === 5) {
                        cache()->forget(self::CACHE_PREFIX.$userId);
                        $this->answer($callbackQuery, '📷 Observación con foto');
                        $this->edit(
                            $chatId,
                            $messageId,
                            "📷 <b>Observación con foto</b>\n\nMandá una foto (o varias) al chat y la registramos como observación:\nelegís indoor, plantas y descripción.",
                            $this->cancelKeyboard()
                        );

                        return;
                    }
                    if (! in_array($typeId, [1, 2, 3, 4, 6, 7], true)) {
                        $this->answer($callbackQuery, '❌ Tipo no válido', true);

                        return;
                    }
                    $session['type_id'] = $typeId;
                    $session['step'] = 'select_indoor';
                    $session['indoor_id'] = null;
                    $session['selected_plants'] = [];
                    $session['page'] = 0;
                    $this->saveSession($userId, $session);
                    $view = $this->indoorMenu($tenantId, $session);
                    $this->answer($callbackQuery, self::TYPE_NAMES[$typeId]);
                    $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

                    return;

                case 'indoor':
                    $indoorId = (int) ($parts[2] ?? 0);
                    $indoor = Indoor::where('tenant_id', $tenantId)->find($indoorId);
                    if (! $indoor) {
                        $this->answer($callbackQuery, '❌ No se encontró el indoor', true);

                        return;
                    }
                    $session['indoor_id'] = $indoor->id;
                    $session['selected_plants'] = [];
                    $session['page'] = 0;
                    $session['step'] = 'select_plants';
                    $this->saveSession($userId, $session);
                    $view = $this->selectionView($tenantId, $session);
                    $this->answer($callbackQuery, '🏠 Indoor seleccionado');
                    $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

                    return;

                case 'toggle':
                    $plantId = (int) ($parts[2] ?? 0);
                    if ($session['step'] !== 'select_plants') {
                        $this->answer($callbackQuery, '⚠️ La selección ya no está disponible', true);

                        return;
                    }
                    $plant = $this->findIndoorPlant($tenantId, (int) $session['indoor_id'], $plantId);
                    if (! $plant) {
                        $this->answer($callbackQuery, '❌ No se encontró la planta', true);

                        return;
                    }
                    $selected = array_values(array_map('intval', $session['selected_plants'] ?? []));
                    if (in_array($plant->id, $selected, true)) {
                        $selected = array_values(array_diff($selected, [$plant->id]));
                        $toast = '☐ '.$plant->name.' desmarcada';
                    } else {
                        $selected[] = $plant->id;
                        $toast = '✅ '.$plant->name.' marcada';
                    }
                    $session['selected_plants'] = array_values(array_unique($selected));
                    $this->saveSession($userId, $session);
                    $view = $this->selectionView($tenantId, $session);
                    $this->answer($callbackQuery, $toast);
                    $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

                    return;

                case 'all':
                    if ($session['step'] !== 'select_plants') {
                        $this->answer($callbackQuery, '⚠️ La selección ya no está disponible', true);

                        return;
                    }
                    $plants = $this->indoorPlants($tenantId, (int) $session['indoor_id']);
                    $session['selected_plants'] = $plants->pluck('id')->map(fn ($id) => (int) $id)->all();
                    $this->saveSession($userId, $session);
                    $view = $this->selectionView($tenantId, $session);
                    $this->answer($callbackQuery, '🌿 Todas las plantas seleccionadas');
                    $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

                    return;

                case 'page':
                    $page = (int) ($parts[2] ?? 0);
                    if ($session['step'] !== 'select_plants') {
                        $this->answer($callbackQuery, '⚠️ La selección ya no está disponible', true);

                        return;
                    }
                    $view = $this->selectionView($tenantId, $session, $page);
                    $session['page'] = $view['page'];
                    $this->saveSession($userId, $session);
                    $this->answer($callbackQuery, '🔃 Cambiando página...');
                    $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

                    return;

                case 'next':
                    if ($session['step'] !== 'select_plants') {
                        $this->answer($callbackQuery, '⚠️ La selección ya no está disponible', true);

                        return;
                    }
                    if (empty($session['selected_plants'])) {
                        $this->answer($callbackQuery, 'Elegí al menos una planta', true);

                        return;
                    }
                    $this->advanceFromSelection($callbackQuery, $userId, $tenantId, $chatId, $messageId, $session);

                    return;

                case 'back_plants':
                    if (empty($session['indoor_id'])) {
                        $this->answer($callbackQuery, '⚠️ La sesión expiró', true);

                        return;
                    }
                    $session['step'] = 'select_plants';
                    $this->saveSession($userId, $session);
                    $view = $this->selectionView($tenantId, $session);
                    $this->answer($callbackQuery, '⬅️ Volver');
                    $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

                    return;

                case 'irr':
                    $this->handleIrrigationChoice($callbackQuery, $userId, $tenantId, $chatId, $messageId, $session, $parts);

                    return;

                case 'prune':
                    $key = (string) ($parts[2] ?? '');
                    if (! array_key_exists($key, self::PRUNING_OPTIONS)) {
                        $this->answer($callbackQuery, '❌ Tipo de poda no válido', true);

                        return;
                    }
                    $selected = $session['pruning_types'] ?? [];
                    if (in_array($key, $selected, true)) {
                        $selected = array_values(array_diff($selected, [$key]));
                    } else {
                        $selected[] = $key;
                    }
                    $session['pruning_types'] = $selected;
                    $this->saveSession($userId, $session);
                    $view = $this->pruningView($session);
                    $this->answer($callbackQuery, '✂️ '.self::PRUNING_OPTIONS[$key]);
                    $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

                    return;

                case 'prune_done':
                    if (empty($session['pruning_types'])) {
                        $this->answer($callbackQuery, 'Elegí al menos un tipo de poda', true);

                        return;
                    }
                    $session['data'] = ['pruning' => ['pruning_type' => array_values($session['pruning_types'])]];
                    $this->finishFromCallback($callbackQuery, $userId, $tenantId, $chatId, $messageId, $session, '✂️ Poda');

                    return;

                case 'app':
                    $key = (string) ($parts[2] ?? '');
                    if (! array_key_exists($key, self::APPLICATION_OPTIONS)) {
                        $this->answer($callbackQuery, '❌ Tipo de aplicación no válido', true);

                        return;
                    }
                    $session['application_type'] = $key;
                    $session['step'] = 'awaiting_application_note';
                    $this->saveSession($userId, $session);
                    $this->answer($callbackQuery, self::APPLICATION_OPTIONS[$key]);
                    $this->askApplicationNote($chatId, $session);

                    return;

                case 'pot':
                    $key = (string) ($parts[2] ?? '');
                    if (! array_key_exists($key, self::TRANSPLANT_POTS)) {
                        $this->answer($callbackQuery, '❌ Maceta no válida', true);

                        return;
                    }
                    $session['transplant_pot'] = self::TRANSPLANT_POTS[$key];
                    $session['step'] = 'transplant_capacity';
                    $this->saveSession($userId, $session);
                    $view = $this->capacityView($session);
                    $this->answer($callbackQuery, '🪴 '.self::TRANSPLANT_POTS[$key]);
                    $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

                    return;

                case 'cap':
                    $capacity = (int) ($parts[2] ?? 0);
                    if (! in_array($capacity, self::TRANSPLANT_CAPACITIES, true)) {
                        $this->answer($callbackQuery, '❌ Capacidad no válida', true);

                        return;
                    }
                    $session['data'] = ['transplant' => [
                        'new_flowerpot' => (string) ($session['transplant_pot'] ?? ''),
                        'new_capacity' => $capacity,
                        'preview_key' => uniqid(),
                    ]];
                    $this->finishFromCallback($callbackQuery, $userId, $tenantId, $chatId, $messageId, $session, '🪴 Trasplante');

                    return;

                case 'states':
                    $session['step'] = 'state_pick';
                    $this->saveSession($userId, $session);
                    $view = $this->stateView($session);
                    $this->answer($callbackQuery, '🔄 Cambio de estado');
                    $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

                    return;

                case 'state':
                    $key = (string) ($parts[2] ?? '');
                    if (! array_key_exists($key, self::STATE_OPTIONS)) {
                        $this->answer($callbackQuery, '❌ Estado no válido', true);

                        return;
                    }
                    $session['new_state_key'] = $key;
                    if ($key === 'floracion') {
                        $budget = $this->floweringBudget($tenantId, $session['selected_plants'] ?? []);
                        if (! $budget['ok']) {
                            $this->saveSession($userId, $session);
                            $this->answer($callbackQuery, '❌ Límite legal de floración', true);
                            $view = $this->floweringBlockedView($budget);
                            $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

                            return;
                        }
                        $session['step'] = 'confirm';
                        $session['confirm_kind'] = 'state';
                        $session['data'] = ['change_state' => ['state' => self::STATE_OPTIONS[$key]['db']]];
                        $this->saveSession($userId, $session);
                        $view = $this->stateConfirmView($session, $budget);
                        $this->answer($callbackQuery, '🌸 Floración');
                        $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

                        return;
                    }
                    $session['data'] = ['change_state' => ['state' => self::STATE_OPTIONS[$key]['db']]];
                    $this->finishFromCallback($callbackQuery, $userId, $tenantId, $chatId, $messageId, $session, '🔄 Cambio de estado');

                    return;

                case 'confirm':
                    if (($session['step'] ?? null) !== 'confirm') {
                        $this->answer($callbackQuery, '⚠️ La confirmación expiró', true);

                        return;
                    }
                    $label = ($session['confirm_kind'] ?? '') === 'baja' ? '🥀 Baja de planta' : '🔄 Cambio de estado';
                    $this->finishFromCallback($callbackQuery, $userId, $tenantId, $chatId, $messageId, $session, $label);

                    return;

                default:
                    $this->answer($callbackQuery, '❌ Acción no reconocida');

                    return;
            }
        } catch (Throwable $e) {
            Log::error('TelegramActionFlowService callback error', [
                'data' => $data,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            $this->answer($callbackQuery, '❌ Error procesando la acción', true);
        }
    }

    // ------------------------------------------------------------------
    // Texto libre (cantidad de riego / nota de aplicación)
    // ------------------------------------------------------------------

    public function handleText($message, int $tenantId, string $text): void
    {
        $userId = (int) $message->from->id;
        $chatId = (int) $message->chat->id;
        $text = trim($text);

        $session = $this->getSession($userId, $tenantId);
        if ($session === null) {
            $this->send($chatId, "⚠️ No hay ninguna acción en curso.\nUsá /registrar para empezar.");

            return;
        }

        $step = $session['step'] ?? '';
        $lower = mb_strtolower($text);

        if (in_array($lower, ['/cancelar', 'cancelar'], true)) {
            cache()->forget(self::CACHE_PREFIX.$userId);
            $this->send($chatId, "❌ Acción cancelada.\nNo se registró nada.");

            return;
        }

        if ($step === 'awaiting_application_note') {
            $note = in_array($lower, ['/skip', 'skip', '-'], true) ? '' : mb_substr($text, 0, 300);
            $session['data'] = ['product_application' => [
                'application_type' => (string) $session['application_type'],
                'reminder_time' => 'none',
                'observation' => $note,
                'comments' => '',
            ]];
            $result = $this->createFromSession($userId, $tenantId, $session);
            if (! $result['ok']) {
                $this->send($chatId, $result['message']);

                return;
            }
            $this->send($chatId, $this->successMessage($result['action'], $result['plants'], $result['indoor'], $session), $this->successKeyboard());

            return;
        }

        if ($step === 'awaiting_irrigation_amount') {
            $parsed = $this->parseAmount($text);
            if ($parsed === null) {
                $this->send($chatId, "No entendí la cantidad.\nEscribí algo como «750 ml», «2 L» o «15 min» (o /cancelar).");

                return;
            }
            $session['data'] = ['irrigation' => $parsed];
            $result = $this->createFromSession($userId, $tenantId, $session);
            if (! $result['ok']) {
                $this->send($chatId, $result['message']);

                return;
            }
            $this->send($chatId, $this->successMessage($result['action'], $result['plants'], $result['indoor'], $session), $this->successKeyboard());

            return;
        }

        $this->send($chatId, "🤔 No entendí ese mensaje.\nUsá el menú de abajo o /help para ver qué puedo hacer.");
    }

    // ------------------------------------------------------------------
    // Vistas
    // ------------------------------------------------------------------

    /**
     * @return array{text: string, keyboard: Keyboard}
     */
    private function typeMenu(array $session): array
    {
        $keyboard = Keyboard::make()->inline();
        $keyboard->row([
            $this->btn('💧 Riego', 'flow:type:1'),
            $this->btn('✂️ Poda', 'flow:type:2'),
        ]);
        $keyboard->row([
            $this->btn('🧪 Aplicación', 'flow:type:3'),
            $this->btn('🪴 Trasplante', 'flow:type:4'),
        ]);
        $keyboard->row([$this->btn('📷 Observación con foto', 'flow:type:5')]);
        $keyboard->row([
            $this->btn('🥀 Baja de planta', 'flow:type:6'),
            $this->btn('🔄 Cambio de estado', 'flow:type:7'),
        ]);
        $keyboard->row([$this->btn('❌ Cancelar', 'flow:cancel')]);

        return [
            'text' => "➕ <b>Registrar acción</b>\n\nElegí qué querés registrar:",
            'keyboard' => $keyboard,
        ];
    }

    private function indoorMenu(int $tenantId, array $session): array
    {
        $indoors = Indoor::where('tenant_id', $tenantId)
            ->withCount(['plants as active_plants_count' => fn ($q) => $q->where('state', '!=', 'muerta')])
            ->orderBy('name')
            ->get()
            ->filter(fn (Indoor $indoor) => $indoor->active_plants_count > 0)
            ->values();

        if ($indoors->isEmpty()) {
            $keyboard = Keyboard::make()->inline()->row([$this->btn('❌ Cancelar', 'flow:cancel')]);

            return [
                'text' => "➕ <b>Registrar acción</b>\n\nTodavía no tenés plantas activas en ningún indoor.\nAgregá plantas desde el panel web para registrar acciones desde acá.",
                'keyboard' => $keyboard,
            ];
        }

        $keyboard = Keyboard::make()->inline();
        foreach ($indoors as $indoor) {
            $keyboard->row([$this->btn('🏠 '.ActionText::limit($indoor->name, 28).' ('.$indoor->active_plants_count.')', 'flow:indoor:'.$indoor->id)]);
        }
        $keyboard->row([$this->btn('❌ Cancelar', 'flow:cancel')]);

        $typeName = self::TYPE_NAMES[$session['type_id']] ?? 'Acción';

        return [
            'text' => "➕ <b>Registrar acción</b> — {$typeName}\n\nElegí el indoor:",
            'keyboard' => $keyboard,
        ];
    }

    private function selectionView(int $tenantId, array $session, ?int $page = null): array
    {
        $indoor = Indoor::where('tenant_id', $tenantId)->find($session['indoor_id']);
        $plants = $this->indoorPlants($tenantId, (int) $session['indoor_id']);
        $selected = array_values(array_map('intval', $session['selected_plants'] ?? []));

        $pageSize = 8;
        $pages = (int) max(1, ceil($plants->count() / $pageSize));
        $page = max(0, min($page ?? (int) ($session['page'] ?? 0), $pages - 1));
        $pagePlants = $plants->slice($page * $pageSize, $pageSize)->values();

        $keyboard = Keyboard::make()->inline();
        $buttons = [];

        foreach ($pagePlants as $plant) {
            $checked = in_array((int) $plant->id, $selected, true);
            $label = ($checked ? '✅ ' : '☐ ').ActionText::limit($plant->name, 20);
            $buttons[] = $this->btn($label, 'flow:toggle:'.$plant->id);
        }

        foreach (array_chunk($buttons, 2) as $group) {
            $keyboard->row($group);
        }

        $keyboard->row([$this->btn('🌿 Todas las plantas', 'flow:all')]);
        $keyboard->row([
            $this->btn('✅ Continuar ('.count($selected).')', 'flow:next'),
            $this->btn('❌ Cancelar', 'flow:cancel'),
        ]);

        if ($pages > 1) {
            $nav = [];
            if ($page > 0) {
                $nav[] = $this->btn('⬅️ Anterior', 'flow:page:'.($page - 1));
            }
            if ($page < $pages - 1) {
                $nav[] = $this->btn('Siguiente ➡️', 'flow:page:'.($page + 1));
            }
            if ($nav !== []) {
                $keyboard->row($nav);
            }
        }

        $typeName = self::TYPE_NAMES[$session['type_id']] ?? 'Acción';
        $text = "{$typeName} — <b>".e($indoor->name ?? 'Sin indoor')."</b>\n";
        $text .= '🌱 <b>Plantas activas:</b> '.$plants->count()."\n";
        if ($pages > 1) {
            $text .= '📄 <b>Página '.($page + 1).'/'.$pages."</b>\n";
        }
        $text .= "\n📋 <b>Seleccioná una o más plantas:</b>\n";
        $text .= 'Tocá las plantas para marcarlas (✅) y después «Continuar».';

        return ['text' => $text, 'keyboard' => $keyboard, 'page' => $page, 'pages' => $pages];
    }

    private function irrigationView(array $session): array
    {
        $indoor = Indoor::where('tenant_id', $session['tenant_id'])->find($session['indoor_id']);
        $count = count($session['selected_plants'] ?? []);
        $keyboard = Keyboard::make()->inline();
        $keyboard->row([
            $this->btn('500 ml', 'flow:irr:l:0.5'),
            $this->btn('1 L', 'flow:irr:l:1'),
        ]);
        $keyboard->row([
            $this->btn('2 L', 'flow:irr:l:2'),
            $this->btn('5 L', 'flow:irr:l:5'),
        ]);
        $keyboard->row([
            $this->btn('⏱️ Por temporizador (15 min)', 'flow:irr:t:15'),
        ]);
        $keyboard->row([
            $this->btn('✍️ Otro valor', 'flow:irr:other'),
        ]);
        $keyboard->row([
            $this->btn('⬅️ Volver', 'flow:back_plants'),
            $this->btn('❌ Cancelar', 'flow:cancel'),
        ]);

        return [
            'text' => "💧 <b>Riego</b> — ".e($indoor->name ?? 'Sin indoor')."\n"
                .'🌱 '.$this->selectedLabel($count)."\n\n¿Cuánta agua?".$this->weatherNote($indoor, 1),
            'keyboard' => $keyboard,
        ];
    }

    private function pruningView(array $session): array
    {
        $selected = $session['pruning_types'] ?? [];
        $indoor = Indoor::where('tenant_id', $session['tenant_id'])->find($session['indoor_id']);

        $keyboard = Keyboard::make()->inline();
        $buttons = [];
        foreach (self::PRUNING_OPTIONS as $key => $label) {
            $checked = in_array($key, $selected, true);
            $buttons[] = $this->btn(($checked ? '✅ ' : '☐ ').$label, 'flow:prune:'.$key);
        }
        foreach (array_chunk($buttons, 2) as $group) {
            $keyboard->row($group);
        }
        $keyboard->row([$this->btn('✅ Listo ('.count($selected).')', 'flow:prune_done')]);
        $keyboard->row([
            $this->btn('⬅️ Volver', 'flow:back_plants'),
            $this->btn('❌ Cancelar', 'flow:cancel'),
        ]);

        return [
            'text' => "✂️ <b>Poda</b> — ".e($indoor->name ?? 'Sin indoor')."\n"
                .'🌱 '.$this->selectedLabel(count($session['selected_plants'] ?? []))."\n\n¿Qué tipo de poda?"
                ."\nTocá para marcar una o varias y después «Listo»:",
            'keyboard' => $keyboard,
        ];
    }

    private function applicationView(array $session): array
    {
        $indoor = Indoor::where('tenant_id', $session['tenant_id'])->find($session['indoor_id']);
        $keyboard = Keyboard::make()->inline();
        $buttons = [];
        foreach (self::APPLICATION_OPTIONS as $key => $label) {
            $buttons[] = $this->btn($label, 'flow:app:'.$key);
        }
        foreach (array_chunk($buttons, 2) as $group) {
            $keyboard->row($group);
        }
        $keyboard->row([
            $this->btn('⬅️ Volver', 'flow:back_plants'),
            $this->btn('❌ Cancelar', 'flow:cancel'),
        ]);

        return [
            'text' => "🧪 <b>Aplicación de producto</b> — ".e($indoor->name ?? 'Sin indoor')."\n"
                .'🌱 '.$this->selectedLabel(count($session['selected_plants'] ?? []))."\n\n¿Para qué es la aplicación?".$this->weatherNote($indoor, 3),
            'keyboard' => $keyboard,
        ];
    }

    private function capacityView(array $session): array
    {
        $keyboard = Keyboard::make()->inline();
        $buttons = [];
        foreach (self::TRANSPLANT_CAPACITIES as $capacity) {
            $buttons[] = $this->btn($capacity.' L', 'flow:cap:'.$capacity);
        }
        foreach (array_chunk($buttons, 4) as $group) {
            $keyboard->row($group);
        }
        $keyboard->row([
            $this->btn('⬅️ Volver', 'flow:back_plants'),
            $this->btn('❌ Cancelar', 'flow:cancel'),
        ]);

        $indoor = Indoor::where('tenant_id', $session['tenant_id'])->find($session['indoor_id']);

        return [
            'text' => "🪴 <b>Trasplante</b> — ".e($indoor->name ?? 'Sin indoor')."\n"
                .'Maceta: <b>'.e($session['transplant_pot'] ?? '')."</b>\n\n¿Nueva capacidad?".$this->weatherNote($indoor, 4),
            'keyboard' => $keyboard,
        ];
    }

    private function stateView(array $session): array
    {
        $indoor = Indoor::where('tenant_id', $session['tenant_id'])->find($session['indoor_id']);
        $keyboard = Keyboard::make()->inline();
        $buttons = [];
        foreach (self::STATE_OPTIONS as $key => $option) {
            $buttons[] = $this->btn($option['label'], 'flow:state:'.$key);
        }
        foreach (array_chunk($buttons, 2) as $group) {
            $keyboard->row($group);
        }
        $keyboard->row([
            $this->btn('⬅️ Volver', 'flow:back_plants'),
            $this->btn('❌ Cancelar', 'flow:cancel'),
        ]);

        return [
            'text' => "🔄 <b>Cambio de estado</b> — ".e($indoor->name ?? 'Sin indoor')."\n"
                .'🌱 '.$this->selectedLabel(count($session['selected_plants'] ?? []))."\n\n¿A qué estado pasan?",
            'keyboard' => $keyboard,
        ];
    }

    private function bajaConfirmView(array $session): array
    {
        $indoor = Indoor::where('tenant_id', $session['tenant_id'])->find($session['indoor_id']);
        $plants = $this->selectedPlants($session);

        $text = "🥀 <b>Baja de planta</b>\n\n";
        $text .= '🏠 <b>Indoor:</b> '.e($indoor->name ?? 'Sin indoor')."\n";
        $text .= '🌱 <b>Plantas ('.$plants->count()."):</b>\n";
        foreach ($plants->take(10) as $plant) {
            $text .= '• '.e($plant->name)."\n";
        }
        if ($plants->count() > 10) {
            $text .= '• … y '.($plants->count() - 10)." más\n";
        }
        $text .= "\nLa planta queda marcada como muerta y sale de las activas.\n¿Confirmás?";

        $keyboard = Keyboard::make()->inline();
        $keyboard->row([
            $this->btn('✅ Confirmar baja', 'flow:confirm'),
            $this->btn('❌ Cancelar', 'flow:cancel'),
        ]);

        return ['text' => $text, 'keyboard' => $keyboard];
    }

    private function stateConfirmView(array $session, array $budget): array
    {
        $indoor = Indoor::where('tenant_id', $session['tenant_id'])->find($session['indoor_id']);
        $plants = $this->selectedPlants($session);

        $text = "🔄 <b>Cambio de estado a Floración</b>\n\n";
        $text .= '🏠 <b>Indoor:</b> '.e($indoor->name ?? 'Sin indoor')."\n";
        $text .= '🌱 <b>Plantas ('.$plants->count()."):</b>\n";
        foreach ($plants->take(10) as $plant) {
            $text .= '• '.e($plant->name)."\n";
        }
        $text .= "\n🌸 <b>En floración:</b> ".$budget['count'].' de '.$budget['limit']." (límite legal del autocultivo)\n\n¿Confirmás el cambio?";

        $keyboard = Keyboard::make()->inline();
        $keyboard->row([
            $this->btn('✅ Confirmar', 'flow:confirm'),
            $this->btn('❌ Cancelar', 'flow:cancel'),
        ]);

        return ['text' => $text, 'keyboard' => $keyboard];
    }

    private function floweringBlockedView(array $budget): array
    {
        $text = "❌ <b>No puedo registrar una novena floración</b>\n\n";
        $text .= 'El autocultivo permite '.(int) $budget['limit'].' plantas en floración (Res. 1780/2025).';
        if ($budget['current'] > 0) {
            $text .= "\n\n🌸 Ya tenés ".$budget['current'].' de '.$budget['limit'].' plantas en floración.';
        }

        $keyboard = Keyboard::make()->inline();
        $keyboard->row([
            $this->btn('🌱 Ver mis plantas', 'plants_page:0'),
            $this->btn('🔄 Cambiar estado', 'flow:states'),
        ]);
        $keyboard->row([$this->btn('❌ Cancelar', 'flow:cancel')]);

        return ['text' => $text, 'keyboard' => $keyboard];
    }

    // ------------------------------------------------------------------
    // Transiciones de pasos
    // ------------------------------------------------------------------

    private function advanceFromSelection($callbackQuery, int $userId, int $tenantId, int $chatId, int $messageId, array $session): void
    {
        $typeId = (int) $session['type_id'];

        if ($typeId === 1) {
            $session['step'] = 'irrigation_amount';
            $this->saveSession($userId, $session);
            $view = $this->irrigationView($session);
            $this->answer($callbackQuery, '💧 Riego');
            $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

            return;
        }

        if ($typeId === 2) {
            $session['step'] = 'pruning';
            $session['pruning_types'] = $session['pruning_types'] ?? [];
            $this->saveSession($userId, $session);
            $view = $this->pruningView($session);
            $this->answer($callbackQuery, '✂️ Poda');
            $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

            return;
        }

        if ($typeId === 3) {
            $session['step'] = 'application_type';
            $this->saveSession($userId, $session);
            $view = $this->applicationView($session);
            $this->answer($callbackQuery, '🧪 Aplicación');
            $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

            return;
        }

        if ($typeId === 4) {
            $session['step'] = 'transplant_pot';
            $this->saveSession($userId, $session);
            $view = $this->potView($session);
            $this->answer($callbackQuery, '🪴 Trasplante');
            $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

            return;
        }

        if ($typeId === 6) {
            $session['step'] = 'confirm';
            $session['confirm_kind'] = 'baja';
            $session['data'] = [];
            $this->saveSession($userId, $session);
            $view = $this->bajaConfirmView($session);
            $this->answer($callbackQuery, '🥀 Baja de planta');
            $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

            return;
        }

        if ($typeId === 7) {
            $session['step'] = 'state_pick';
            $this->saveSession($userId, $session);
            $view = $this->stateView($session);
            $this->answer($callbackQuery, '🔄 Cambio de estado');
            $this->edit($chatId, $messageId, $view['text'], $view['keyboard']);

            return;
        }
    }

    private function potView(array $session): array
    {
        $indoor = Indoor::where('tenant_id', $session['tenant_id'])->find($session['indoor_id']);
        $keyboard = Keyboard::make()->inline();
        $buttons = [];
        foreach (self::TRANSPLANT_POTS as $key => $label) {
            $buttons[] = $this->btn('🪴 '.$label, 'flow:pot:'.$key);
        }
        foreach (array_chunk($buttons, 3) as $group) {
            $keyboard->row($group);
        }
        $keyboard->row([
            $this->btn('⬅️ Volver', 'flow:back_plants'),
            $this->btn('❌ Cancelar', 'flow:cancel'),
        ]);

        return [
            'text' => "🪴 <b>Trasplante</b> — ".e($indoor->name ?? 'Sin indoor')."\n"
                .'🌱 '.$this->selectedLabel(count($session['selected_plants'] ?? []))."\n\n¿Qué tipo de maceta?".$this->weatherNote($indoor, 4),
            'keyboard' => $keyboard,
        ];
    }

    private function handleIrrigationChoice($callbackQuery, int $userId, int $tenantId, int $chatId, int $messageId, array $session, array $parts): void
    {
        $kind = (string) ($parts[2] ?? '');

        if ($kind === 'other') {
            $session['step'] = 'awaiting_irrigation_amount';
            $this->saveSession($userId, $session);
            $this->answer($callbackQuery, '✍️ Otro valor');
            $this->send($chatId, "💧 <b>¿Cuánta agua?</b>\nEscribí la cantidad: «750 ml», «2 L» o «15 min» (para temporizador).\nPara cancelar: /cancelar.", Keyboard::forceReply([
                'selective' => true,
                'input_field_placeholder' => 'Ej: 750 ml o 2 L',
            ]));

            return;
        }

        if ($kind === 'l') {
            $liters = (float) ($parts[3] ?? 0);
            if ($liters <= 0) {
                $this->answer($callbackQuery, '❌ Cantidad no válida', true);

                return;
            }
            $data = ['irrigation' => ['irrigation_type' => 'liters', 'liters' => $liters]];
        } elseif ($kind === 't') {
            $minutes = (int) ($parts[3] ?? 0);
            if ($minutes <= 0) {
                $this->answer($callbackQuery, '❌ Cantidad no válida', true);

                return;
            }
            $data = ['irrigation' => ['irrigation_type' => 'timer', 'timer' => $minutes]];
        } else {
            $this->answer($callbackQuery, '❌ Opción no válida', true);

            return;
        }

        $session['data'] = $data;
        $this->finishFromCallback($callbackQuery, $userId, $tenantId, $chatId, $messageId, $session, '💧 Riego');
    }

    private function askApplicationNote(int $chatId, array $session): void
    {
        $indoor = Indoor::where('tenant_id', $session['tenant_id'])->find($session['indoor_id']);
        $typeLabel = self::APPLICATION_OPTIONS[$session['application_type']] ?? 'Aplicación';
        $text = "🧪 <b>Aplicación — {$typeLabel}</b> — ".e($indoor->name ?? 'Sin indoor')."\n\n"
            ."Escribí el producto o una nota (por ejemplo «BioBizz Bloom» o «lavado con jabón potásico»).\n"
            ."Si no querés agregar nada mandá /skip. Para cancelar: /cancelar.".$this->weatherNote($indoor, 3);

        $this->send($chatId, $text, Keyboard::forceReply([
            'selective' => true,
            'input_field_placeholder' => 'Producto o nota (o /skip)',
        ]));
    }

    // ------------------------------------------------------------------
    // Creación de la acción
    // ------------------------------------------------------------------

    private function finishFromCallback($callbackQuery, int $userId, int $tenantId, int $chatId, int $messageId, array $session, string $answerLabel): void
    {
        $result = $this->createFromSession($userId, $tenantId, $session);
        if (! $result['ok']) {
            $this->answer($callbackQuery, '❌ '.$result['message'], true);
            $this->edit($chatId, $messageId, '❌ '.$result['message']);

            return;
        }

        $this->answer($callbackQuery, '✅ '.$answerLabel);
        $this->edit(
            $chatId,
            $messageId,
            $this->successMessage($result['action'], $result['plants'], $result['indoor'], $session),
            $this->successKeyboard()
        );
    }

    /**
     * Consume la sesión y crea la Action + asocia plantas + dispara efectos del action_class.
     *
     * @return array{ok: bool, message?: string, action?: Action, plants?: \Illuminate\Support\Collection, indoor?: Indoor}
     */
    private function createFromSession(int $userId, int $tenantId, array $session): array
    {
        $typeId = (int) ($session['type_id'] ?? 0);
        $indoor = Indoor::where('tenant_id', $tenantId)->find($session['indoor_id'] ?? 0);
        if (! $indoor) {
            cache()->forget(self::CACHE_PREFIX.$userId);

            return ['ok' => false, 'message' => 'El indoor ya no está disponible. Empezá de nuevo con /registrar.'];
        }

        $plants = $this->selectedPlants($session);
        if ($plants->isEmpty()) {
            cache()->forget(self::CACHE_PREFIX.$userId);

            return ['ok' => false, 'message' => 'No hay plantas seleccionadas. Empezá de nuevo con /registrar.'];
        }

        if ($typeId === 7 && (($session['new_state_key'] ?? null) === 'floracion')) {
            $budget = $this->floweringBudget($tenantId, $plants->pluck('id')->all());
            if (! $budget['ok']) {
                cache()->forget(self::CACHE_PREFIX.$userId);

                return ['ok' => false, 'message' => 'No puedo registrar una novena floración: el autocultivo permite '.self::FLOWERING_LIMIT.' plantas en floración (Res. 1780/2025).'];
            }
        }

        $data = is_array($session['data'] ?? null) ? $session['data'] : [];
        if ($typeId === 1 && empty($data['irrigation'])) {
            cache()->forget(self::CACHE_PREFIX.$userId);

            return ['ok' => false, 'message' => 'Falta la cantidad de riego. Empezá de nuevo con /registrar.'];
        }

        $actionType = ActionType::withoutGlobalScopes()->find($typeId);
        if (! $actionType) {
            cache()->forget(self::CACHE_PREFIX.$userId);

            return ['ok' => false, 'message' => 'El tipo de acción no está configurado.'];
        }

        // Consumir antes de escribir: doble tap / reintento no duplica la acción.
        cache()->forget(self::CACHE_PREFIX.$userId);

        try {
            $action = DB::transaction(function () use ($typeId, $tenantId, $indoor, $data, $plants) {
                $action = Action::withoutGlobalScopes()->create([
                    'action_type_id' => $typeId,
                    'action_date' => now(),
                    'indoor_id' => $indoor->id,
                    'tenant_id' => $tenantId,
                    'data' => $data,
                ]);

                $action->plants()->attach($plants->pluck('id')->all());

                $actionClass = $action->action_type?->action_class;
                if ($actionClass && class_exists($actionClass)) {
                    $instance = new $actionClass;
                    foreach ($plants as $plant) {
                        $instance->trigger($plant, $data);
                    }
                }

                return $action;
            });
        } catch (Throwable $e) {
            cache()->put(self::CACHE_PREFIX.$userId, $session, now()->addHours(24));
            Log::error('Error creando acción desde el bot', [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'message' => 'No pude guardar la acción. Probá de nuevo en un momento.'];
        }

        Log::info('Action created from Telegram guided flow', [
            'action_id' => $action->id,
            'action_type_id' => $typeId,
            'tenant_id' => $tenantId,
            'indoor_id' => $indoor->id,
            'user_id' => $userId,
            'plants_count' => $plants->count(),
        ]);

        return ['ok' => true, 'action' => $action, 'plants' => $plants, 'indoor' => $indoor];
    }

    private function successMessage(Action $action, $plants, Indoor $indoor, array $session): string
    {
        $titles = [
            1 => '💧 <b>Riego registrado</b>',
            2 => '✂️ <b>Poda registrada</b>',
            3 => '🧪 <b>Aplicación registrada</b>',
            4 => '🪴 <b>Trasplante registrado</b>',
            6 => '🥀 <b>Baja de planta registrada</b>',
            7 => '🔄 <b>Cambio de estado registrado</b>',
        ];
        $title = $titles[(int) $action->action_type_id] ?? '✅ <b>Acción registrada</b>';

        $lines = [
            $title,
            '',
            '🏠 <b>Indoor:</b> '.e($indoor->name),
            ActionText::headline($action),
            '',
            '🌱 <b>Plantas ('.$plants->count().'):</b>',
        ];

        foreach ($plants->take(10) as $plant) {
            $lines[] = '• '.e($plant->name);
        }
        if ($plants->count() > 10) {
            $lines[] = '• … y '.($plants->count() - 10).' más';
        }

        $lines[] = '';
        $lines[] = '🕒 <b>Fecha:</b> '.TelegramDate::now();

        return implode("\n", $lines);
    }

    private function successKeyboard(): Keyboard
    {
        $keyboard = Keyboard::make()->inline();
        $keyboard->row([
            $this->btn('➕ Registrar otra', 'flow:type_menu'),
            $this->btn('📋 Ver acciones', 'actions_page:0'),
        ]);
        $keyboard->row([
            $this->btn('🌱 Ver plantas', 'plants_page:0'),
        ]);

        return $keyboard;
    }

    private function cancelKeyboard(): Keyboard
    {
        return Keyboard::make()->inline()->row([$this->btn('❌ Cerrar', 'flow:cancel')]);
    }

    /**
     * Presupuesto legal de floración: plantas que quedarían en floración si se cambian
     * las seleccionadas (contando las que ya están en floración y no se tocan).
     *
     * @param  array<int, int|string>  $selectedPlantIds
     * @return array{ok: bool, count: int, current: int, limit: int}
     */
    public function floweringBudget(int $tenantId, array $selectedPlantIds): array
    {
        $selected = array_values(array_unique(array_map('intval', $selectedPlantIds)));

        $existingFlowering = Plant::whereHas('indoor', fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('state', '!=', 'muerta')
            ->get()
            ->filter(fn (Plant $plant) => PlantState::key($plant->state) === 'floracion')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $current = count(array_diff($existingFlowering, $selected));
        $total = $current + count($selected);

        return [
            'ok' => $total <= self::FLOWERING_LIMIT,
            'count' => $total,
            'current' => $current,
            'limit' => self::FLOWERING_LIMIT,
        ];
    }

    // ------------------------------------------------------------------
    // Helpers de datos / mensajes / teclado
    // ------------------------------------------------------------------

    private function parseAmount(string $text): ?array
    {
        $normalized = mb_strtolower(str_replace(',', '.', trim($text)));

        if (preg_match('/(\d+(?:\.\d+)?)\s*(ml|mililitros?)\b/u', $normalized, $m)) {
            $liters = ((float) $m[1]) / 1000;
        } elseif (preg_match('/(\d+(?:\.\d+)?)\s*(l|litros?|lts?)\b/u', $normalized, $m)) {
            $liters = (float) $m[1];
        } elseif (preg_match('/(\d+)\s*(min|minutos?)\b/u', $normalized, $m)) {
            $minutes = (int) $m[1];

            return ($minutes >= 1 && $minutes <= 1440) ? ['irrigation_type' => 'timer', 'timer' => $minutes] : null;
        } elseif (preg_match('/^(\d+(?:\.\d+)?)$/u', $normalized, $m)) {
            $value = (float) $m[1];
            // Sin unidad: <= 20 se toma como litros; más grande, como ml (ej. "750").
            $liters = $value <= 20 ? $value : $value / 1000;
        } else {
            return null;
        }

        if ($liters <= 0 || $liters > 1000) {
            return null;
        }

        return ['irrigation_type' => 'liters', 'liters' => round($liters, 3)];
    }

    private function freshSession(int $tenantId): array
    {
        return [
            'tenant_id' => $tenantId,
            'step' => 'select_type',
            'type_id' => null,
            'indoor_id' => null,
            'selected_plants' => [],
            'page' => 0,
        ];
    }

    private function getSession(int $userId, int $tenantId): ?array
    {
        $session = cache()->get(self::CACHE_PREFIX.$userId);

        if (! is_array($session) || (int) ($session['tenant_id'] ?? 0) !== $tenantId) {
            return null;
        }

        return $session;
    }

    private function saveSession(int $userId, array $session): void
    {
        cache()->put(self::CACHE_PREFIX.$userId, $session, now()->addHours(24));
    }

    /** @return \Illuminate\Support\Collection<int, Plant> */
    private function indoorPlants(int $tenantId, int $indoorId)
    {
        return Plant::where('indoor_id', $indoorId)
            ->whereHas('indoor', fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('state', '!=', 'muerta')
            ->orderBy('name')
            ->get();
    }

    private function findIndoorPlant(int $tenantId, int $indoorId, int $plantId): ?Plant
    {
        return Plant::where('id', $plantId)
            ->where('indoor_id', $indoorId)
            ->whereHas('indoor', fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('state', '!=', 'muerta')
            ->first();
    }

    /** @return \Illuminate\Support\Collection<int, Plant> */
    private function selectedPlants(array $session)
    {
        $ids = array_values(array_map('intval', $session['selected_plants'] ?? []));

        if ($ids === []) {
            return collect();
        }

        return Plant::whereIn('id', $ids)
            ->where('indoor_id', $session['indoor_id'] ?? 0)
            ->whereHas('indoor', fn ($q) => $q->where('tenant_id', $session['tenant_id'] ?? 0))
            ->where('state', '!=', 'muerta')
            ->orderBy('name')
            ->get();
    }

    private function selectedLabel(int $count): string
    {
        return $count === 1 ? '1 planta seleccionada' : $count.' plantas seleccionadas';
    }

    /**
     * Línea de clima + consejo para el paso que se está mostrando (sólo si el lugar
     * tiene código postal y hay datos). Vacío si no aplica.
     */
    private function weatherNote(?Indoor $indoor, int $typeId): string
    {
        if ($indoor === null || empty($indoor->postal_code)) {
            return '';
        }

        $clima = app(WeatherService::class)->forPostalCode($indoor->postal_code);
        if ($clima === null) {
            return '';
        }

        $lineas = WeatherText::actionAdvice($clima, $typeId);
        if ($lineas === []) {
            return '';
        }

        return "\n\n".implode("\n", array_map(fn (string $linea): string => e($linea), $lineas));
    }

    private function btn(string $text, string $callbackData)
    {
        return Keyboard::inlineButton([
            'text' => ActionText::limit($text, 40),
            'callback_data' => $callbackData,
        ]);
    }

    private function answer($callbackQuery, string $text, bool $alert = false): void
    {
        Telegram::answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => $text,
            'show_alert' => $alert,
        ]);
    }

    private function edit(int $chatId, int $messageId, string $text, ?Keyboard $keyboard = null): void
    {
        $params = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => 'HTML',
        ];
        if ($keyboard !== null) {
            $params['reply_markup'] = $keyboard;
        }

        Telegram::editMessageText($params);
    }

    private function send(int $chatId, string $text, Keyboard|null $keyboard = null): void
    {
        $params = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
        ];
        if ($keyboard !== null) {
            $params['reply_markup'] = $keyboard;
        }

        Telegram::sendMessage($params);
    }
}
