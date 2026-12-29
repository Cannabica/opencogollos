<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Models\User;
use App\Models\TelegramUserTenant;
use App\Models\Action as ActionModel;
use App\Support\ActionText;
use App\Support\TelegramDate;
use App\Support\TenantContext;
use App\Notifications\ProductApplicationReminder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Notifications\Actions\Action as FilamentAction;
use Telegram\Bot\Keyboard\Keyboard;
use Telegram\Bot\Laravel\Facades\Telegram;

class SendDelayedProductNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public string $applicationType,
        public int $plantsCount,
        public int $tenantId,
        public ?int $actionId = null
    ) {
    }

    public function handle(): void
    {
        // El worker no tiene sesión: el job fija su grupo para que las consultas con `TenantScope`
        // (el `Action::find` de abajo) queden acotadas a este tenant y no lean la acción de otro.
        TenantContext::use($this->tenantId);

        if ($this->actionId) {
            $original = ActionModel::find($this->actionId);
            $reminderStatus = $original?->data['product_application']['reminder_status'] ?? null;
            if (in_array($reminderStatus, ['done', 'dismissed'], true)) {
                Log::info('SendDelayedProductNotification skipped - reminder already handled', [
                    'action_id' => $this->actionId,
                    'status' => $reminderStatus,
                ]);

                return;
            }
        }

        Log::info('SendDelayedProductNotification handle - Starting', [
            'tenantId' => $this->tenantId
        ]);

        $users = User::where('tenant_id', $this->tenantId)->get();

        Log::info('SendDelayedProductNotification handle - Found users', [
            'userCount' => $users->count()
        ]);

        // Enviar mensajes de Telegram a todos los usuarios asociados al tenant
        $telegramUsers = TelegramUserTenant::where('tenant_id', $this->tenantId)->get();

        foreach ($telegramUsers as $telegramUser) {
            try {
                // Obtener información del indoor si hay una acción asociada
                $indoorName = 'tu indoor';
                $actionUrl = null;

                if ($this->actionId) {
                    try {
                        $action = ActionModel::find($this->actionId);
                        if ($action) {
                            if ($action->indoor) {
                                $indoorName = $action->indoor->name;
                            }

                            // Obtener observaciones/comentarios si existen
                            $observations = '';
                            $appData = $action->data['product_application'] ?? [];
                            $observationText = trim((string) ($appData['observation'] ?? $appData['observations'] ?? ''));
                            if ($observationText !== '') {
                                $observations = $observationText;
                            }
                        }

                        // Generar URL de la acción
                        $actionUrl = url("/tenant/actions/{$this->actionId}/edit");
                    } catch (\Exception $e) {
                        Log::warning('Error getting action details for Telegram message', [
                            'actionId' => $this->actionId,
                            'error' => $e->getMessage()
                        ]);
                    }
                }

                $typeLabel = ActionText::applicationType($this->applicationType);
                $plantsLabel = $this->plantsCount === 1 ? '1 planta' : $this->plantsCount.' plantas';

                $message = "🌱 <b>¡Es momento de aplicar!</b>\n\n";
                $message .= 'Es momento de aplicar un producto de <b>'.e($typeLabel).'</b> sobre <b>'.$plantsLabel.'</b> en '.e($indoorName).".\n\n";
                $message .= '⏰ <b>Recordatorio programado:</b> '.TelegramDate::now();

                if (! empty($observations)) {
                    $message .= "\n\n📝 <b>Nota:</b> ".e($observations);
                }

                if ($actionUrl) {
                    $message .= "\n\n🔗 <a href=\"".e($actionUrl)."\">Ver en el panel web</a>";
                }

                $message .= "\n\n🤖 Recordatorio automático";

                $params = [
                    'chat_id' => $telegramUser->telegram_user_id,
                    'text' => $message,
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                ];

                if ($this->actionId) {
                    $keyboard = Keyboard::make()->inline();
                    $keyboard->row([
                        Keyboard::inlineButton([
                            'text' => '✅ Registrar ahora',
                            'callback_data' => 'reminder:do:'.$this->actionId,
                        ]),
                    ]);
                    $keyboard->row([
                        Keyboard::inlineButton([
                            'text' => '⏰ Posponer 1 día',
                            'callback_data' => 'reminder:snooze:'.$this->actionId,
                        ]),
                        Keyboard::inlineButton([
                            'text' => '❌ Descartar',
                            'callback_data' => 'reminder:dismiss:'.$this->actionId,
                        ]),
                    ]);
                    $params['reply_markup'] = $keyboard;
                }

                Telegram::sendMessage($params);

                Log::info('SendDelayedProductNotification - Telegram message sent', [
                    'telegram_user_id' => $telegramUser->telegram_user_id,
                    'tenant_id' => $this->tenantId
                ]);
            } catch (\Exception $e) {
                Log::error('SendDelayedProductNotification - Error sending Telegram message', [
                    'telegram_user_id' => $telegramUser->telegram_user_id,
                    'error' => $e->getMessage()
                ]);
            }
        }

        foreach ($users as $user) {
            Log::info('SendDelayedProductNotification handle - Notifying user', [
                'userId' => $user->id,
                'email' => $user->email
            ]);

            $indoorName = 'tu indoor';
            $plantsText = "**{$this->plantsCount}** plantas";

            if ($this->actionId) {
                $action = ActionModel::with(['indoor', 'plants'])->find($this->actionId);
                if ($action) {
                    if ($action->indoor) {
                        $indoorName = $action->indoor->name;
                    }
                    if ($action->plants->count() === 1) {
                        $plantsText = "la planta **" . $action->plants->first()->name . "**";
                    } else {
                        $plantsText = "**" . $action->plants->count() . "** plantas";
                    }
                }
            }

            $typeTranslation = match (strtolower($this->applicationType)) {
                'flora' => 'Flora',
                'plague' => 'Control de Plagas',
                'soap' => 'Lavado con jabón potásico',
                'plantula' => 'Etapa de Plántula',
                default => 'Producto',
            };

            $title = strtolower($this->applicationType) === 'other'
                ? "Recordatorio de aplicación de producto"
                : "Recordatorio de aplicación: {$typeTranslation}";

            FilamentNotification::make()
                ->success()
                ->title($title)
                ->body("Hola, es momento de realizar la aplicación de **" . (strtolower($this->applicationType) === 'other' ? 'un producto' : $typeTranslation) . "** sobre {$plantsText} en el indoor **{$indoorName}**. Por favor, revisa los detalles para proceder.")
                ->persistent()
                ->actions([
                    FilamentAction::make('markAsRead')
                        ->label('Leída')
                        ->icon('heroicon-m-check-circle')
                        ->link()
                        ->size('sm')
                        ->color('success')
                        ->markAsRead(),
                    FilamentAction::make('postpone')
                        ->label('Posponer')
                        ->icon('heroicon-m-clock')
                        ->link()
                        ->size('sm')
                        ->color('warning')
                        // T2.8 (2026-09-19): NO puede ser ->action(closure). Filament persiste la
                        // notificacion de base de datos serializando la accion en la columna `data`
                        // (Filament\Notifications\Actions\Action::toArray() guarda name/color/url/
                        // event/shouldMarkAsRead/... pero NO la closure) y al rehidratarla con
                        // Action::fromArray() el handler desaparece: el boton quedaba mudo y sin error.
                        // `url` SI sobrevive, asi que va a una URL FIRMADA (por destinatario) que
                        // reencola el recordatorio 24 h despues. `markAsRead()` es el mecanismo propio
                        // de Filament para marcar leida la notificacion actual.
                        // URL firmada RELATIVA (absolute: false): el job corre en la cola, sin
                        // request, y con URL absoluta sale el APP_URL de la consola. En QA (APP_URL
                        // = localhost) eso dejaba un enlace a http://localhost:8090 dentro del panel
                        // público: Chrome en el celular lo marca como pedido a la red local («quiere
                        // comunicarse con dispositivos cercanos») y el link no abría.
                        ->url(URL::signedRoute('actions.postpone-notification', [
                            'type' => (string) $this->applicationType,
                            'count' => (int) $this->plantsCount,
                            'action' => (int) $this->actionId,
                            'user' => $user->getKey(),
                        ], null, false))
                        ->markAsRead()
                        ->close(),
                    FilamentAction::make('goToAction')
                        ->label('Revisar')
                        ->icon('heroicon-m-eye')
                        ->link()
                        ->size('sm')
                        ->color('primary')
                        ->url($this->actionId
                            ? "/tenant/actions/{$this->actionId}/edit"
                            : "/tenant/actions")
                ])
                ->sendToDatabase($user);
        }

        Log::info('SendDelayedProductNotification handle - Completed');
    }
}