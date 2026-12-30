<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Spatie\LaravelPasskeys\Models\Passkey;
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

    /**
     * Superadmin (tenant_id null) con una passkey registrada y la sesión ya verificada.
     * Es lo que exige EnsurePasskeyVerified para operar el panel superadmin: sin eso,
     * cualquier GET a /superadmin redirige a Seguridad o a Verificar identidad
     * (el flujo completo del segundo factor está en tests/Feature/PasskeysTest.php).
     */
    protected function superadminVerificado(): User
    {
        $user = User::factory()->create();

        Passkey::factory()->for($user, 'authenticatable')->create();

        $this->withSession(['passkey_verified_at' => now()->getTimestamp()]);

        return $user;
    }
}
