<?php

namespace App\Telegram\Commands;

use App\Models\Indoor;
use App\Models\Tenant;
use App\Services\Weather\WeatherService;
use App\Support\WeatherText;
use Telegram\Bot\Commands\Command;

/**
 * /clima: clima actual, amanecer/atardecer, horas de luz y alertas (viento fuerte,
 * lluvia, posible helada) de los lugares del grupo que tienen código postal.
 */
class WeatherCommand extends Command
{
    use ChecksTelegramExpiration;

    protected string $name = 'clima';
    protected string $description = 'Muestra el clima y las alertas de tus lugares con código postal';

    public function handle()
    {
        try {
            $message = $this->getUpdate()->message;
            if (! $message || ! $message->from) {
                return;
            }
            $telegramUserId = (int) $message->from->id;

            $association = $this->checkTelegramAssociation($telegramUserId);
            if (! $association) {
                return;
            }

            $tenant = Tenant::find($association->tenant_id);
            if (! $tenant) {
                $this->replyWithMessage([
                    'text' => '❌ No encontré tu grupo. Probá /start.',
                    'parse_mode' => 'HTML',
                ]);

                return;
            }

            $indoors = Indoor::where('tenant_id', $tenant->id)
                ->whereNotNull('postal_code')
                ->where('postal_code', '!=', '')
                ->orderBy('name')
                ->get();

            if ($indoors->isEmpty()) {
                $this->replyWithMessage([
                    'text' => "🌤️ <b>Clima</b>\n\nNinguno de tus lugares tiene código postal cargado.\nCargalo en el panel web (Lugares de cultivo → editar) para ver el clima y las alertas de la zona.",
                    'parse_mode' => 'HTML',
                ]);

                return;
            }

            $service = app(WeatherService::class);
            $text = '🌤️ <b>Clima por lugar</b>';
            $sinDatos = [];

            foreach ($indoors as $indoor) {
                $clima = $service->forPostalCode($indoor->postal_code);
                if ($clima === null) {
                    $sinDatos[] = $indoor->name;

                    continue;
                }

                $lugar = trim((string) ($clima['place'] ?? ''));
                $text .= "\n\n🏠 <b>".e($indoor->name).'</b>'
                    .' · 📍 CP '.e((string) $indoor->postal_code)
                    .($lugar !== '' ? ' · '.e($lugar) : '');
                $text .= "\n".WeatherText::conditionIcon((int) ($clima['current']['code'] ?? 0)).' '.e(WeatherText::nowLine($clima));
                $text .= "\n🌅 ".e(WeatherText::sunLine($clima));

                $alertas = WeatherText::alertLines($clima);
                if ($alertas === []) {
                    $text .= "\n✅ Sin alertas para los próximos días";
                } else {
                    foreach ($alertas as $alerta) {
                        $text .= "\n".e($alerta);
                    }
                }

                foreach (WeatherText::daysLines($clima, 3) as $linea) {
                    $text .= "\n📅 ".e($linea);
                }
            }

            if ($sinDatos !== []) {
                $text .= "\n\n⚠️ No pude obtener el clima de: ".e(implode(', ', $sinDatos));
            }

            $this->replyWithMessage([
                'text' => $text,
                'parse_mode' => 'HTML',
            ]);
        } catch (\Throwable $e) {
            \Log::error('WeatherCommand error: '.$e->getMessage());
            $this->replyWithMessage([
                'text' => '❌ No pude obtener el clima ahora. Probá de nuevo en un momento.',
                'parse_mode' => 'HTML',
            ]);
        }
    }
}
