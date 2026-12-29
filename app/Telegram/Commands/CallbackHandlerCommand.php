<?php

namespace App\Telegram\Commands;

use App\Models\Indoor;
use App\Models\Plant;
use App\Models\Tenant;
use App\Models\Action;
use App\Models\ActionType;
use App\Services\TelegramActionFlowService;
use App\Services\TelegramObservationService;
use App\Jobs\SendDelayedProductNotification;
use App\Support\ActionText;
use App\Support\TelegramDate;
use App\Telegram\Presenters\ActionsListPresenter;
use App\Telegram\Presenters\IndoorDetailsPresenter;
use App\Telegram\Presenters\PlantsListPresenter;
use App\Support\PlantState;
use Telegram\Bot\Commands\Command;
use Telegram\Bot\Keyboard\Keyboard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\TelegramLogger;
use App\Telegram\Commands\ChecksTelegramExpiration;
use Telegram\Bot\Laravel\Facades\Telegram;

class CallbackHandlerCommand extends Command
{
    use ChecksTelegramExpiration;

    protected string $name = 'callback';
    protected string $description = 'Maneja callback queries del teclado inline';

    public function handle()
    {
        try {
            $update = $this->getUpdate();
            
            if ($update->has('callback_query')) {
                $callbackQuery = $update->callback_query;
                $data = $callbackQuery->data;
                $message = $callbackQuery->message;
                $chatId = $message->chat->id;
                $messageId = $message->message_id;
                $telegramUserId = $callbackQuery->from->id;

                Log::debug('Callback received', [
                    'callback_data' => $data,
                    'chat_id' => $chatId,
                    'message_id' => $messageId,
                    'user_id' => $telegramUserId
                ]);
                
                TelegramLogger::activity('callback_received', [
                    'callback_data' => $data,
                    'chat_id' => $chatId,
                    'message_id' => $messageId,
                    'user_id' => $telegramUserId,
                    'username' => $callbackQuery->from->username ?? ''
                ]);

                // Botones de onboarding: funcionan ANTES de tener una asociación activa.
                if (str_starts_with((string) $data, 'onboarding:')) {
                    $this->handleOnboardingCallback($callbackQuery, (string) $data);

                    return;
                }

                // Check authentication first
                $existingAssociation = $this->checkTelegramAssociation($telegramUserId);
                if (!$existingAssociation) {
                    return;
                }

                switch (true) {
                    case strpos($data, 'select_indoor:') === 0:
                        $this->handleIndoorSelection($callbackQuery, $data, $existingAssociation);
                        break;
                    
                    case strpos($data, 'select_plants:') === 0:
                        $this->handlePlantSelection($callbackQuery, $data, $existingAssociation);
                        break;
                    
                    case strpos($data, 'plant_page:') === 0:
                        $this->handlePlantPageNavigation($callbackQuery, $data, $existingAssociation);
                        break;
                    
                    case strpos($data, 'plants_page:') === 0:
                        $this->handlePlantsPageNavigation($callbackQuery, $data, $existingAssociation);
                        break;

                    case strpos($data, 'plants_indoor:') === 0:
                        $this->handlePlantsIndoor($callbackQuery, $data, $existingAssociation);
                        break;

                    case strpos($data, 'plants_state:') === 0:
                        $this->handlePlantsState($callbackQuery, $data, $existingAssociation);
                        break;

                    case strpos($data, 'plants_filter:') === 0:
                        $this->handlePlantsFilterMenu($callbackQuery, $data, $existingAssociation);
                        break;

                    case strpos($data, 'actions_page:') === 0:
                        $this->handleActionsPage($callbackQuery, $data, $existingAssociation);
                        break;

                    case strpos($data, 'actions_indoor:') === 0:
                        $this->handleActionsIndoor($callbackQuery, $data, $existingAssociation);
                        break;

                    case strpos($data, 'actions_type:') === 0:
                        $this->handleActionsType($callbackQuery, $data, $existingAssociation);
                        break;

                    case strpos($data, 'actions_filter:') === 0:
                        $this->handleActionsFilterMenu($callbackQuery, $data, $existingAssociation);
                        break;

                    case $data === 'indoor_list':
                        $this->handleIndoorList($callbackQuery, $existingAssociation);
                        break;

                    case strpos($data, 'indoor_detail:') === 0:
                        $this->handleIndoorDetail($callbackQuery, $data, $existingAssociation);
                        break;

                    case strpos($data, 'toggle_plant:') === 0:
                        $this->handleTogglePlant($callbackQuery, $data, $existingAssociation);
                        break;

                    case strpos($data, 'confirm_observation:') === 0:
                        $this->handleObservationConfirmation($callbackQuery, $data, $existingAssociation);
                        break;

                    case $data === 'confirm_observation_skip':
                        $this->handleObservationSkip($callbackQuery, $existingAssociation);
                        break;

                    case strpos($data, 'climate_tag:') === 0:
                        $this->handleClimateTag($callbackQuery, $data, $existingAssociation);
                        break;

                    case $data === 'cancel_observation':
                        $this->handleCancelObservation($callbackQuery);
                        break;
                    
                    case strpos($data, 'repeat_irrigation:') === 0:
                        $this->handleRepeatIrrigation($callbackQuery, $data, $existingAssociation);
                        break;

                    case strpos($data, 'flow:') === 0:
                        app(TelegramActionFlowService::class)->handleCallback(
                            $callbackQuery,
                            (string) $data,
                            (int) $existingAssociation->tenant_id
                        );
                        break;

                    case strpos($data, 'reminder:') === 0:
                        $this->handleReminderCallback($callbackQuery, (string) $data, $existingAssociation);
                        break;
                    
                    case $data === 'cancel_photo':
                        $this->handleCancelPhoto($callbackQuery);
                        break;
                    
                    case $data === 'cancel_repeat_irrigation':
                        $this->handleCancelRepeatIrrigation($callbackQuery);
                        break;
                    
                    default:
                        $this->telegram->answerCallbackQuery([
                            'callback_query_id' => $callbackQuery->id,
                            'text' => '❌ Acción no reconocida'
                        ]);
                        break;
                }
            }

        } catch (\Exception $e) {
            Log::error('CallbackHandlerCommand error', [
                'error' => $e->getMessage(),
                'exception' => $e
            ]);
            
            if (isset($callbackQuery)) {
                $this->telegram->answerCallbackQuery([
                    'callback_query_id' => $callbackQuery->id,
                    'text' => '❌ Error procesando la acción'
                ]);
            }
        }
    }

    protected function handleIndoorSelection($callbackQuery, $data, $association)
    {
        $parts = explode(':', $data);
        $indoorId = end($parts);
        
        // Obtener plantas no muertas del indoor — SIEMPRE del tenant de la asociación.
        // Antes no se cruzaba el tenant: `select_indoor:<id ajeno>` listaba las plantas de otro grupo
        // y dejaba observarlas.
        $plants = Plant::where('indoor_id', $indoorId)
            ->whereHas('indoor', fn ($query) => $query->where('tenant_id', $association->tenant_id))
            ->where('state', '!=', 'muerta')
            ->orderBy('name')
            ->get();

        $indoor = Indoor::where('tenant_id', $association->tenant_id)->find($indoorId);

        if (! $indoor) {
            Log::warning('Callback select_indoor sobre un indoor de otro tenant', [
                'indoor_id' => $indoorId,
                'tenant_id' => $association->tenant_id,
                'user_id' => $callbackQuery->from->id,
            ]);

            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ No se encontró el indoor',
                'show_alert' => true,
            ]);

            return;
        }
        
        // Recuperar información de la foto usando el message_id del callback
        // El mensaje original de la foto debería ser el mensaje al que responde este callback
        $originalMessageId = $callbackQuery->message->reply_to_message->message_id ?? null;
        
        if (!$originalMessageId) {
            Log::warning('No reply_to_message found in callback', [
                'callback_message_id' => $callbackQuery->message->message_id,
                'user_id' => $callbackQuery->from->id
            ]);
            Telegram::answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ No se pudo encontrar la foto original. Por favor, envía la foto nuevamente.',
                'show_alert' => true
            ]);
            return;
        }
        
        $photoCacheKey = 'telegram_photo_' . $callbackQuery->from->id . '_' . $originalMessageId;
        $photoInfo = cache()->get($photoCacheKey);
        
        if (!$photoInfo) {
            Log::warning('Photo info not found in cache', [
                'cache_key' => $photoCacheKey,
                'user_id' => $callbackQuery->from->id,
                'original_message_id' => $originalMessageId
            ]);
            Telegram::answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ La información de la foto ha expirado. Por favor, envía la foto nuevamente.',
                'show_alert' => true
            ]);
            return;
        }
        
        // Si es un álbum, obtener todas las fotos del álbum
        if (!empty($photoInfo['is_album']) && !empty($photoInfo['album_photos_key'])) {
            $albumPhotos = cache()->get($photoInfo['album_photos_key'], []);
            Log::debug('Álbum completo obtenido para procesamiento', [
                'media_group_id' => $photoInfo['media_group_id'],
                'total_photos_in_album' => count($albumPhotos),
                'photo_ids' => array_map(function($p) { return $p['file_id']; }, $albumPhotos)
            ]);
            
            // Reemplazar la foto individual con información del álbum completo
            $photoInfo['album_photos'] = $albumPhotos;
            $photoInfo['total_album_photos'] = count($albumPhotos);
        }

        // Guardar información para el siguiente paso
        $stateKey = TelegramObservationService::CACHE_PREFIX.$callbackQuery->from->id;
        $previousState = cache()->get($stateKey);
        $selectedPlants = is_array($previousState) && ($previousState['indoor_id'] ?? null) == $indoorId
            ? array_values(array_map('intval', $previousState['selected_plants'] ?? []))
            : [];

        $nextStepData = [
            'indoor_id' => $indoorId,
            'tenant_id' => $association->tenant_id,
            'photo_info' => $photoInfo,
            'plants_count' => $plants->count(),
            'selected_plants' => $selectedPlants,
            'page' => 0,
            'step' => 'select_plants',
        ];
        cache()->put($stateKey, $nextStepData, now()->addHours(24));

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '✅ Indoor seleccionado'
        ]);

        $view = $this->buildPlantSelectionView($indoor, $plants, 0, $selectedPlants);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $view['text'],
            'reply_markup' => $view['keyboard'],
            'parse_mode' => 'HTML'
        ]);

        Log::info('Indoor selected for observation', [
            'indoor_id' => $indoorId,
            'indoor_name' => $indoor->name,
            'user_id' => $callbackQuery->from->id,
            'active_plants' => $plants->count(),
            'photo_info' => $photoInfo
        ]);
    }

    protected function handleObservationConfirmation($callbackQuery, $data, $association)
    {
        $parts = explode(':', $data);
        $indoorId = $parts[1];
        $description = urldecode($parts[2] ?? '');

        // El indoor sale del callback_data (lo elige el usuario), así que hay que cruzarlo contra el
        // tenant de la asociación: sin esto, `confirm_observation:<indoor ajeno>` creaba una acción
        // dentro de un indoor de otro grupo.
        $indoor = Indoor::where('tenant_id', $association->tenant_id)->find($indoorId);

        if (! $indoor) {
            Log::warning('Callback confirm_observation sobre un indoor de otro tenant', [
                'indoor_id' => $indoorId,
                'tenant_id' => $association->tenant_id,
                'user_id' => $callbackQuery->from->id,
            ]);

            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ No se encontró el indoor',
                'show_alert' => true,
            ]);

            return;
        }

        // Crear la acción desde el estado en cache (compartido con el flujo de texto libre y el
        // botón «Guardar sin descripción»).
        $service = app(\App\Services\TelegramObservationService::class);
        $result = $service->createFromCache((int) $callbackQuery->from->id, (int) $association->tenant_id, $description);

        if (! $result['ok']) {
            Log::error('Observation data not found in cache', [
                'user_id' => $callbackQuery->from->id,
                'error' => $result['error'] ?? 'desconocido',
            ]);

            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ Error: No se encontró la información de la observación',
                'show_alert' => true,
            ]);

            return;
        }

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '✅ Observación creada'
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $service->successMessage($result, $description),
            'parse_mode' => 'HTML'
        ]);
    }

    protected function handleClimateTag($callbackQuery, $data, $association)
    {
        $tag = trim(explode(':', (string) $data, 2)[1] ?? '');

        if (! array_key_exists($tag, Indoor::CLIMATE_TAGS)) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '⚠️ Etiqueta desconocida',
                'show_alert' => true,
            ]);

            return;
        }

        $service = app(\App\Services\TelegramObservationService::class);
        $result = $service->createFromCache((int) $callbackQuery->from->id, (int) $association->tenant_id, $tag);

        if (! $result['ok']) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '⚠️ La observación ya no está disponible. Mandá la foto nuevamente.',
                'show_alert' => true,
            ]);

            return;
        }

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '✅ Registrado: '.$tag,
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $service->successMessage($result, $tag),
            'parse_mode' => 'HTML',
        ]);
    }

    protected function handleObservationSkip($callbackQuery, $association)
    {
        $service = app(\App\Services\TelegramObservationService::class);
        $result = $service->createFromCache((int) $callbackQuery->from->id, (int) $association->tenant_id, '');

        if (! $result['ok']) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '⚠️ La observación ya no está disponible. Mandá la foto nuevamente.',
                'show_alert' => true
            ]);

            return;
        }

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '✅ Observación creada'
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $service->successMessage($result, ''),
            'parse_mode' => 'HTML'
        ]);
    }

    protected function handleCancelObservation($callbackQuery)
    {
        cache()->forget('observation_step_' . $callbackQuery->from->id);

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '❌ Observación cancelada'
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => '❌ Observación cancelada. No se guardó ninguna acción.',
            'parse_mode' => 'HTML'
        ]);

        Log::info('Observation cancelled', [
            'user_id' => $callbackQuery->from->id,
            'message_id' => $callbackQuery->message->message_id
        ]);
    }

    protected function handleCancelPhoto($callbackQuery)
    {
        // Limpiar cache de foto
        $photoCacheKey = 'telegram_photo_' . $callbackQuery->from->id . '_' . ($callbackQuery->message->reply_to_message->message_id ?? 'unknown');
        cache()->forget($photoCacheKey);
        cache()->forget('observation_step_' . $callbackQuery->from->id);

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '❌ Operación cancelada'
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => '❌ Operación cancelada. La foto no fue asociada a ningún indoor.',
            'parse_mode' => 'HTML'
        ]);

        Log::info('Photo association cancelled', [
            'user_id' => $callbackQuery->from->id,
            'message_id' => $callbackQuery->message->message_id
        ]);
    }

    protected function handlePlantSelection($callbackQuery, $data, $association)
    {
        $parts = explode(':', $data);
        $plantSelection = $parts[1] ?? '';

        $stateKey = TelegramObservationService::CACHE_PREFIX.$callbackQuery->from->id;
        $observationData = cache()->get($stateKey);

        // La planta individual se valida primero contra el tenant (aunque no haya estado en cache):
        // así el mensaje de error sigue siendo "No se encontró la planta" y no filtra datos ajenos.
        if (! in_array($plantSelection, ['all', 'done'], true)) {
            $plant = Plant::whereHas('indoor', fn ($query) => $query->where('tenant_id', $association->tenant_id))
                ->find($plantSelection);

            if (! $plant) {
                Log::warning('Callback select_plants sobre una planta de otro tenant', [
                    'plant_id' => $plantSelection,
                    'tenant_id' => $association->tenant_id,
                    'user_id' => $callbackQuery->from->id,
                ]);

                $this->telegram->answerCallbackQuery([
                    'callback_query_id' => $callbackQuery->id,
                    'text' => '❌ No se encontró la planta',
                    'show_alert' => true,
                ]);

                return;
            }
        }

        if (! is_array($observationData) || ($observationData['step'] ?? null) !== 'select_plants' || empty($observationData['indoor_id'])) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '⚠️ La observación ya no está disponible. Mandá la foto nuevamente.',
                'show_alert' => true,
            ]);

            return;
        }

        $indoorId = $observationData['indoor_id'];
        $selectedPlantIds = [];
        $plantName = 'Todas las plantas';

        if ($plantSelection === 'all') {
            $plants = Plant::where('indoor_id', $indoorId)
                ->whereHas('indoor', fn ($query) => $query->where('tenant_id', $association->tenant_id))
                ->where('state', '!=', 'muerta')
                ->orderBy('name')
                ->get();

            $selectedPlantIds = $plants->pluck('id')->map(fn ($id) => (int) $id)->all();
            $plantName = 'Todas las plantas ('.count($selectedPlantIds).')';
        } elseif ($plantSelection === 'done') {
            $selectedPlantIds = array_values(array_map('intval', $observationData['selected_plants'] ?? []));

            if ($selectedPlantIds === []) {
                $this->telegram->answerCallbackQuery([
                    'callback_query_id' => $callbackQuery->id,
                    'text' => 'Elegí al menos una planta (o «Todas las plantas»)',
                    'show_alert' => true,
                ]);

                return;
            }

            $plants = Plant::whereIn('id', $selectedPlantIds)
                ->where('indoor_id', $indoorId)
                ->whereHas('indoor', fn ($query) => $query->where('tenant_id', $association->tenant_id))
                ->where('state', '!=', 'muerta')
                ->orderBy('name')
                ->get();

            $selectedPlantIds = $plants->pluck('id')->map(fn ($id) => (int) $id)->all();

            if ($selectedPlantIds === []) {
                $this->telegram->answerCallbackQuery([
                    'callback_query_id' => $callbackQuery->id,
                    'text' => '❌ Las plantas seleccionadas ya no están disponibles',
                    'show_alert' => true,
                ]);

                return;
            }

            $plantName = count($selectedPlantIds) === 1
                ? htmlspecialchars($plants->first()->name, ENT_QUOTES, 'UTF-8')
                : count($selectedPlantIds).' plantas seleccionadas';
        } else {
            $plant = Plant::whereHas('indoor', fn ($query) => $query->where('tenant_id', $association->tenant_id))
                ->find($plantSelection);

            if (! $plant || $plant->indoor_id != $indoorId) {
                $this->telegram->answerCallbackQuery([
                    'callback_query_id' => $callbackQuery->id,
                    'text' => '❌ No se encontró la planta',
                    'show_alert' => true,
                ]);

                return;
            }

            $plantName = htmlspecialchars($plant->name, ENT_QUOTES, 'UTF-8');
            $selectedPlantIds = [(int) $plant->id];
        }

        $observationData['selected_plants'] = $selectedPlantIds;
        $observationData['step'] = 'ask_description';
        cache()->put($stateKey, $observationData, now()->addHours(24));

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '✅ Plantas seleccionadas'
        ]);

        $this->sendAskDescriptionPrompt($callbackQuery, $plantName, $association);

        Log::info('Plants selected for observation', [
            'user_id' => $callbackQuery->from->id,
            'plant_selection' => $plantSelection,
            'plant_name' => $plantName,
            'selected_plant_ids' => $selectedPlantIds,
            'indoor_id' => $indoorId
        ]);
    }

    protected function handleTogglePlant($callbackQuery, $data, $association)
    {
        $plantId = (int) (explode(':', $data)[1] ?? 0);
        $stateKey = TelegramObservationService::CACHE_PREFIX.$callbackQuery->from->id;
        $state = cache()->get($stateKey);

        if (! is_array($state) || ($state['step'] ?? null) !== 'select_plants' || empty($state['indoor_id'])) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '⚠️ La selección ya no está disponible. Mandá la foto nuevamente.',
                'show_alert' => true,
            ]);

            return;
        }

        $plant = Plant::where('id', $plantId)
            ->where('indoor_id', $state['indoor_id'])
            ->whereHas('indoor', fn ($query) => $query->where('tenant_id', $association->tenant_id))
            ->where('state', '!=', 'muerta')
            ->first();

        if (! $plant) {
            Log::warning('Callback toggle_plant sobre una planta inválida o de otro tenant', [
                'plant_id' => $plantId,
                'tenant_id' => $association->tenant_id,
                'user_id' => $callbackQuery->from->id,
            ]);

            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ No se encontró la planta',
                'show_alert' => true,
            ]);

            return;
        }

        $selected = array_values(array_map('intval', $state['selected_plants'] ?? []));
        $marked = ! in_array($plantId, $selected, true);

        if ($marked) {
            $selected[] = $plantId;
        } else {
            $selected = array_values(array_diff($selected, [$plantId]));
        }

        $selected = array_values(array_unique($selected));
        $page = (int) ($state['page'] ?? 0);

        $state['selected_plants'] = $selected;
        $state['page'] = $page;
        cache()->put($stateKey, $state, now()->addHours(24));

        $indoor = Indoor::where('tenant_id', $association->tenant_id)->find($state['indoor_id']);

        if (! $indoor) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ No se encontró el indoor',
                'show_alert' => true,
            ]);

            return;
        }

        $plants = Plant::where('indoor_id', $indoor->id)
            ->whereHas('indoor', fn ($query) => $query->where('tenant_id', $association->tenant_id))
            ->where('state', '!=', 'muerta')
            ->orderBy('name')
            ->get();

        $view = $this->buildPlantSelectionView($indoor, $plants, $page, $selected);

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => ($marked ? '✅ ' : '☐ ').$plant->name.($marked ? ' marcada' : ' desmarcada'),
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $view['text'],
            'reply_markup' => $view['keyboard'],
            'parse_mode' => 'HTML'
        ]);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \App\Models\Plant>  $plants
     * @param  array<int, int>  $selectedIds
     * @return array{text: string, keyboard: Keyboard, page: int, pages: int}
     */
    private function buildPlantSelectionView(Indoor $indoor, $plants, int $page, array $selectedIds): array
    {
        $pageSize = 8;
        $pages = (int) max(1, ceil($plants->count() / $pageSize));
        $page = max(0, min($page, $pages - 1));
        $pagePlants = $plants->slice($page * $pageSize, $pageSize)->values();

        $keyboard = Keyboard::make()->inline();
        $buttons = [];

        foreach ($pagePlants as $plant) {
            $checked = in_array((int) $plant->id, $selectedIds, true);
            $buttons[] = Keyboard::inlineButton([
                'text' => ($checked ? '✅ ' : '☐ ').htmlspecialchars($plant->name, ENT_QUOTES, 'UTF-8'),
                'callback_data' => 'toggle_plant:'.$plant->id,
            ]);
        }

        foreach (array_chunk($buttons, 2) as $group) {
            $keyboard->row($group);
        }

        $keyboard->row([
            Keyboard::inlineButton([
                'text' => '🌿 Todas las plantas',
                'callback_data' => 'select_plants:all',
            ]),
        ]);

        $keyboard->row([
            Keyboard::inlineButton([
                'text' => '✅ Listo ('.count($selectedIds).')',
                'callback_data' => 'select_plants:done',
            ]),
            Keyboard::inlineButton([
                'text' => '❌ Cancelar',
                'callback_data' => 'cancel_observation',
            ]),
        ]);

        if ($pages > 1) {
            $navButtons = [];
            if ($page > 0) {
                $navButtons[] = Keyboard::inlineButton([
                    'text' => '⬅️ Anterior',
                    'callback_data' => 'plant_page:'.($page - 1),
                ]);
            }
            if ($page < $pages - 1) {
                $navButtons[] = Keyboard::inlineButton([
                    'text' => 'Siguiente ➡️',
                    'callback_data' => 'plant_page:'.($page + 1),
                ]);
            }
            if ($navButtons !== []) {
                $keyboard->row($navButtons);
            }
        }

        $text = '🏠 <b>Indoor seleccionado:</b> '.e($indoor->name)."\n";
        $text .= '🌱 <b>Plantas activas:</b> '.$plants->count()."\n";
        if ($pages > 1) {
            $text .= '📄 <b>Página '.($page + 1).'/'.$pages."</b>\n";
        }
        $text .= "\n📋 <b>Seleccioná una o más plantas para esta observación:</b>\n";
        $text .= 'Tocá las plantas para marcarlas (✅) y después «Listo». También podés elegir «Todas las plantas».';

        return ['text' => $text, 'keyboard' => $keyboard, 'page' => $page, 'pages' => $pages];
    }

    private function sendAskDescriptionPrompt($callbackQuery, string $plantName, $association = null): void
    {
        $messageText = "🌿 <b>Plantas seleccionadas:</b> ".$plantName."\n\n";
        $messageText .= "📝 <b>¿Le agregás una descripción?</b>\n";
        $messageText .= "Escribí el texto en el chat o tocá «Guardar sin descripción».\n";
        $messageText .= "Para descartar, enviá /cancelar.";

        $keyboard = Keyboard::make()->inline();

        // En un espacio al aire libre, el clima es parte de la observación: se ofrece como botones
        // (un toque) además del texto libre, así queda registrado sin que el cultivador lo escriba.
        $stateKey = TelegramObservationService::CACHE_PREFIX.$callbackQuery->from->id;
        $state = cache()->get($stateKey);
        $indoor = (is_array($state) && ! empty($state['indoor_id']) && $association !== null)
            ? Indoor::where('tenant_id', $association->tenant_id)->find($state['indoor_id'])
            : null;

        if ($indoor !== null && $indoor->isOutdoor()) {
            $messageText .= "\n\n🌦️ Si pasó algo con el clima, tocá una etiqueta:";

            $buttons = [];
            foreach (Indoor::CLIMATE_TAGS as $tag => $emoji) {
                $buttons[] = Keyboard::inlineButton([
                    'text' => $emoji.' '.$tag,
                    'callback_data' => 'climate_tag:'.$tag,
                ]);
            }

            foreach (array_chunk($buttons, 2) as $row) {
                $keyboard->row($row);
            }
        }

        $keyboard->row([
            Keyboard::inlineButton([
                'text' => '✅ Guardar sin descripción',
                'callback_data' => 'confirm_observation_skip',
            ]),
            Keyboard::inlineButton([
                'text' => '❌ Cancelar',
                'callback_data' => 'cancel_observation',
            ]),
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $messageText,
            'reply_markup' => $keyboard,
            'parse_mode' => 'HTML'
        ]);
    }

    protected function handlePlantPageNavigation($callbackQuery, $data, $association)
    {
        $parts = explode(':', $data);
        $requestedPage = (int) end($parts);

        $stateKey = TelegramObservationService::CACHE_PREFIX.$callbackQuery->from->id;
        $state = cache()->get($stateKey);

        if (! is_array($state) || ($state['step'] ?? null) !== 'select_plants' || empty($state['indoor_id'])) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '⚠️ La selección ya no está disponible. Mandá la foto nuevamente.',
                'show_alert' => true,
            ]);

            return;
        }

        $indoor = Indoor::where('tenant_id', $association->tenant_id)->find($state['indoor_id']);

        if (! $indoor) {
            Log::error('Could not determine indoor_id for plant page navigation', [
                'user_id' => $callbackQuery->from->id,
                'callback_data' => $data,
                'indoor_id' => $state['indoor_id'],
            ]);

            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ No se encontró el indoor',
                'show_alert' => true,
            ]);

            return;
        }

        $plants = Plant::where('indoor_id', $indoor->id)
            ->whereHas('indoor', fn ($query) => $query->where('tenant_id', $association->tenant_id))
            ->where('state', '!=', 'muerta')
            ->orderBy('name')
            ->get();

        $selected = array_values(array_map('intval', $state['selected_plants'] ?? []));
        $view = $this->buildPlantSelectionView($indoor, $plants, $requestedPage, $selected);

        $state['page'] = $view['page'];
        cache()->put($stateKey, $state, now()->addHours(24));

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '🔃 Cambiando página...'
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $view['text'],
            'reply_markup' => $view['keyboard'],
            'parse_mode' => 'HTML'
        ]);

        Log::info('Plant page navigation completed', [
            'user_id' => $callbackQuery->from->id,
            'callback_data' => $data,
            'requested_page' => $view['page'],
            'total_pages' => $view['pages'],
            'indoor_id' => $indoor->id,
        ]);
    }

    protected function extractIndoorIdFromMessage($messageText, $association)
    {
        // Buscar el indoor_id en el texto del mensaje
        // El formato esperado es: "🏠 *Indoor seleccionado:* Nombre del Indoor"
        // Podemos buscar el nombre del indoor y luego obtener su ID
        
        if (preg_match('/🏠 \*Indoor seleccionado:\* (.+?)(?:\n|$)/', $messageText, $matches)) {
            $indoorName = trim($matches[1]);
            
            // Buscar el indoor por nombre — SÓLO entre los del tenant de la asociación: dos grupos
            // pueden tener un indoor con el mismo nombre y no hay que resolver al ajeno.
            $indoor = Indoor::where('tenant_id', $association->tenant_id)
                ->where('name', $indoorName)
                ->first();
            
            if ($indoor) {
                return $indoor->id;
            }
        }
        
        // También intentar buscar por ID si está almacenado en cache
        // Esta función es un helper, la lógica principal está en handlePlantPageNavigation
        return null; // Devolver null para que se use el cache como fallback
    }

    protected function getPhotoFileId($telegramUserId)
    {
        // Implementar lógica para obtener el file_id de la foto almacenada
        // Esto debería recuperarse del cache basado en el usuario
        $photoCacheKey = 'telegram_photo_' . $telegramUserId . '_*';
        // Buscar todas las keys que coincidan y obtener la más reciente
        // Por simplicidad, asumimos que hay una única foto en cache para el usuario
        $keys = cache()->getStore()->getPrefix() . 'telegram_photo_' . $telegramUserId . '_*';
        // Esta es una implementación simplificada
        return 'file_id_placeholder';
    }

    protected function handlePlantsPageNavigation($callbackQuery, $data, $association)
    {
        $page = (int) (explode(':', $data)[1] ?? 0);
        $this->renderPlantsCallback($callbackQuery, $association, $page, null, null, '🔃 Cambiando página...');
    }

    protected function handlePlantsIndoor($callbackQuery, $data, $association)
    {
        $parts = explode(':', $data);
        $indoorId = (int) ($parts[1] ?? 0);
        $page = (int) ($parts[2] ?? 0);

        $indoor = Indoor::where('tenant_id', $association->tenant_id)->find($indoorId);
        if (! $indoor) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ No se encontró el indoor',
                'show_alert' => true,
            ]);

            return;
        }

        $this->renderPlantsCallback($callbackQuery, $association, $page, $indoorId, null, '🏠 Filtrando por indoor...');
    }

    protected function handlePlantsState($callbackQuery, $data, $association)
    {
        $parts = explode(':', $data);
        $stateKey = (string) ($parts[1] ?? '');
        $page = (int) ($parts[2] ?? 0);

        if (! array_key_exists($stateKey, PlantState::filterable())) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ Estado no válido',
                'show_alert' => true,
            ]);

            return;
        }

        $this->renderPlantsCallback($callbackQuery, $association, $page, null, $stateKey, '🌸 Filtrando por estado...');
    }

    protected function handlePlantsFilterMenu($callbackQuery, $data, $association)
    {
        $kind = (string) (explode(':', $data)[1] ?? '');
        $tenant = Tenant::find($association->tenant_id);
        $presenter = app(PlantsListPresenter::class);

        $rendered = match ($kind) {
            'indoor' => $tenant ? $presenter->renderIndoorMenu($tenant) : null,
            'state' => $tenant ? $presenter->renderStateMenu($tenant) : null,
            default => null,
        };

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => $kind === 'state' ? '🌸 Filtrar por estado' : '🏠 Filtrar por indoor',
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $rendered['text'] ?? "🌱 No hay plantas para filtrar.\nPodés agregarlas desde el panel web.",
            'parse_mode' => 'HTML',
        ] + ($rendered ? ['reply_markup' => $rendered['keyboard']] : []));
    }

    private function renderPlantsCallback($callbackQuery, $association, int $page, ?int $indoorId, ?string $stateKey, string $answer): void
    {
        $tenant = Tenant::find($association->tenant_id);
        $rendered = $tenant
            ? app(PlantsListPresenter::class)->render($tenant, $page, $indoorId, $stateKey)
            : null;

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => $answer,
        ]);

        if ($rendered === null) {
            $this->telegram->editMessageText([
                'chat_id' => $callbackQuery->message->chat->id,
                'message_id' => $callbackQuery->message->message_id,
                'text' => "🌱 Todavía no tenés plantas cargadas.\nPodés agregarlas desde el panel web para empezar a registrar acciones.",
                'parse_mode' => 'HTML',
            ]);

            return;
        }

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $rendered['text'],
            'reply_markup' => $rendered['keyboard'],
            'parse_mode' => 'HTML',
        ]);
    }

    protected function handleActionsPage($callbackQuery, $data, $association)
    {
        $page = (int) (explode(':', $data)[1] ?? 0);
        $this->renderActionsCallback($callbackQuery, $association, $page, null, null, '📋 Últimas acciones');
    }

    protected function handleActionsIndoor($callbackQuery, $data, $association)
    {
        $parts = explode(':', $data);
        $indoorId = (int) ($parts[1] ?? 0);
        $page = (int) ($parts[2] ?? 0);

        $indoor = Indoor::where('tenant_id', $association->tenant_id)->find($indoorId);
        if (! $indoor) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ No se encontró el indoor',
                'show_alert' => true,
            ]);

            return;
        }

        $this->renderActionsCallback($callbackQuery, $association, $page, $indoorId, null, '🏠 Filtrando por indoor...');
    }

    protected function handleActionsType($callbackQuery, $data, $association)
    {
        $parts = explode(':', $data);
        $typeId = (int) ($parts[1] ?? 0);
        $page = (int) ($parts[2] ?? 0);

        if ($typeId <= 0 || ! ActionType::find($typeId)) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ Tipo de acción no válido',
                'show_alert' => true,
            ]);

            return;
        }

        $this->renderActionsCallback($callbackQuery, $association, $page, null, $typeId, '🧩 Filtrando por tipo...');
    }

    protected function handleActionsFilterMenu($callbackQuery, $data, $association)
    {
        $kind = (string) (explode(':', $data)[1] ?? '');
        $tenant = Tenant::find($association->tenant_id);
        $presenter = app(ActionsListPresenter::class);

        $rendered = match ($kind) {
            'indoor' => $tenant ? $presenter->renderIndoorMenu($tenant) : null,
            'type' => $tenant ? $presenter->renderTypeMenu($tenant) : null,
            default => null,
        };

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => $kind === 'type' ? '🧩 Filtrar por tipo' : '🏠 Filtrar por indoor',
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $rendered['text'] ?? "📋 Todavía no hay acciones registradas.",
            'parse_mode' => 'HTML',
        ] + ($rendered ? ['reply_markup' => $rendered['keyboard']] : []));
    }

    private function renderActionsCallback($callbackQuery, $association, int $page, ?int $indoorId, ?int $typeId, string $answer): void
    {
        $tenant = Tenant::find($association->tenant_id);
        $rendered = $tenant
            ? app(ActionsListPresenter::class)->render($tenant, $page, $indoorId, $typeId)
            : null;

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => $answer,
        ]);

        if ($rendered === null) {
            $this->telegram->editMessageText([
                'chat_id' => $callbackQuery->message->chat->id,
                'message_id' => $callbackQuery->message->message_id,
                'text' => "📋 Todavía no hay acciones registradas.\nMandá una foto para crear tu primera observación o agregá acciones desde el panel web.",
                'parse_mode' => 'HTML',
            ]);

            return;
        }

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $rendered['text'],
            'reply_markup' => $rendered['keyboard'],
            'parse_mode' => 'HTML',
        ]);
    }

    protected function handleIndoorList($callbackQuery, $association)
    {
        $tenant = Tenant::find($association->tenant_id);
        $rendered = $tenant ? app(IndoorDetailsPresenter::class)->renderList($tenant) : null;

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '🏠 Mis indoors',
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $rendered['text'] ?? "🏠 Todavía no tenés indoors cargados.\nPodés crear tu primer indoor desde el panel web.",
            'parse_mode' => 'HTML',
        ] + ($rendered ? ['reply_markup' => $rendered['keyboard']] : []));
    }

    protected function handleIndoorDetail($callbackQuery, $data, $association)
    {
        $indoorId = (int) (explode(':', $data)[1] ?? 0);
        $tenant = Tenant::find($association->tenant_id);
        $rendered = $tenant
            ? app(IndoorDetailsPresenter::class)->renderDetail($tenant, $indoorId)
            : null;

        if ($rendered === null) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ No se encontró el indoor',
                'show_alert' => true,
            ]);

            return;
        }

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '🏠 Indoor',
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $rendered['text'],
            'reply_markup' => $rendered['keyboard'],
            'parse_mode' => 'HTML',
        ]);
    }

    protected function handleRepeatIrrigation($callbackQuery, $data, $association)
    {
        $parts = explode(':', $data);
        $actionId = $parts[1];

        // Get the original irrigation action — SÓLO del tenant de la asociación. Antes, un
        // `repeat_irrigation:<acción ajena>` creaba una acción nueva con el indoor y las plantas de
        // otro grupo (fuga de ESCRITURA).
        $originalAction = Action::with('plants')
            ->where('tenant_id', $association->tenant_id)
            ->find($actionId);

        if (!$originalAction || $originalAction->action_type_id !== 1) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ No se pudo encontrar el riego original',
                'show_alert' => true
            ]);
            return;
        }

        // Idempotencia: si el usuario toca dos veces el botón (o el mensaje todavía no se
        // actualizó), el segundo callback no crea otro riego. El lock dura 15 s.
        $lockKey = 'repeat_irrigation_lock:'.$callbackQuery->from->id.':'.$originalAction->id;
        if (! cache()->add($lockKey, true, now()->addSeconds(15))) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '⏳ Este riego ya se está repitiendo',
            ]);
            return;
        }

        // Create a new irrigation action with the same data
        $newAction = Action::create([
            'action_type_id' => 1, // Irrigation
            'action_date' => now(),
            'indoor_id' => $originalAction->indoor_id,
            'tenant_id' => $association->tenant_id,
            'data' => $originalAction->data
        ]);

        // Attach the same plants. El contexto del tenant + el `TenantScope` de `Plant` dejan sólo
        // plantas del mismo grupo (una acción ajena ya no llega hasta acá, pero el filtro queda igual).
        if ($originalAction->plants->count() > 0) {
            $newAction->plants()->attach($originalAction->plants->pluck('id'));
        }

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '✅ Riego repetido exitosamente'
        ]);

        $lines = [
            '💧 <b>Riego repetido</b>',
            '',
            '🏠 <b>Indoor:</b> '.e($originalAction->indoor->name ?? 'Sin indoor'),
            '💦 <b>Riego:</b> '.e(ActionText::detail($originalAction)),
            '',
        ];

        $plants = $originalAction->plants;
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
        $lines[] = '📅 <b>Fecha:</b> '.TelegramDate::now();

        $messageText = implode("\n", $lines);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => $messageText,
            'parse_mode' => 'HTML',
        ]);

        Log::info('Irrigation repeated', [
            'original_action_id' => $originalAction->id,
            'new_action_id' => $newAction->id,
            'user_id' => $callbackQuery->from->id,
            'plants_count' => $originalAction->plants->count()
        ]);
    }

    protected function handleOnboardingCallback($callbackQuery, string $data): void
    {
        $platformUrl = config('platform.platform_url') ? rtrim((string) config('platform.platform_url'), '/') : '';
        $chatId = $callbackQuery->message->chat->id;
        $messageId = $callbackQuery->message->message_id;

        $keyboard = Keyboard::make()->inline();
        if ($platformUrl !== '') {
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '🌐 Abrir panel web',
                    'url' => $platformUrl.'/tenant/tenant-page',
                ]),
            ]);
        }

        if ($data === 'onboarding:how') {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❓ Cómo funciona',
            ]);

            $text = "❓ <b>Cómo funciona</b>\n\n";
            $text .= "Con el bot podés:\n";
            $text .= "🌱 Ver tus plantas y filtrarlas por indoor o estado.\n";
            $text .= "🏠 Ver tus indoors, su equipamiento y programación.\n";
            $text .= "📋 Consultar las últimas acciones con filtros.\n";
            $text .= "➕ Registrar riegos, podas, aplicaciones, trasplantes, bajas y cambios de estado.\n";
            $text .= "📸 Mandar una foto para guardar una observación.\n\n";
            $text .= 'Para empezar, vinculá tu cuenta con /auth TU_TOKEN.';

            $keyboard->row([
                Keyboard::inlineButton(['text' => '🔑 Ya tengo un token', 'callback_data' => 'onboarding:auth']),
            ]);

            $this->telegram->editMessageText([
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $text,
                'reply_markup' => $keyboard,
                'parse_mode' => 'HTML',
            ]);

            return;
        }

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '🔑 Vincular cuenta',
        ]);

        $text = "🔑 <b>Vincular tu cuenta</b>\n\n";
        $text .= "1. Entrá al panel web y abrí «Mi grupo».\n";
        $text .= "2. Generá un token en la sección de Telegram.\n";
        $text .= "3. Copiá el token y mandame:\n\n";
        $text .= '<code>/auth TU_TOKEN</code>'."\n\n";
        $text .= 'El token vence; si ya no sirve, generá uno nuevo.';

        $keyboard->row([
            Keyboard::inlineButton(['text' => '❓ Cómo funciona', 'callback_data' => 'onboarding:how']),
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'reply_markup' => $keyboard,
            'parse_mode' => 'HTML',
        ]);
    }

    protected function handleReminderCallback($callbackQuery, string $data, $association): void
    {
        $parts = explode(':', $data);
        $operation = (string) ($parts[1] ?? '');
        $actionId = (int) ($parts[2] ?? 0);
        $chatId = $callbackQuery->message->chat->id;
        $messageId = $callbackQuery->message->message_id;

        $action = Action::with(['indoor', 'plants'])
            ->where('tenant_id', $association->tenant_id)
            ->find($actionId);

        if (! $action) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ No se encontró la aplicación del recordatorio',
                'show_alert' => true,
            ]);

            return;
        }

        if ((int) $action->action_type_id !== 3) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ Este recordatorio no corresponde a una aplicación de producto',
                'show_alert' => true,
            ]);

            return;
        }

        $dataOriginal = is_array($action->data) ? $action->data : [];
        $application = is_array($dataOriginal['product_application'] ?? null) ? $dataOriginal['product_application'] : [];
        $applicationType = (string) ($application['application_type'] ?? 'other');
        $reminderStatus = (string) ($application['reminder_status'] ?? '');

        if (in_array($reminderStatus, ['done', 'dismissed'], true)) {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => $reminderStatus === 'done'
                    ? '✅ Esta aplicación ya quedó registrada desde el recordatorio'
                    : '❌ Este recordatorio ya fue descartado',
                'show_alert' => true,
            ]);

            return;
        }

        if ($operation === 'do') {
            $lockKey = 'reminder_do_'.$association->tenant_id.'_'.$action->id;
            if (! cache()->add($lockKey, 1, now()->addSeconds(10))) {
                $this->telegram->answerCallbackQuery([
                    'callback_query_id' => $callbackQuery->id,
                    'text' => '⏳ Ya estoy registrando esta aplicación',
                ]);

                return;
            }

            try {
                $newAction = DB::transaction(function () use ($action, $association, $applicationType, $application) {
                    $newAction = Action::withoutGlobalScopes()->create([
                        'action_type_id' => 3,
                        'action_date' => now(),
                        'indoor_id' => $action->indoor_id,
                        'tenant_id' => $association->tenant_id,
                        'data' => ['product_application' => [
                            'application_type' => $applicationType,
                            'reminder_time' => 'none',
                            'observation' => (string) ($application['observation'] ?? ''),
                            'comments' => '',
                        ]],
                    ]);

                    $newAction->plants()->attach($action->plants->pluck('id')->all());

                    $actionClass = $action->action_type?->action_class;
                    if ($actionClass && class_exists($actionClass)) {
                        $instance = new $actionClass;
                        foreach ($action->plants as $plant) {
                            $instance->trigger($plant, (array) $newAction->data);
                        }
                    }

                    // Marcar el recordatorio original como resuelto: un toque repetido o
                    // un botón viejo en otro dispositivo no vuelven a registrar la aplicación.
                    $original = Action::withoutGlobalScopes()->find($action->id);
                    if ($original) {
                        $originalData = is_array($original->data) ? $original->data : [];
                        $originalData['product_application'] = array_merge(
                            is_array($originalData['product_application'] ?? null) ? $originalData['product_application'] : [],
                            ['reminder_status' => 'done']
                        );
                        $original->data = $originalData;
                        $original->save();
                    }

                    return $newAction;
                });
            } catch (\Throwable $e) {
                cache()->forget($lockKey);
                Log::error('Error registrando aplicación desde recordatorio', [
                    'action_id' => $action->id,
                    'tenant_id' => $association->tenant_id,
                    'error' => $e->getMessage(),
                ]);

                $this->telegram->answerCallbackQuery([
                    'callback_query_id' => $callbackQuery->id,
                    'text' => '❌ No pude registrar la aplicación. Probá de nuevo.',
                    'show_alert' => true,
                ]);

                return;
            }

            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '✅ Aplicación registrada',
            ]);

            $text = "✅ <b>Aplicación registrada</b>\n\n";
            $text .= '🏠 <b>Indoor:</b> '.e($action->indoor->name ?? 'Sin indoor')."\n";
            $text .= '🧪 <b>Tipo:</b> '.e(ActionText::applicationType($applicationType))."\n";
            if (! empty($application['observation'])) {
                $text .= '📝 <b>Producto:</b> '.e((string) $application['observation'])."\n";
            }
            $text .= '🌱 <b>Plantas:</b> '.$action->plants->count()."\n";
            $text .= '🕒 <b>Fecha:</b> '.TelegramDate::now();

            $keyboard = Keyboard::make()->inline();
            $keyboard->row([
                Keyboard::inlineButton(['text' => '📋 Ver acción', 'callback_data' => 'actiondetails:'.$newAction->id]),
                Keyboard::inlineButton(['text' => '🌱 Ver plantas', 'callback_data' => 'plants_page:0']),
            ]);

            $this->telegram->editMessageText([
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $text,
                'reply_markup' => $keyboard,
                'parse_mode' => 'HTML',
            ]);

            return;
        }

        if ($operation === 'snooze') {
            $snoozeLockKey = 'reminder_snooze_'.$association->tenant_id.'_'.$action->id;
            if (! cache()->add($snoozeLockKey, 1, now()->addSeconds(10))) {
                $this->telegram->answerCallbackQuery([
                    'callback_query_id' => $callbackQuery->id,
                    'text' => '⏳ Ya pospuse este recordatorio',
                ]);

                return;
            }

            dispatch(new SendDelayedProductNotification(
                $applicationType,
                max(1, $action->plants->count()),
                (int) $association->tenant_id,
                (int) $action->id
            ))->delay(now()->addDay());

            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '⏰ Te lo recuerdo mañana',
            ]);

            $this->telegram->editMessageText([
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => "⏰ <b>Recordatorio pospuesto 24 horas</b>\nTe voy a avisar de nuevo mañana a esta hora.",
                'parse_mode' => 'HTML',
            ]);

            return;
        }

        if ($operation === 'dismiss') {
            $original = Action::withoutGlobalScopes()->find($action->id);
            if ($original) {
                $originalData = is_array($original->data) ? $original->data : [];
                $originalData['product_application'] = array_merge(
                    is_array($originalData['product_application'] ?? null) ? $originalData['product_application'] : [],
                    ['reminder_status' => 'dismissed']
                );
                $original->data = $originalData;
                $original->save();
            }

            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '❌ Recordatorio descartado',
            ]);

            $this->telegram->editMessageText([
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => "❌ <b>Recordatorio descartado</b>\nNo te voy a volver a avisar por esta aplicación.",
                'parse_mode' => 'HTML',
            ]);

            return;
        }

        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '❌ Acción no reconocida',
            'show_alert' => true,
        ]);
    }

    protected function handleCancelRepeatIrrigation($callbackQuery)
    {
        $this->telegram->answerCallbackQuery([
            'callback_query_id' => $callbackQuery->id,
            'text' => '❌ Repetición de riego cancelada'
        ]);

        $this->telegram->editMessageText([
            'chat_id' => $callbackQuery->message->chat->id,
            'message_id' => $callbackQuery->message->message_id,
            'text' => '❌ Repetición de riego cancelada.',
            'parse_mode' => 'HTML'
        ]);

        Log::info('Irrigation repetition cancelled', [
            'user_id' => $callbackQuery->from->id
        ]);
    }
}