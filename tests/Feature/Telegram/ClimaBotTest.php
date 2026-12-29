<?php

namespace Tests\Feature\Telegram;

use App\Models\Indoor;
use App\Models\Plant;
use App\Models\Seed;
use App\Models\Tenant;
use App\Models\TelegramUserTenant;
use App\Support\TenantContext;
use App\Telegram\UpdateRouter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Telegram\Bot\BotsManager;
use Telegram\Bot\Objects\Update;
use Tests\Support\FakeClima;
use Tests\Support\FakeTelegramHttpClient;
use Tests\TestCase;

/**
 * Clima por código postal en el bot: comando /clima, detalle del lugar, y consejo de clima
 * en los pasos del flujo de registrar acciones (riego, aplicación/lavado con jabón potásico,
 * trasplante). Sin red: FakeTelegramHttpClient + Http::fake() del clima.
 */
class ClimaBotTest extends TestCase
{
    use FakeClima;
    use RefreshDatabase;

    private const CHAT_A = 111111111;

    private FakeTelegramHttpClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::forget();

        $this->fake = new FakeTelegramHttpClient;

        config([
            'telegram.http_client_handler' => $this->fake,
            'telegram.base_bot_url' => 'http://emulador.test/bot',
            'telegram.bots.default.token' => 'emulador-cultivador',
        ]);

        $this->app->instance(BotsManager::class, new BotsManager(config('telegram')));

        cache()->flush();
    }

    protected function tearDown(): void
    {
        TenantContext::forget();

        parent::tearDown();
    }

    private function prepararTiposDeAccion(): void
    {
        $tipos = [
            1 => ['Riego', 'RegisterIrrigation'],
            2 => ['Poda', 'RegisterPruning'],
            3 => ['Aplicación', 'RegisterApplication'],
            4 => ['Trasplante', 'RegisterTransplant'],
            5 => ['Observación con foto', 'RegisterObservation'],
            6 => ['Baja de planta', 'RegisterDeath'],
            7 => ['Cambio de estado', 'RegisterState'],
        ];

        foreach ($tipos as $id => [$name, $class]) {
            $full = 'App\\Utilities\\PlantActions\\'.$class;
            if (DB::table('action_types')->where('id', $id)->exists()) {
                DB::table('action_types')->where('id', $id)->update([
                    'name' => $name,
                    'action_class' => $full,
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('action_types')->insert([
                    'id' => $id,
                    'name' => $name,
                    'action_class' => $full,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function grupo(string $nombre, int $chatId, array $indoorAttrs = []): array
    {
        $tenant = Tenant::factory()->create(['name' => 'GRUPO-'.$nombre, 'active' => true]);

        $indoor = Indoor::create(array_merge([
            'name' => 'INDOOR-'.$nombre, 'large' => 2, 'width' => 2, 'height' => 2,
            'tenant_id' => $tenant->id, 'fans' => ['f1'], 'lamps' => ['l1'],
        ], $indoorAttrs));

        $seed = Seed::create([
            'name' => 'SEMILLA-'.$nombre, 'tenant_id' => $tenant->id, 'seed_type' => 'auto',
            'flowering_time' => 60, 'ratio_thc' => 20, 'ratio_cbd' => 1,
        ]);

        $plant = Plant::create([
            'name' => 'PLANTA-'.$nombre, 'seed_id' => $seed->id, 'indoor_id' => $indoor->id,
            'state' => 'Vegetativa', 'flowerpot' => '11L', 'capacity' => 11,
        ]);

        TelegramUserTenant::create([
            'telegram_user_id' => $chatId,
            'tenant_id' => $tenant->id,
            'telegram_username' => 'chat-'.$nombre,
            'expires_at' => now()->addDay(),
        ]);

        return compact('tenant', 'indoor', 'seed', 'plant');
    }

    private function updateDeTexto(string $texto, int $chatId, bool $comoComando = true): Update
    {
        $message = [
            'message_id' => 10,
            'date' => time(),
            'text' => $texto,
            'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'Tester'],
            'chat' => ['id' => $chatId, 'type' => 'private', 'first_name' => 'Tester'],
        ];

        if ($comoComando) {
            $nombre = (string) strtok($texto, ' ');
            $message['entities'] = [[
                'offset' => 0,
                'length' => strlen($nombre),
                'type' => 'bot_command',
            ]];
        }

        return new Update([
            'update_id' => 1,
            'message' => $message,
        ]);
    }

    private function updateDeCallback(string $data, int $chatId): Update
    {
        return new Update([
            'update_id' => 2,
            'callback_query' => [
                'id' => 'callback-1',
                'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'Tester'],
                'chat_instance' => '1',
                'data' => $data,
                'message' => [
                    'message_id' => 21,
                    'date' => time(),
                    'chat' => ['id' => $chatId, 'type' => 'private'],
                    'text' => '',
                ],
            ],
        ]);
    }

    private function ruta(Update $update): void
    {
        app(UpdateRouter::class)->route($update);
    }

    private function correrComando(string $nombre, Update $update): void
    {
        app(BotsManager::class)->bot('default')->triggerCommand($nombre, $update);
    }

    private function ultimoTexto(): string
    {
        return (string) ($this->fake->lastCall()['params']['text'] ?? '');
    }

    // ------------------------------------------------------------------

    public function test_comando_clima_muestra_clima_sol_alertas_y_pronostico(): void
    {
        $this->habilitarClimaFake();
        $this->grupo('A', self::CHAT_A, [
            'name' => 'Balcón Norte', 'type' => 'balcony', 'postal_code' => '1425',
            'sun_exposure' => 'full_sun',
        ]);

        $this->correrComando('clima', $this->updateDeTexto('/clima', self::CHAT_A));

        $texto = $this->ultimoTexto();
        $this->assertStringContainsString('Clima por lugar', $texto);
        $this->assertStringContainsString('Balcón Norte', $texto);
        $this->assertStringContainsString('CP 1425', $texto);
        $this->assertStringContainsString('Palermo, Buenos Aires', $texto);
        $this->assertStringContainsString('Despejado', $texto);
        $this->assertStringContainsString('Amanecer 05:41', $texto);
        $this->assertStringContainsString('Atardecer 20:08', $texto);
        $this->assertStringContainsString('14 h 27 min de luz', $texto);
        $this->assertStringContainsString('Viento fuerte', $texto);
        $this->assertStringContainsString('ráfagas 60.8 km/h', $texto);
        $this->assertStringContainsString('Lluvia prevista', $texto);
        $this->assertStringContainsString('13 mm (probabilidad 76%)', $texto);
        $this->assertStringContainsString('Hoy', $texto);
        $this->assertStringContainsString('Mañana', $texto);
    }

    public function test_comando_clima_sin_codigo_postal_explica_como_cargarlo(): void
    {
        $this->habilitarClimaFake();
        $this->grupo('A', self::CHAT_A); // indoor común sin CP

        $this->correrComando('clima', $this->updateDeTexto('/clima', self::CHAT_A));

        $texto = $this->ultimoTexto();
        $this->assertStringContainsString('Ninguno de tus lugares tiene código postal', $texto);
        $this->assertStringContainsString('Lugares de cultivo', $texto);
    }

    public function test_el_detalle_del_lugar_muestra_clima_sol_y_alertas(): void
    {
        $this->habilitarClimaFake();
        $grupo = $this->grupo('A', self::CHAT_A, [
            'name' => 'Balcón Norte', 'type' => 'balcony', 'postal_code' => '1425',
        ]);

        $this->ruta($this->updateDeCallback('indoor_detail:'.$grupo['indoor']->id, self::CHAT_A));

        $texto = $this->ultimoTexto();
        $this->assertStringContainsString('Clima en Palermo, Buenos Aires', $texto);
        $this->assertStringContainsString('Despejado', $texto);
        $this->assertStringContainsString('Amanecer 05:41', $texto);
        $this->assertStringContainsString('Viento fuerte', $texto);
        $this->assertStringContainsString('Lluvia prevista', $texto);
    }

    public function test_el_flujo_de_riego_suma_el_consejo_de_lluvia(): void
    {
        $this->habilitarClimaFake();
        $this->prepararTiposDeAccion();
        $grupo = $this->grupo('A', self::CHAT_A, [
            'name' => 'Balcón Norte', 'type' => 'balcony', 'postal_code' => '1425',
        ]);

        $this->correrComando('registrar', $this->updateDeTexto('/registrar', self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:type:1', self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:indoor:'.$grupo['indoor']->id, self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:all', self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:next', self::CHAT_A));

        $texto = $this->ultimoTexto();
        $this->assertStringContainsString('¿Cuánta agua?', $texto);
        $this->assertStringContainsString('Lluvia prevista', $texto);
        $this->assertStringContainsString('Podés ajustar el riego', $texto);
    }

    public function test_el_flujo_de_aplicacion_ofrece_jabon_potasico_y_avisa_por_viento_y_lluvia(): void
    {
        $this->habilitarClimaFake();
        $this->prepararTiposDeAccion();
        $grupo = $this->grupo('A', self::CHAT_A, [
            'name' => 'Balcón Norte', 'type' => 'balcony', 'postal_code' => '1425',
        ]);

        $this->correrComando('registrar', $this->updateDeTexto('/registrar', self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:type:3', self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:indoor:'.$grupo['indoor']->id, self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:all', self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:next', self::CHAT_A));

        $params = $this->fake->lastCall()['params'];
        $texto = (string) $params['text'];
        // La librería serializa los botones con \uXXXX: se decodifica para comparar el texto.
        $markup = json_encode(json_decode((string) $params['reply_markup'], true), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Viento fuerte', $texto);
        $this->assertStringContainsString('Evitá aplicar o lavar con jabón potásico con viento fuerte', $texto);
        $this->assertStringContainsString('La lluvia puede lavar el producto aplicado', $texto);
        $this->assertStringContainsString('Lavado con jabón potásico', $markup);
        $this->assertStringContainsString('flow:app:soap', $markup);
    }

    public function test_el_flujo_de_trasplante_suma_el_consejo_de_clima(): void
    {
        $this->habilitarClimaFake();
        $this->prepararTiposDeAccion();
        $grupo = $this->grupo('A', self::CHAT_A, [
            'name' => 'Balcón Norte', 'type' => 'balcony', 'postal_code' => '1425',
        ]);

        $this->correrComando('registrar', $this->updateDeTexto('/registrar', self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:type:4', self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:indoor:'.$grupo['indoor']->id, self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:all', self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:next', self::CHAT_A));

        $texto = $this->ultimoTexto();
        $this->assertStringContainsString('¿Qué tipo de maceta?', $texto);
        $this->assertStringContainsString('Asegurá o protegé las plantas recién trasplantadas', $texto);
        $this->assertStringContainsString('El sustrato nuevo puede quedar muy húmedo', $texto);
    }

    public function test_sin_codigo_postal_el_flujo_no_agrega_clima(): void
    {
        $this->habilitarClimaFake();
        $this->prepararTiposDeAccion();
        $grupo = $this->grupo('A', self::CHAT_A); // sin CP

        $this->correrComando('registrar', $this->updateDeTexto('/registrar', self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:type:1', self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:indoor:'.$grupo['indoor']->id, self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:all', self::CHAT_A));
        $this->ruta($this->updateDeCallback('flow:next', self::CHAT_A));

        $texto = $this->ultimoTexto();
        $this->assertStringNotContainsString('Lluvia prevista', $texto);
        $this->assertStringNotContainsString('Sin lluvia prevista', $texto);
    }
}
