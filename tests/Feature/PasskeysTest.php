<?php

namespace Tests\Feature;

use App\Filament\Pages\Security as SuperadminSecurity;
use App\Filament\Pages\VerifyPasskey;
use App\Livewire\PasskeysManager;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\LaravelPasskeys\Events\PasskeyRegisteredEvent;
use Spatie\LaravelPasskeys\Events\PasskeyUsedToAuthenticateEvent;
use Spatie\LaravelPasskeys\Http\Requests\AuthenticateUsingPasskeysRequest;
use Spatie\LaravelPasskeys\Models\Passkey;
use Tests\TestCase;

/**
 * Passkeys (WebAuthn) como segundo factor OBLIGATORIO del panel superadmin y método de
 * entrada alternativo en el panel tenant.
 *
 * Reglas que se verifican acá (ver App\Http\Middleware\EnsurePasskeyVerified):
 *  - superadmin sin ninguna passkey → sólo puede entrar a "Seguridad" a registrar la primera;
 *  - superadmin con passkey y sesión sin verificar (login por contraseña) → sólo a "Verificar identidad";
 *  - la sesión queda verificada al usar la passkey o al registrar una, y cualquier login nuevo la borra;
 *  - el panel tenant no cambia: las passkeys son opcionales;
 *  - un admin no puede quedarse sin ninguna passkey (ni perder el acceso por error).
 */
class PasskeysTest extends TestCase
{
    use RefreshDatabase;

    private function superadmin(): User
    {
        // Sin tenant = superadmin.
        return User::factory()->create();
    }

    private function passkeyFor(User $user, string $name = 'Notebook'): Passkey
    {
        return Passkey::factory()->for($user, 'authenticatable')->create(['name' => $name]);
    }

    private function passkeyLoginEvent(Passkey $passkey): PasskeyUsedToAuthenticateEvent
    {
        $request = AuthenticateUsingPasskeysRequest::create('/passkeys/authenticate', 'POST');

        return new PasskeyUsedToAuthenticateEvent($passkey, $request);
    }

    public function test_superadmin_sin_passkey_va_a_seguridad_a_registrar_la_primera(): void
    {
        $user = $this->superadmin();

        $this->actingAs($user)
            ->get('/superadmin')
            ->assertRedirect(SuperadminSecurity::getUrl(panel: 'superadmin'));

        $this->actingAs($user)
            ->get(SuperadminSecurity::getUrl(panel: 'superadmin'))
            ->assertOk()
            ->assertSee('Agregar passkey')
            ->assertSee('Todavía no tenés ninguna passkey registrada');

        // La página de alta también carga el JS de WebAuthn (startRegistration).
        $response = $this->actingAs($user)->get(SuperadminSecurity::getUrl(panel: 'superadmin'));
        $this->assertMatchesRegularExpression(
            '/build\/assets\/passkeys-[^"]+\.js/',
            (string) $response->getContent(),
        );
    }

    public function test_superadmin_con_passkey_sin_verificar_solo_puede_ir_a_verificar_identidad(): void
    {
        $user = $this->superadmin();
        $this->passkeyFor($user);

        $this->actingAs($user)
            ->get('/superadmin')
            ->assertRedirect(VerifyPasskey::getUrl(panel: 'superadmin'));

        // Con la contraseña sola tampoco puede llegar a la gestión de passkeys
        // (si no, agregaría una propia y se saltaría el segundo factor).
        $this->actingAs($user)
            ->get('/superadmin/security')
            ->assertRedirect(VerifyPasskey::getUrl(panel: 'superadmin'));

        $this->actingAs($user)
            ->get(VerifyPasskey::getUrl(panel: 'superadmin'))
            ->assertOk()
            ->assertSee('Verificar con passkey');
    }

    public function test_superadmin_verificado_entra_al_panel(): void
    {
        $user = $this->superadmin();
        $this->passkeyFor($user);

        $this->actingAs($user)
            ->withSession(['passkey_verified_at' => now()->getTimestamp()])
            ->get('/superadmin')
            ->assertOk();
    }

    public function test_usar_la_passkey_marca_la_sesion_como_verificada(): void
    {
        $user = $this->superadmin();
        $passkey = $this->passkeyFor($user);

        $this->actingAs($user);

        event($this->passkeyLoginEvent($passkey));

        $this->assertNotNull(session('passkey_verified_at'));

        $this->actingAs($user)->get('/superadmin')->assertOk();
    }

    public function test_registrar_una_passkey_marca_la_sesion_como_verificada(): void
    {
        $user = $this->superadmin();
        $passkey = $this->passkeyFor($user);

        $this->actingAs($user);

        event(new PasskeyRegisteredEvent($passkey, $user));

        $this->assertNotNull(session('passkey_verified_at'));

        $this->actingAs($user)->get('/superadmin')->assertOk();
    }

    public function test_un_evento_de_passkey_de_otro_usuario_no_marca_la_sesion(): void
    {
        $user = $this->superadmin();
        $other = $this->superadmin();
        $otherPasskey = $this->passkeyFor($other);

        $this->actingAs($user);

        event($this->passkeyLoginEvent($otherPasskey));

        $this->assertNull(session('passkey_verified_at'));
    }

    public function test_un_login_por_password_borra_la_verificacion_de_la_sesion(): void
    {
        $user = $this->superadmin();
        $this->passkeyFor($user);

        $this->withSession(['passkey_verified_at' => now()->getTimestamp()]);

        event(new Login('web', $user, false));

        $this->assertNull(session('passkey_verified_at'));

        // Y el panel vuelve a pedir la verificación con la passkey.
        $this->actingAs($user)
            ->get('/superadmin')
            ->assertRedirect(VerifyPasskey::getUrl(panel: 'superadmin'));
    }

    public function test_un_superadmin_no_puede_borrar_su_ultima_passkey(): void
    {
        $user = $this->superadmin();
        $passkey = $this->passkeyFor($user);

        Livewire::actingAs($user)
            ->test(PasskeysManager::class)
            ->call('deletePasskey', $passkey->id);

        $this->assertDatabaseHas('passkeys', ['id' => $passkey->id]);
    }

    public function test_puede_borrar_una_passkey_si_le_queda_otra(): void
    {
        $user = $this->superadmin();
        $this->passkeyFor($user, 'Notebook');
        $celular = $this->passkeyFor($user, 'Celular');

        Livewire::actingAs($user)
            ->test(PasskeysManager::class)
            ->call('deletePasskey', $celular->id);

        $this->assertDatabaseMissing('passkeys', ['id' => $celular->id]);
        $this->assertDatabaseCount('passkeys', 1);
    }

    public function test_el_panel_tenant_no_exige_passkey_y_usuario_gestiona_las_suyas(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $this->actingAs($user)->get('/tenant')->assertOk();

        $this->actingAs($user)
            ->get('/tenant/security')
            ->assertOk()
            ->assertSee('Agregar passkey');
    }

    public function test_las_opciones_de_autenticacion_usan_el_host_de_la_app(): void
    {
        $response = $this->get('/passkeys/authentication-options');

        $response->assertOk();

        $options = json_decode((string) $response->getContent(), true);

        // PASSKEYS_RP_ID pisa el host de APP_URL (QA detrás del túnel); sin override, el host de APP_URL.
        // getenv y no env(): larastan prohibe env() fuera de config/.
        $expectedRpId = getenv('PASSKEYS_RP_ID') ?: parse_url((string) config('app.url'), PHP_URL_HOST);

        $this->assertSame($expectedRpId, $options['rpId']);
        $this->assertNotEmpty($options['challenge']);
    }

    public function test_el_rp_id_sale_de_la_config_de_passkeys(): void
    {
        config(['passkeys.relying_party.id' => 'qa.example.com']);

        $response = $this->get('/passkeys/authentication-options');

        $response->assertOk();

        $options = json_decode((string) $response->getContent(), true);

        $this->assertSame('qa.example.com', $options['rpId']);
    }

    public function test_una_aserción_sin_opciones_en_sesion_no_loguea_a_nadie(): void
    {
        $this->post('/passkeys/authenticate', [
            'start_authentication_response' => json_encode(['id' => 'x', 'type' => 'public-key']),
        ])->assertRedirect();

        $this->assertGuest();
    }

    public function test_el_login_ofrece_entrar_con_passkey_en_los_dos_paneles(): void
    {
        foreach (['/superadmin/login', '/tenant/login'] as $url) {
            $response = $this->get($url);

            $response->assertOk()->assertSee('Entrar con passkey');

            // El entry de Vite presente: sin startAuthentication en el navegador el botón no hace nada.
            $this->assertMatchesRegularExpression(
                '/build\/assets\/passkeys-[^"]+\.js/',
                (string) $response->getContent(),
            );
        }
    }

    public function test_comando_passkeys_list_muestra_las_passkeys_del_usuario(): void
    {
        $user = $this->superadmin();
        $this->passkeyFor($user, 'Llave YubiKey');

        $this->artisan('passkeys:list', ['email' => $user->email])
            ->expectsOutputToContain('Llave YubiKey')
            ->assertSuccessful();
    }

    public function test_comando_passkeys_reset_borra_las_passkeys_del_usuario(): void
    {
        $user = $this->superadmin();
        $this->passkeyFor($user);

        $this->artisan('passkeys:reset', ['email' => $user->email, '--force' => true])
            ->assertSuccessful();

        $this->assertDatabaseCount('passkeys', 0);

        // Sin passkeys, el próximo login con contraseña obliga a registrar una nueva.
        $this->actingAs($user)
            ->get('/superadmin')
            ->assertRedirect(SuperadminSecurity::getUrl(panel: 'superadmin'));
    }

    public function test_comando_passkeys_list_avisa_si_el_usuario_no_existe(): void
    {
        $this->artisan('passkeys:list', ['email' => 'nadie@example.com'])
            ->expectsOutputToContain('No existe')
            ->assertFailed();
    }
}
