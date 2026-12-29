<?php

namespace Tests\Feature\Console;

use App\Models\Indoor;
use App\Models\Tenant;
use App\Models\TelegramUserTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Telegram\Bot\BotsManager;
use Tests\Support\FakeClima;
use Tests\Support\FakeTelegramHttpClient;
use Tests\TestCase;

/**
 * `weather:alerts`: aviso proactivo por Telegram cuando el clima del código postal del lugar
 * trae viento fuerte, lluvia o posible helada. Un mensaje por lugar y por día (dedupe en
 * cache), a todos los chats vinculados al grupo; --force ignora el dedupe.
 */
class WeatherAlertsCommandTest extends TestCase
{
    use FakeClima;
    use RefreshDatabase;

    private const CHAT_A = 111111111;

    private const CHAT_B = 222222222;

    private function fakeTelegram(): FakeTelegramHttpClient
    {
        $fake = new FakeTelegramHttpClient;

        config([
            'telegram.http_client_handler' => $fake,
            'telegram.base_bot_url' => 'http://emulador.test/bot',
            'telegram.bots.default.token' => 'emulador-cultivador',
        ]);

        $this->app->instance(BotsManager::class, new BotsManager(config('telegram')));

        return $fake;
    }

    private function lugar(array $attrs = []): Indoor
    {
        $tenant = Tenant::factory()->create(['active' => true]);

        $indoor = Indoor::withoutGlobalScopes()->create(array_merge([
            'name' => 'Balcón Norte',
            'type' => 'balcony',
            'postal_code' => '1425',
            'tenant_id' => $tenant->id,
        ], $attrs));

        TelegramUserTenant::create([
            'telegram_user_id' => self::CHAT_A,
            'tenant_id' => $tenant->id,
            'telegram_username' => 'chat-a',
            'expires_at' => now()->addDay(),
        ]);

        return $indoor;
    }

    public function test_manda_la_alerta_una_vez_por_dia_y_force_la_repite(): void
    {
        $this->habilitarClimaFake();
        $fake = $this->fakeTelegram();
        $indoor = $this->lugar();

        $this->assertSame(0, Artisan::call('weather:alerts'));

        $calls = $fake->callsFor('sendMessage');
        $this->assertCount(1, $calls, 'Se esperaba un aviso de clima por lugar.');

        $params = $calls[0]['params'];
        $this->assertSame(self::CHAT_A, (int) $params['chat_id']);
        $this->assertSame('HTML', (string) $params['parse_mode']);

        $texto = (string) $params['text'];
        $this->assertStringContainsString('Alerta de clima', $texto);
        $this->assertStringContainsString('Balcón Norte', $texto);
        $this->assertStringContainsString('CP 1425', $texto);
        $this->assertStringContainsString('Palermo, Buenos Aires', $texto);
        $this->assertStringContainsString('Amanecer 05:41', $texto);
        $this->assertStringContainsString('Viento fuerte', $texto);
        $this->assertStringContainsString('Lluvia prevista', $texto);
        $this->assertStringContainsString('indoor_detail:'.$indoor->id, json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE));

        // Segunda corrida del día: dedupe, no repite.
        $this->assertSame(0, Artisan::call('weather:alerts'));
        $this->assertCount(1, $fake->callsFor('sendMessage'));

        // --force ignora el dedupe.
        $this->assertSame(0, Artisan::call('weather:alerts', ['--force' => true]));
        $this->assertCount(2, $fake->callsFor('sendMessage'));
    }

    public function test_avisa_a_todos_los_chats_vinculados_al_grupo(): void
    {
        $this->habilitarClimaFake();
        $fake = $this->fakeTelegram();
        $indoor = $this->lugar();

        TelegramUserTenant::create([
            'telegram_user_id' => self::CHAT_B,
            'tenant_id' => $indoor->tenant_id,
            'telegram_username' => 'chat-b',
            'expires_at' => now()->addDay(),
        ]);

        Artisan::call('weather:alerts');

        $destinos = array_map(fn ($call) => (int) $call['params']['chat_id'], $fake->callsFor('sendMessage'));
        sort($destinos);
        $this->assertSame([self::CHAT_A, self::CHAT_B], $destinos);
    }

    public function test_sin_codigo_postal_no_manda_nada(): void
    {
        $this->habilitarClimaFake();
        $fake = $this->fakeTelegram();
        $this->lugar(['postal_code' => null]);

        Artisan::call('weather:alerts');

        $this->assertSame(0, $fake->callCount());
    }

    public function test_sin_alertas_no_manda_nada(): void
    {
        config(['services.weather.enabled' => true]);
        \Illuminate\Support\Facades\Http::fake([
            'https://nominatim.openstreetmap.org/*' => \Illuminate\Support\Facades\Http::response([[
                'lat' => '-34.5862734', 'lon' => '-58.4149432',
                'display_name' => '1425, Palermo, Buenos Aires, Argentina',
                'address' => ['postcode' => '1425', 'suburb' => 'Palermo', 'city' => 'Buenos Aires', 'country_code' => 'ar'],
            ]], 200),
            'https://api.open-meteo.com/*' => \Illuminate\Support\Facades\Http::response([
                'current' => ['temperature_2m' => 22.0, 'wind_speed_10m' => 8.0, 'wind_gusts_10m' => 15.0, 'weather_code' => 1],
                'daily' => [
                    'time' => ['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31'],
                    'sunrise' => ['2026-12-28T05:41', '2026-12-29T05:41', '2026-12-30T05:42', '2026-12-31T05:43'],
                    'sunset' => ['2026-12-28T20:08', '2026-12-29T20:09', '2026-12-30T20:09', '2026-12-31T20:09'],
                    'daylight_duration' => [52042.27, 52018.73, 51991.66, 51961.17],
                    'precipitation_sum' => [0.0, 0.0, 0.0, 0.0],
                    'precipitation_probability_max' => [0, 0, 0, 0],
                    'wind_speed_10m_max' => [14.0, 13.0, 12.0, 11.0],
                    'wind_gusts_10m_max' => [25.0, 24.0, 22.0, 20.0],
                    'temperature_2m_min' => [16.0, 17.0, 18.0, 19.0],
                    'temperature_2m_max' => [26.0, 27.0, 28.0, 29.0],
                    'weather_code' => [1, 2, 1, 0],
                ],
            ], 200),
        ]);

        $fake = $this->fakeTelegram();
        $this->lugar();

        Artisan::call('weather:alerts');

        $this->assertSame(0, $fake->callCount());
    }

    public function test_un_grupo_inactivo_no_recibe_alertas(): void
    {
        $this->habilitarClimaFake();
        $fake = $this->fakeTelegram();
        $indoor = $this->lugar();
        Tenant::where('id', $indoor->tenant_id)->update(['active' => false]);

        Artisan::call('weather:alerts');

        $this->assertSame(0, $fake->callCount());
    }
}
