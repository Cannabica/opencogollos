<?php

namespace App\Services;

use App\Models\Action;
use App\Models\Indoor;
use App\Models\Plant;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Crea la acción de "observación con foto" a partir del estado que el bot fue juntando
 * en cache (`observation_step_<telegram_user_id>`): foto(s) recibidas, indoor elegido y
 * plantas seleccionadas.
 *
 * Lo usan tanto el flujo de texto libre (/skip o descripción escrita) como los botones
 * "Guardar sin descripción" y el viejo callback `confirm_observation:`.
 *
 * El estado se borra ANTES de crear la acción: si el usuario manda dos mensajes seguidos
 * (doble tap / reintento) el segundo ya no encuentra estado y no duplica la observación.
 */
class TelegramObservationService
{
    public const CACHE_PREFIX = 'observation_step_';

    /**
     * @return array{ok: bool, error?: string, message?: string, action?: Action, indoor?: Indoor, photo_count?: int, is_album?: bool, plants_count?: int}
     */
    public function createFromCache(int $telegramUserId, int $tenantId, string $description = ''): array
    {
        $cacheKey = self::CACHE_PREFIX.$telegramUserId;
        $data = cache()->get($cacheKey);

        if (! is_array($data) || empty($data['photo_info']) || empty($data['indoor_id'])) {
            return ['ok' => false, 'error' => 'no_state'];
        }

        if (($data['step'] ?? null) !== 'ask_description') {
            return ['ok' => false, 'error' => 'wrong_step'];
        }

        // El indoor del cache tiene que ser del tenant de la asociación (segunda barrera: el
        // callback `select_indoor:` ya lo validó, pero el cache puede venir manipulado o viejo).
        $indoor = Indoor::where('tenant_id', $tenantId)->find($data['indoor_id']);
        if (! $indoor) {
            Log::warning('Observación: el indoor guardado en cache no pertenece al tenant', [
                'indoor_id' => $data['indoor_id'],
                'tenant_id' => $tenantId,
                'user_id' => $telegramUserId,
            ]);

            return ['ok' => false, 'error' => 'indoor_not_found'];
        }

        // Consumir el estado ya mismo (ver comentario de la clase).
        cache()->forget($cacheKey);

        $photoInfo = $data['photo_info'];
        $selectedPlantIds = array_values(array_map('intval', $data['selected_plants'] ?? []));

        if ($selectedPlantIds !== []) {
            $selectedPlantIds = Plant::whereIn('id', $selectedPlantIds)
                ->whereHas('indoor', fn ($query) => $query->where('tenant_id', $tenantId))
                ->pluck('id')
                ->all();
        }

        try {
            $imagePaths = [];
            $photoFileIds = [];

            if (! empty($photoInfo['is_album']) && ! empty($photoInfo['album_photos'])) {
                foreach ($photoInfo['album_photos'] as $albumPhoto) {
                    $imagePath = TelegramPhotoService::downloadAndStorePhoto(
                        $albumPhoto['file_id'],
                        'observation'
                    );
                    if ($imagePath) {
                        $imagePaths[] = $imagePath;
                        $photoFileIds[] = $albumPhoto['file_id'];
                    }
                }
            } else {
                $imagePath = TelegramPhotoService::downloadAndStorePhoto(
                    $photoInfo['file_id'] ?? '',
                    'observation'
                );
                if ($imagePath) {
                    $imagePaths[] = $imagePath;
                    $photoFileIds[] = $photoInfo['file_id'] ?? '';
                }
            }

            $description = trim($description);

            $action = Action::create([
                'action_type_id' => 5, // Observación con foto
                'action_date' => now(),
                'indoor_id' => $indoor->id,
                'tenant_id' => $tenantId,
                'data' => [
                    'observation' => [
                        'comments' => $description,
                        'photo' => [
                            'telegram_file_ids' => $photoFileIds,
                            'timestamp' => now()->toISOString(),
                            'is_album' => ! empty($photoInfo['is_album']),
                            'media_group_id' => $photoInfo['media_group_id'] ?? null,
                            'total_photos' => count($photoFileIds),
                        ],
                        'image' => $imagePaths, // Campo requerido por el formulario Filament
                    ],
                ],
            ]);

            if ($selectedPlantIds !== []) {
                $action->plants()->attach($selectedPlantIds);
            }

            if (! empty($photoInfo['message_id'])) {
                cache()->forget('telegram_photo_'.$telegramUserId.'_'.$photoInfo['message_id']);
            }

            Log::info('Observation action created from Telegram', [
                'action_id' => $action->id,
                'indoor_id' => $indoor->id,
                'tenant_id' => $tenantId,
                'user_id' => $telegramUserId,
                'description' => $description,
                'plants_count' => count($selectedPlantIds),
            ]);

            return [
                'ok' => true,
                'action' => $action,
                'indoor' => $indoor,
                'photo_count' => count($photoFileIds),
                'is_album' => ! empty($photoInfo['is_album']),
                'plants_count' => count($selectedPlantIds),
            ];
        } catch (Throwable $e) {
            // Devolver el estado para que el usuario pueda reintentar.
            cache()->put($cacheKey, $data, now()->addHours(24));

            Log::error('Error creando observación desde Telegram', [
                'error' => $e->getMessage(),
                'tenant_id' => $tenantId,
                'user_id' => $telegramUserId,
            ]);

            return ['ok' => false, 'error' => 'exception', 'message' => $e->getMessage()];
        }
    }

    /**
     * Texto de éxito (HTML) que se muestra/edita al crear la observación.
     */
    public function successMessage(array $result, string $description): string
    {
        $indoorName = htmlspecialchars((string) ($result['indoor']->name ?? 'N/A'), ENT_QUOTES, 'UTF-8');
        $description = trim($description);
        $descriptionText = $description === ''
            ? 'Sin descripción'
            : htmlspecialchars($description, ENT_QUOTES, 'UTF-8');

        $isAlbum = (bool) ($result['is_album'] ?? false);
        $photoCount = (int) ($result['photo_count'] ?? 0);

        $lines = [];
        $lines[] = '✅ <b>Observación '.($isAlbum ? 'con álbum' : 'con foto').' creada</b>';
        $lines[] = '';
        $lines[] = '🏠 <b>Indoor:</b> '.$indoorName;
        if (($result['plants_count'] ?? 0) > 0) {
            $lines[] = '🌱 <b>Plantas:</b> '.$result['plants_count'];
        }
        $lines[] = '📝 <b>Descripción:</b> '.$descriptionText;
        $lines[] = '🖼️ <b>'.($isAlbum ? 'Álbum' : 'Foto').':</b> '.$photoCount.' '.($isAlbum ? 'fotos adjuntadas' : 'adjuntada');
        $lines[] = '📅 <b>Fecha:</b> '.now()->setTimezone(config('telegram.display_timezone', 'America/Argentina/Buenos_Aires'))->format('d/m/Y H:i');

        return implode("\n", $lines);
    }
}
