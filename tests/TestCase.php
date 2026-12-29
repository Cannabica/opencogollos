<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\FakeTelegramHttpClient;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        // Ningún test debe pegarle a api.telegram.org: si un caso no instala su propio
        // doble de transporte, al menos base_bot_url apunta a un emulador y el cliente
        // HTTP falso responde ok (antes, un test de AdminNotifierService mandaba un
        // "hola" real al chat del bot de QA al correr la suite).
        config([
            'telegram.http_client_handler' => new FakeTelegramHttpClient,
            'telegram.base_bot_url' => 'http://emulador.test/bot',
            // El clima por código postal no sale a la red en tests: los tests de clima lo
            // habilitan con config(['services.weather.enabled' => true]) y Http::fake().
            'services.weather.enabled' => false,
        ]);
    }
}
