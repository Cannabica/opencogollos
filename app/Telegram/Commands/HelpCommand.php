<?php

namespace App\Telegram\Commands;

use Telegram\Bot\Commands\Command;

/**
 * Ayuda curada del bot tenant (reemplaza al HelpCommand del SDK, que tenía el título en
 * inglés, listaba comandos internos como /callback y /photo y no explicaba qué hace cada uno).
 */
class HelpCommand extends Command
{
    protected string $name = 'help';
    protected string $description = 'Muestra qué podés hacer con el bot';

    public function handle()
    {
        $text = "❓ <b>Ayuda</b>\n\n";
        $text .= "Esto es lo que podés hacer desde el chat:\n\n";
        $text .= "🌱 <b>Mis plantas</b> — /plantslist\n";
        $text .= "🏠 <b>Mis indoors</b> — /indoordetails\n";
        $text .= "📋 <b>Últimas acciones</b> — /acciones\n";
        $text .= "💧 <b>Repetir el último riego</b> — /repetirriego\n";
        $text .= "👤 <b>Mi grupo</b> — /tenantinfo\n";
        $text .= "🌰 <b>Mis semillas</b> — /seedslist\n\n";
        $text .= "📸 <b>Observación con foto:</b> mandá una foto al chat, elegí el indoor y la planta (o «Todas las plantas»), escribí una descripción o tocá «Guardar sin descripción».\n\n";
        $text .= "🔑 <b>Vinculá tu cuenta:</b> /auth TOKEN (el token se crea desde «Mi grupo» en el panel web).\n\n";
        $text .= "Los botones del menú de abajo hacen lo mismo. Si algo no responde, probá /start.";

        $this->replyWithMessage([
            'text' => $text,
            'parse_mode' => 'HTML',
        ]);
    }
}
