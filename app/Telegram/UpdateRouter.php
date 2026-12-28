<?php

namespace App\Telegram;

use App\Services\TelegramActionFlowService;
use App\Services\TelegramObservationService;
use Telegram\Bot\Laravel\Facades\Telegram;
use Telegram\Bot\Objects\Message;
use Telegram\Bot\Objects\Update;

/**
 * Traduce un update del webhook del bot tenant al comando/handler que corresponde.
 *
 * Centraliza el ruteo para poder probarlo sin pasar por HTTP:
 * - callback_query: igual que antes (plantdetails / actiondetails / callback)
 * - foto: PhotoHandlerCommand
 * - texto:
 *   - si hay una observación esperando descripción (`ask_description`): texto libre, /skip
 *     y /cancelar van a ObservationDescriptionCommand
 *   - si es un botón del menú ("Mis plantas", "Últimas acciones", ...): se traduce al comando
 *   - si es texto suelto sin flujo activo: respuesta amable (antes quedaba en silencio)
 *   - si es un comando: commandsHandler del SDK
 */
class UpdateRouter
{
    public function route(Update $update): void
    {
        if ($update->has('callback_query')) {
            $callbackData = (string) $update->callbackQuery->data;

            if (str_starts_with($callbackData, 'plantdetails:')) {
                Telegram::triggerCommand('plantdetails', $update);
            } elseif (str_starts_with($callbackData, 'actiondetails:')) {
                Telegram::triggerCommand('actiondetails', $update);
            } else {
                Telegram::triggerCommand('callback', $update);
            }

            return;
        }

        $message = $update->getMessage();

        if (! $message instanceof Message) {
            Telegram::commandsHandler(true);

            return;
        }

        if ($message->has('photo')) {
            Telegram::triggerCommand('photo', $update);

            return;
        }

        if (! $message->has('text')) {
            Telegram::commandsHandler(true);

            return;
        }

        $from = $message->getFrom();
        $userId = $from ? (int) $from->getId() : null;
        $text = trim((string) $message->getText());
        $isCommand = str_starts_with($text, '/');
        $command = strtolower((string) strtok(ltrim($text, '/'), " \n\t@"));

        // Flujo de observación con foto esperando la descripción.
        if ($userId) {
            $state = cache()->get(TelegramObservationService::CACHE_PREFIX.$userId);
            $isWaitingDescription = is_array($state) && ($state['step'] ?? null) === 'ask_description';

            if ($isWaitingDescription && (! $isCommand || in_array($command, ['skip', 'cancelar'], true))) {
                Telegram::triggerCommand('observationdescription', $update);

                return;
            }

            // Flujo de registro guiado esperando un dato libre (cantidad de riego o nota).
            $flowState = cache()->get(TelegramActionFlowService::CACHE_PREFIX.$userId);
            $flowStep = is_array($flowState) ? ($flowState['step'] ?? null) : null;
            $isWaitingActionText = in_array($flowStep, ['awaiting_irrigation_amount', 'awaiting_application_note'], true);

            if ($isWaitingActionText) {
                if (! $isCommand) {
                    // Un botón del menú cancela el flujo pendiente en vez de caer como "cantidad inválida".
                    if (Menu::commandFor($text) === null) {
                        Telegram::triggerCommand('actioninput', $update);

                        return;
                    }
                    cache()->forget(TelegramActionFlowService::CACHE_PREFIX.$userId);
                } elseif (in_array($command, ['skip', 'cancelar'], true)) {
                    Telegram::triggerCommand('actioninput', $update);

                    return;
                } else {
                    // Otro comando (/help, /start, /registrar...) descarta el dato pendiente.
                    cache()->forget(TelegramActionFlowService::CACHE_PREFIX.$userId);
                }
            }
        }

        if (! $isCommand) {
            // Botones del menú (lebels amigables) -> comando real.
            $mapped = Menu::commandFor($text);
            if ($mapped !== null) {
                Telegram::triggerCommand($mapped, $update);

                return;
            }

            // Texto suelto sin flujo activo: antes no contestaba nada.
            if ($userId) {
                Telegram::sendMessage([
                    'chat_id' => $message->getChat()->getId(),
                    'text' => "🤔 No entendí ese mensaje.\nUsá el menú de abajo o /help para ver qué puedo hacer.",
                ]);
            }

            return;
        }

        Telegram::commandsHandler(true);
    }
}
