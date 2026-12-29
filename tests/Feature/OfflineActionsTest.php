<?php

namespace Tests\Feature;

use App\Models\Action;
use App\Models\ActionType;
use App\Models\Indoor;
use App\Models\Plant;
use App\Models\Seed;
use App\Models\Tenant;
use App\Models\User;
use App\Utilities\PlantActions\RegisterIrrigation;
use App\Utilities\PlantActions\RegisterState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Acciones cargadas sin conexión (PWA Fase 3 punto 15).
 *
 * La pantalla /offline/accion arma la acción con el catálogo que guardó en el celular y la
 * deja en una cola; cuando vuelve la red el navegador la manda a POST /offline/acciones.
 * Acá se prueba el lado servidor: el catálogo es sólo del grupo que pregunta, la acción se
 * crea igual que desde el panel (mismo servicio y mismo trigger) y lo que no corresponde al
 * grupo o está incompleto se rechaza sin ensuciar la base.
 */
class OfflineActionsTest extends TestCase
{
    use RefreshDatabase;

    private function grupo(): array
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $indoor = Indoor::create([
            'name' => 'Sala Flora',
            'type' => 'indoor',
            'tenant_id' => $tenant->id,
        ]);

        $seed = Seed::create([
            'name' => 'Auto',
            'tenant_id' => $tenant->id,
            'seed_type' => 'auto',
            'flowering_time' => 60,
            'ratio_thc' => 20,
            'ratio_cbd' => 1,
        ]);

        $viva = Plant::create([
            'name' => 'Ak 47',
            'seed_id' => $seed->id,
            'indoor_id' => $indoor->id,
            'state' => 'Etapa Vegetativa',
            'flowerpot' => 'Geotextiles',
            'capacity' => 10,
        ]);

        $muerta = Plant::create([
            'name' => 'Blue Dream',
            'seed_id' => $seed->id,
            'indoor_id' => $indoor->id,
            'state' => 'muerta',
            'flowerpot' => 'Geotextiles',
            'capacity' => 10,
        ]);

        $riego = ActionType::create([
            'name' => 'Registrar Riego',
            'action_class' => RegisterIrrigation::class,
        ]);

        return compact('tenant', 'user', 'indoor', 'viva', 'muerta', 'riego');
    }

    public function test_el_catalogo_trae_los_lugares_plantas_vivas_y_tipos_del_grupo(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'indoor' => $indoor, 'viva' => $viva, 'muerta' => $muerta] = $this->grupo();

        $otro = Tenant::factory()->create();
        $ajeno = Indoor::create(['name' => 'Galpón ajeno', 'type' => 'indoor', 'tenant_id' => $otro->id]);
        $seedAjeno = Seed::create([
            'name' => 'Ajena', 'tenant_id' => $otro->id, 'seed_type' => 'auto',
            'flowering_time' => 60, 'ratio_thc' => 20, 'ratio_cbd' => 1,
        ]);
        Plant::create(['name' => 'Ajena', 'seed_id' => $seedAjeno->id, 'indoor_id' => $ajeno->id, 'state' => 'Etapa Vegetativa', 'flowerpot' => '11L', 'capacity' => 11]);

        $res = $this->actingAs($user)->getJson('/offline/catalogo')->assertOk();
        $json = $res->json();

        $this->assertSame(['Sala Flora'], array_column($json['indoor'], 'name'));
        $this->assertSame([$viva->id], array_column($json['plantas'][(string) $indoor->id], 'id'));
        $this->assertArrayNotHasKey((string) $ajeno->id, $json['plantas']);
        $this->assertArrayHasKey('riegos', $json['reglas']);
        $this->assertNotEmpty($json['tipos']);
    }

    public function test_el_catalogo_pide_sesion(): void
    {
        $this->getJson('/offline/catalogo')->assertUnauthorized();
    }

    public function test_crea_una_accion_de_riego_cargada_sin_conexion(): void
    {
        ['user' => $user, 'indoor' => $indoor, 'viva' => $viva, 'riego' => $riego] = $this->grupo();

        $res = $this->actingAs($user)->postJson('/offline/acciones', [
            'clave' => 'accion-sin-red-1',
            'datos' => [
                'action_date' => '2026-12-29',
                'indoor_id' => (string) $indoor->id,
                'action_type_id' => (string) $riego->id,
                'plants' => [(string) $viva->id],
                'data' => [
                    'irrigation' => ['irrigation_type' => 'liters', 'liters' => '2.5'],
                ],
            ],
        ])->assertOk();

        $this->assertTrue($res->json('ok'));

        $accion = Action::findOrFail($res->json('id'));
        $this->assertSame((int) $indoor->id, (int) $accion->indoor_id);
        $this->assertSame((int) $riego->id, (int) $accion->action_type_id);
        $this->assertSame([$viva->id], $accion->plants->pluck('id')->all());
        $this->assertSame('2026-12-29', substr((string) $accion->action_date, 0, 10));
    }

    public function test_la_misma_clave_no_duplica_la_accion(): void
    {
        ['user' => $user, 'indoor' => $indoor, 'viva' => $viva, 'riego' => $riego] = $this->grupo();

        $payload = [
            'clave' => 'misma-clave',
            'datos' => [
                'action_date' => '2026-12-29',
                'indoor_id' => $indoor->id,
                'action_type_id' => $riego->id,
                'plants' => [$viva->id],
                'data' => ['irrigation' => ['irrigation_type' => 'timer', 'timer' => 20]],
            ],
        ];

        $primera = $this->actingAs($user)->postJson('/offline/acciones', $payload)->assertOk()->json();
        $segunda = $this->actingAs($user)->postJson('/offline/acciones', $payload)->assertOk()->json();

        $this->assertSame($primera['id'], $segunda['id']);
        $this->assertTrue($segunda['duplicada'] ?? false);
        $this->assertSame(1, Action::where('indoor_id', $indoor->id)->count());
    }

    public function test_no_acepta_un_lugar_de_otro_grupo(): void
    {
        ['user' => $user, 'viva' => $viva, 'riego' => $riego] = $this->grupo();

        $otro = Tenant::factory()->create();
        $ajeno = Indoor::create(['name' => 'Galpón ajeno', 'type' => 'indoor', 'tenant_id' => $otro->id]);

        $this->actingAs($user)->postJson('/offline/acciones', [
            'datos' => [
                'action_date' => '2026-12-29',
                'indoor_id' => $ajeno->id,
                'action_type_id' => $riego->id,
                'plants' => [$viva->id],
                'data' => ['irrigation' => ['irrigation_type' => 'liters', 'liters' => 1]],
            ],
        ])->assertForbidden();
    }

    public function test_no_acepta_plantas_de_otro_lugar_ni_muertas(): void
    {
        ['user' => $user, 'indoor' => $indoor, 'viva' => $viva, 'muerta' => $muerta, 'riego' => $riego] = $this->grupo();

        $this->actingAs($user)->postJson('/offline/acciones', [
            'datos' => [
                'action_date' => '2026-12-29',
                'indoor_id' => $indoor->id,
                'action_type_id' => $riego->id,
                'plants' => [$viva->id, $muerta->id],
                'data' => ['irrigation' => ['irrigation_type' => 'liters', 'liters' => 1]],
            ],
        ])->assertStatus(422);
    }

    public function test_rechaza_el_riego_sin_litros_y_la_accion_sin_plantas(): void
    {
        ['user' => $user, 'indoor' => $indoor, 'viva' => $viva, 'riego' => $riego] = $this->grupo();

        $this->actingAs($user)->postJson('/offline/acciones', [
            'datos' => [
                'action_date' => '2026-12-29',
                'indoor_id' => $indoor->id,
                'action_type_id' => $riego->id,
                'plants' => [$viva->id],
                'data' => ['irrigation' => ['irrigation_type' => 'liters', 'liters' => 0]],
            ],
        ])->assertStatus(422);

        $this->actingAs($user)->postJson('/offline/acciones', [
            'datos' => [
                'action_date' => '2026-12-29',
                'indoor_id' => $indoor->id,
                'action_type_id' => $riego->id,
                'plants' => [],
                'data' => ['irrigation' => ['irrigation_type' => 'liters', 'liters' => 2]],
            ],
        ])->assertStatus(422);

        $this->assertSame(0, Action::count());
    }

    public function test_guarda_un_cambio_de_estado(): void
    {
        ['user' => $user, 'indoor' => $indoor, 'viva' => $viva] = $this->grupo();

        $tipo = ActionType::create([
            'name' => 'Registrar Cambio de Estado',
            'action_class' => RegisterState::class,
        ]);

        $res = $this->actingAs($user)->postJson('/offline/acciones', [
            'datos' => [
                'action_date' => '2026-12-30',
                'indoor_id' => $indoor->id,
                'action_type_id' => $tipo->id,
                'plants' => [$viva->id],
                'data' => ['change_state' => ['state' => 'Etapa Floracion']],
            ],
        ])->assertOk();

        $this->assertSame('Etapa Floracion', $viva->fresh()->state);
        $this->assertSame(1, Action::whereKey($res->json('id'))->count());
    }

    public function test_la_pantalla_del_formulario_sin_conexion_se_sirve_sola(): void
    {
        $html = (string) $this->get('/offline/accion')->assertOk()->getContent();

        $this->assertStringContainsString('Crear Acción', $html);
        $this->assertStringContainsString('Guardar y crear otro', $html);
        $this->assertStringContainsString('oi_acciones_pendientes', $html);
        $this->assertStringContainsString('/offline/acciones', $html);
        // Sin build ni Livewire: tiene que dibujarse con red cero.
        $this->assertStringNotContainsString('/build/', $html);
        $this->assertStringNotContainsString('livewire', strtolower($html));
    }

    public function test_la_pantalla_de_sin_conexion_lleva_a_crear_accion(): void
    {
        $html = (string) $this->get('/offline')->assertOk()->getContent();

        $this->assertStringContainsString('/tenant/actions/create', $html);
    }

    public function test_el_service_worker_precachea_el_formulario_y_lo_sirve_en_la_misma_url(): void
    {
        Cache::flush();
        $js = (string) $this->get('/sw.js')->assertOk()->getContent();

        $this->assertStringContainsString('"/offline/accion"', $js);
        // Sin red, «Crear Acción» (la URL de siempre) abre la página del panel que anda
        // offline — con el marco de la app — y si no está, el formulario suelto.
        $this->assertStringContainsString("'/tenant/actions/create': ['/tenant/accion-sin-conexion', OFFLINE_ACTION_URL]", $js);
    }

    public function test_el_panel_lleva_la_cola_de_acciones_sin_conexion(): void
    {
        ['user' => $user] = $this->grupo();

        $html = (string) $this->actingAs($user)->get('/tenant')->assertOk()->getContent();

        $this->assertStringContainsString('oi-offline-cola', $html);
        $this->assertStringContainsString('/offline/acciones', $html);
        $this->assertStringContainsString('oi_acciones_pendientes', $html);
    }

    public function test_el_login_no_lleva_la_cola_de_acciones(): void
    {
        $html = (string) $this->get('/tenant/login')->assertOk()->getContent();

        $this->assertStringNotContainsString('oi-offline-cola', $html);
    }

    public function test_el_formulario_sin_conexion_no_pide_nada_al_servidor_para_dibujarse(): void
    {
        $html = (string) $this->get('/offline/accion')->assertOk()->getContent();

        $this->assertStringContainsString('oi-offline-cola', $html);
        $this->assertStringContainsString('Elegí el lugar', $html);
        $this->assertStringContainsString('oi_acciones_rechazadas', $html);
    }

    public function test_la_pagina_de_crear_accion_sin_conexion_va_dentro_del_panel(): void
    {
        ['user' => $user] = $this->grupo();

        $html = (string) $this->actingAs($user)->get('/tenant/accion-sin-conexion')->assertOk()->getContent();

        // Con el marco de la app: menú lateral y barra superior del panel.
        $this->assertStringContainsString('fi-sidebar', $html);
        $this->assertStringContainsString('fi-topbar', $html);
        $this->assertStringContainsString('Crear Acción', $html);
        $this->assertStringContainsString('oi-accion-offline', $html);
        $this->assertStringContainsString('oi_acciones_pendientes', $html);
        $this->assertStringContainsString('/offline/acciones', $html);
    }

    public function test_la_pagina_sin_conexion_no_aparece_en_el_menu(): void
    {
        ['user' => $user] = $this->grupo();

        $html = (string) $this->actingAs($user)->get('/tenant')->assertOk()->getContent();

        // El script de la cola nombra la URL (para cachearla), pero el menú no la enlaza.
        $this->assertDoesNotMatchRegularExpression('/<a\\b[^>]*accion-sin-conexion/', $html);
    }

    public function test_el_menu_en_el_celular_arranca_cerrado_y_se_puede_cerrar(): void
    {
        ['user' => $user] = $this->grupo();

        $html = (string) $this->actingAs($user)->get('/tenant')->assertOk()->getContent();

        // En pantallas chicas el store de Alpine arranca cerrado aunque haya quedado abierto
        // persistido en el celular (si no, el menú tapa todo y en móvil Filament no trae botón).
        $this->assertStringContainsString('if (window.innerWidth < 1024) { localStorage.setItem("isOpen", "false"); }', $html);
        // El menú abierto se cierra tocando afuera (el fondo), sin botón extra en el menú.
        $this->assertStringContainsString('$store.sidebar.close()', $html);
        $this->assertStringNotContainsString('Cerrar menú', $html);
    }
}
