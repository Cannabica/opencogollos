<?php

namespace App\Console\Commands\Weather;

use App\Models\Indoor;
use App\Models\Scopes\TenantScope;
use App\Models\TelegramUserTenant;
use App\Models\Tenant;
use App\Services\Weather\WeatherService;
use App\Support\WeatherText;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Telegram\Bot\Keyboard\Keyboard;
use Telegram\Bot\Laravel\Facades\Telegram;
use Throwable;

/**
 * Aviso proactivo por Telegram: recorre los lugares con código postal, calcula el clima
 * y manda una alerta por lugar a los chats vinculados al grupo cuando hay viento fuerte,
 * lluvia o posible helada. Un aviso por lugar y por día (dedupe en cache), salvo --force.
 */
class WeatherAlertsCommand extends Command
{
    protected $signature = 'weather:alerts
                            {--force : Envía aunque el aviso del día ya se haya mandado}';

    protected $description = 'Envía por Telegram las alertas de clima (viento fuerte, lluvia, posible helada) de los lugares con código postal';

    public function handle(): int
    {
        $service = app(WeatherService::class);

        // En consola el TenantScope falla cerrado: se quita SÓLO ese scope para recorrer
        // todos los grupos (SoftDeletes sigue filtrando los lugares borrados).
        $indoors = Indoor::withoutGlobalScope(TenantScope::class)
            ->whereNotNull('postal_code')
            ->where('postal_code', '!=', '')
            ->orderBy('tenant_id')
            ->orderBy('name')
            ->get();

        $hoy = now((string) config('telegram.display_timezone', 'America/Argentina/Buenos_Aires'))->toDateString();
        $enviados = 0;
        $omitidos = 0;

        foreach ($indoors as $indoor) {
            $tenant = Tenant::find($indoor->tenant_id);
            if (! $tenant || ! $tenant->active) {
                continue;
            }

            $clima = $service->forPostalCode($indoor->postal_code);
            if ($clima === null) {
                continue;
            }

            $alertas = WeatherText::alertLines($clima);
            if ($alertas === []) {
                continue;
            }

            $clave = 'weather_alert:'.$indoor->id.':'.$hoy;
            if (! $this->option('force') && Cache::has($clave)) {
                $omitidos++;

                continue;
            }

            $chats = TelegramUserTenant::where('tenant_id', $tenant->id)
                ->where(function ($query) {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->pluck('telegram_user_id')
                ->all();

            if ($chats === []) {
                // Sin chat vinculado no se marca el aviso: si el grupo vincula el bot hoy,
                // la próxima corrida todavía puede avisar.
                $omitidos++;

                continue;
            }

            $lugar = trim((string) ($clima['place'] ?? ''));
            $text = "⚠️ <b>Alerta de clima</b>\n\n";
            $text .= '🏠 <b>'.e($indoor->name).'</b>'
                .' · 📍 CP '.e((string) $indoor->postal_code)
                .($lugar !== '' ? ' · '.e($lugar) : '')
                ."\n";
            $text .= '🌅 '.e(WeatherText::sunLine($clima))."\n";
            foreach ($alertas as $alerta) {
                $text .= e($alerta)."\n";
            }
            $text .= "\n".WeatherText::conditionIcon((int) ($clima['current']['code'] ?? 0)).' '.e(WeatherText::nowLine($clima));

            $keyboard = Keyboard::make()->inline()->row([
                Keyboard::inlineButton([
                    'text' => '🏠 Ver lugar',
                    'callback_data' => 'indoor_detail:'.$indoor->id,
                ]),
            ]);

            $algunoEnviado = false;
            foreach ($chats as $chatId) {
                try {
                    Telegram::sendMessage([
                        'chat_id' => $chatId,
                        'text' => $text,
                        'parse_mode' => 'HTML',
                        'disable_web_page_preview' => true,
                        'reply_markup' => $keyboard,
                    ]);
                    $enviados++;
                    $algunoEnviado = true;
                } catch (Throwable $e) {
                    Log::error('weather:alerts fallo al enviar', [
                        'chat_id' => $chatId,
                        'indoor_id' => $indoor->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($algunoEnviado) {
                Cache::put($clave, true, now()->addHours(36));
            } else {
                $omitidos++;
            }
        }

        $this->info("Alertas de clima enviadas: {$enviados} (omitidos: {$omitidos}).");

        return self::SUCCESS;
    }
}
