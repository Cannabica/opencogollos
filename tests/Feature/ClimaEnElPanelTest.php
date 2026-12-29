<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Tenant\Resources\ActionsResource\Pages\CreateActions;
use App\Filament\Tenant\Resources\IndoorResource\Pages\ViewIndoor;
use App\Models\ActionType;
use App\Models\Indoor;
use App\Models\Plant;
use App\Models\Seed;
use App\Models\Tenant;
use App\Models\User;
use App\Utilities\PlantActions\RegisterApplication;
use App\Utilities\PlantActions\RegisterIrrigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\FakeClima;
use Tests\TestCase;

/**
 * Clima por código postal en el panel: ficha del lugar (detalle), dashboard y carga de
 * acciones (riego / aplicación / lavado con jabón potásico / trasplante). Sin CP no se
 * muestra nada; con CP sale clima, amanecer/atardecer, horas de luz, alertas y consejos.
 */
class ClimaEnElPanelTest extends TestCase
{
    use FakeClima;
    use RefreshDatabase;

    private function entorno(string $tipo = 'balcony', ?string $postalCode = '1425'): array
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $indoor = Indoor::create([
            'name' => 'Balcón Norte',
            'type' => $tipo,
            'postal_code' => $postalCode,
            'sun_exposure' => 'full_sun',
            'tenant_id' => $tenant->id,
        ]);

        return compact('tenant', 'user', 'indoor');
    }

    public function test_la_ficha_del_lugar_muestra_clima_sol_y_alertas(): void
    {
        $this->habilitarClimaFake();
        ['user' => $user, 'indoor' => $indoor] = $this->entorno();
        $this->actingAs($user);

        Livewire::test(ViewIndoor::class, ['record' => $indoor->getKey()])
            ->assertSee('Clima')
            ->assertSee('Clima ahora')
            ->assertSee('Palermo, Buenos Aires')
            ->assertSee('Despejado')
            ->assertSee('Amanecer 05:41')
            ->assertSee('Atardecer 20:08')
            ->assertSee('14 h 27 min de luz')
            ->assertSee('Viento fuerte')
            ->assertSee('ráfagas 60.8 km/h')
            ->assertSee('Lluvia prevista')
            ->assertSee('13 mm (probabilidad 76%)')
            ->assertSee('Próximos días');
    }

    public function test_un_lugar_sin_codigo_postal_no_muestra_clima(): void
    {
        $this->habilitarClimaFake();
        // Indoor común sin CP: tampoco hay clima (aunque el fixture esté habilitado).
        ['user' => $user, 'indoor' => $indoor] = $this->entorno('indoor', null);
        $this->actingAs($user);

        Livewire::test(ViewIndoor::class, ['record' => $indoor->getKey()])
            ->assertDontSee('Clima ahora')
            ->assertDontSee('Sol y horas de luz');
    }

    public function test_el_dashboard_muestra_clima_alertas_y_luz_del_lugar_con_cp(): void
    {
        $this->habilitarClimaFake();
        ['user' => $user, 'tenant' => $tenant, 'indoor' => $indoor] = $this->entorno();

        $seed = Seed::create([
            'name' => 'Auto', 'tenant_id' => $tenant->id, 'seed_type' => 'auto',
            'flowering_time' => 60, 'ratio_thc' => 20, 'ratio_cbd' => 1,
        ]);
        Plant::create([
            'name' => 'Planta Balcón', 'seed_id' => $seed->id, 'indoor_id' => $indoor->id,
            'state' => 'Vegetativa', 'flowerpot' => '11L', 'capacity' => 11,
        ]);

        $this->actingAs($user);

        Livewire::test(Dashboard::class)
            ->assertSee('Balcón Norte')
            ->assertSee('Palermo, Buenos Aires')
            ->assertSee('Amanecer 05:41')
            ->assertSee('14 h 27 min de luz')
            ->assertSee('Viento fuerte')
            ->assertSee('Lluvia prevista')
            ->assertSee('Pleno sol (+6 h)');
    }

    public function test_el_dashboard_no_muestra_clima_si_el_lugar_no_tiene_cp(): void
    {
        $this->habilitarClimaFake();
        ['user' => $user] = $this->entorno('indoor', null);
        $this->actingAs($user);

        Livewire::test(Dashboard::class)
            ->assertDontSee('Palermo, Buenos Aires')
            ->assertDontSee('Amanecer 05:41');
    }

    public function test_carga_de_aplicacion_o_lavado_con_jabon_muestra_clima_y_consejos(): void
    {
        $this->habilitarClimaFake();
        ['user' => $user, 'tenant' => $tenant, 'indoor' => $indoor] = $this->entorno();

        $seed = Seed::create([
            'name' => 'Auto', 'tenant_id' => $tenant->id, 'seed_type' => 'auto',
            'flowering_time' => 60, 'ratio_thc' => 20, 'ratio_cbd' => 1,
        ]);
        $plant = Plant::create([
            'name' => 'Planta Balcón', 'seed_id' => $seed->id, 'indoor_id' => $indoor->id,
            'state' => 'Vegetativa', 'flowerpot' => '11L', 'capacity' => 11,
        ]);

        $tipo = new ActionType();
        $tipo->id = 3;
        $tipo->name = 'Aplicación';
        $tipo->action_class = RegisterApplication::class;
        $tipo->save();

        $this->actingAs($user);

        Livewire::test(CreateActions::class)
            ->fillForm([
                'action_type_id' => 3,
                'action_date' => now()->toDateString(),
                'indoor_id' => $indoor->id,
                'plants' => [$plant->id],
                'data.product_application.application_type' => 'soap',
            ])
            ->assertSee('Clima del lugar')
            ->assertSee('Palermo, Buenos Aires')
            ->assertSee('Amanecer 05:41')
            ->assertSee('Clima y la acción')
            ->assertSee('Lavado con jabón potásico')
            ->assertSee('Evitá aplicar o lavar con jabón potásico con viento fuerte')
            ->assertSee('La lluvia puede lavar el producto aplicado');
    }

    public function test_carga_de_riego_muestra_clima_y_consejo_de_lluvia(): void
    {
        $this->habilitarClimaFake();
        ['user' => $user, 'tenant' => $tenant, 'indoor' => $indoor] = $this->entorno();

        $seed = Seed::create([
            'name' => 'Auto', 'tenant_id' => $tenant->id, 'seed_type' => 'auto',
            'flowering_time' => 60, 'ratio_thc' => 20, 'ratio_cbd' => 1,
        ]);
        $plant = Plant::create([
            'name' => 'Planta Balcón', 'seed_id' => $seed->id, 'indoor_id' => $indoor->id,
            'state' => 'Vegetativa', 'flowerpot' => '11L', 'capacity' => 11,
        ]);

        $tipo = new ActionType();
        $tipo->id = 1;
        $tipo->name = 'Riego';
        $tipo->action_class = RegisterIrrigation::class;
        $tipo->save();

        $this->actingAs($user);

        Livewire::test(CreateActions::class)
            ->fillForm([
                'action_type_id' => 1,
                'action_date' => now()->toDateString(),
                'indoor_id' => $indoor->id,
                'plants' => [$plant->id],
                'data.irrigation.irrigation_type' => 'liters',
            ])
            ->assertSee('Clima y la acción')
            ->assertSee('Podés ajustar el riego');
    }

    public function test_carga_de_accion_sin_cp_en_el_lugar_no_muestra_clima(): void
    {
        $this->habilitarClimaFake();
        ['user' => $user, 'tenant' => $tenant, 'indoor' => $indoor] = $this->entorno('indoor', null);

        $seed = Seed::create([
            'name' => 'Auto', 'tenant_id' => $tenant->id, 'seed_type' => 'auto',
            'flowering_time' => 60, 'ratio_thc' => 20, 'ratio_cbd' => 1,
        ]);
        $plant = Plant::create([
            'name' => 'Planta Indoor', 'seed_id' => $seed->id, 'indoor_id' => $indoor->id,
            'state' => 'Vegetativa', 'flowerpot' => '11L', 'capacity' => 11,
        ]);

        $tipo = new ActionType();
        $tipo->id = 1;
        $tipo->name = 'Riego';
        $tipo->action_class = RegisterIrrigation::class;
        $tipo->save();

        $this->actingAs($user);

        Livewire::test(CreateActions::class)
            ->fillForm([
                'action_type_id' => 1,
                'action_date' => now()->toDateString(),
                'indoor_id' => $indoor->id,
                'plants' => [$plant->id],
            ])
            ->assertDontSee('Clima del lugar')
            ->assertDontSee('Clima y la acción');
    }
}
