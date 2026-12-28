<?php

namespace App\Telegram\Commands;

use App\Models\TelegramUserTenant;
use App\Telegram\Menu;
use Telegram\Bot\Commands\Command;
use Telegram\Bot\Keyboard\Keyboard;

class StartCommand extends Command
{
    protected string $name = 'start';
    protected string $description = 'Inicia la interacción con el bot';

    public function handle()
    {
        $message = $this->getUpdate()->message;
        $userId = $message?->from?->id ? (int) $message->from->id : null;

        $association = null;
        if ($userId) {
            try {
                $association = TelegramUserTenant::where('telegram_user_id', $userId)
                    ->where(function ($query) {
                        $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
                    })
                    ->with('tenant')
                    ->first();
            } catch (\Throwable) {
                // /start debe poder responder aunque la DB no esté lista (tests aislados).
                $association = null;
            }
        }

        $linked = $association && $association->tenant && $association->tenant->active;

        if ($linked) {
            $this->sendLinkedWelcome($association);
        } else {
            $this->sendOnboarding($message);
        }
    }

    private function sendLinkedWelcome(TelegramUserTenant $association): void
    {
        $firstName = trim((string) ($this->getUpdate()->message?->from?->firstName ?? ''));
        $greeting = $firstName !== '' ? '👋 ¡Buenas, '.e($firstName).'!' : '👋 ¡Buenas!';

        $text = $greeting."\n\n";
        $text .= 'Ya estás vinculado a <b>'.e($association->tenant->name)."</b>.\n";
        $text .= 'Elegí una opción del menú de abajo o usá /registrar para cargar una acción.';

        $keyboard = $this->menuKeyboard();

        $this->replyWithMessage([
            'text' => $text,
            'parse_mode' => 'HTML',
            'reply_markup' => $keyboard,
        ]);
    }

    private function sendOnboarding($message): void
    {
        $platformUrl = config('platform.platform_url') ? rtrim((string) config('platform.platform_url'), '/') : '';
        $siteHost = $this->displayHost(config('platform.site_url'));
        $statusUrl = config('platform.status_page_url');
        $discordUrl = config('platform.community.discord_url');

        $lines = [];
        $lines[] = '👋 ¡Buenas! Soy el bot de cultivo.';
        $lines[] = '';
        $lines[] = $siteHost
            ? "Con este bot podés gestionar tu cuenta en {$siteHost}: registrar riegos, podas, aplicaciones y observaciones, y consultar tus plantas, indoors y últimas acciones."
            : 'Con este bot podés registrar riegos, podas, aplicaciones y observaciones, y consultar tus plantas, indoors y últimas acciones.';
        $lines[] = '';
        $lines[] = '🔑 <b>Para vincular tu cuenta:</b>';
        if ($platformUrl !== '') {
            $lines[] = '1. Entrá a «Mi grupo» dentro de '.e($platformUrl.'/tenant').' (o tocá «Abrir panel web»).';
        } else {
            $lines[] = '1. Abrí el panel web y entrá a «Mi grupo».';
        }
        $lines[] = '2. Generá un token en la sección de Telegram.';
        $lines[] = '3. Copiá el token y mandame:';
        $lines[] = '<code>/auth TU_TOKEN</code>';
        $lines[] = 'Después probá /help, /repetirriego o mandá una foto de tus plantas.';

        if (filled($statusUrl)) {
            $lines[] = '';
            $lines[] = '📡 Estado del servicio: '.e($statusUrl);
        }

        if (filled($discordUrl)) {
            $lines[] = '🌐 Comunidad: '.e($discordUrl);
        }

        $keyboard = Keyboard::make()->inline();

        if ($platformUrl !== '') {
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '🌐 Abrir panel web',
                    'url' => $platformUrl.'/tenant/tenant-page',
                ]),
            ]);
        }

        $keyboard->row([
            Keyboard::inlineButton(['text' => '❓ Cómo funciona', 'callback_data' => 'onboarding:how']),
        ]);
        $keyboard->row([
            Keyboard::inlineButton(['text' => '🔑 Ya tengo un token', 'callback_data' => 'onboarding:auth']),
        ]);

        $this->replyWithMessage([
            'text' => implode("\n", $lines),
            'parse_mode' => 'HTML',
            'reply_markup' => $keyboard,
        ]);
    }

    public function menuKeyboard(): Keyboard
    {
        $keyboard = Keyboard::make();
        foreach (Menu::BUTTONS as $row) {
            $keyboard->row($row);
        }

        return $keyboard->setResizeKeyboard(true)->setIsPersistent(true);
    }

    /**
     * Host "mostrable" de un URL en prosa (sin esquema). null si no hay config.
     */
    private function displayHost(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        return parse_url($url, PHP_URL_HOST) ?: preg_replace('#^https?://#i', '', rtrim($url, '/'));
    }
}
