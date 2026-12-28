<?php

namespace Tests\Feature;

use App\Filament\Tenant\Resources\IndoorResource\Pages\CreateIndoor;
use App\Filament\Tenant\Resources\IndoorResource\Pages\ListIndoors;
use App\Filament\Tenant\Resources\IndoorResource\Pages\ViewIndoor;
use App\Models\CropPlan;
use App\Models\Indoor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El formulario de un lugar de cultivo (IndoorResource) al crear un espacio al aire libre:
 * pide el código postal, no exige las medidas de un indoor y guarda el tipo elegido.
 */
class EspacioExteriorFormTest extends TestCase
{
    use RefreshDatabase;

    private function entorno(): array
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Grupo Exterior',
            'email' => 'exterior@test.local',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $userId = DB::table('users')->insertGetId([
            'name' => 'Cultivador',
            'email' => 'cultivador@test.local',
            'password' => bcrypt('password'),
            'tenant_id' => $tenantId,
            'email_verified_at' => now(),
            'force_password_change' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $plan = array_fill_keys(
            array_diff(Schema::getColumnListing('crop_plans'), ['id', 'tenant_id', 'name', 'created_at', 'updated_at', 'deleted_at']),
            1
        );
        $planId = DB::table('crop_plans')->insertGetId($plan + [
            'name' => 'Plan',
            'tenant_id' => $tenantId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return compact('tenantId', 'userId', 'planId');
    }

    public function test_un_balcon_sin_codigo_postal_no_se_puede_guardar(): void
    {
        ['tenantId' => $tenantId, 'userId' => $userId, 'planId' => $planId] = $this->entorno();

        $this->actingAs(User::find($userId));

        Livewire::test(CreateIndoor::class)
            ->fillForm([
                'name' => 'Balcón 1',
                'type' => 'balcony',
                'crop_plan_id' => $planId,
            ])
            ->call('create')
            ->assertHasFormErrors(['postal_code' => 'required']);

        $this->assertSame(0, Indoor::withoutGlobalScopes()->where('tenant_id', $tenantId)->count());
    }

    public function test_un_balcon_se_guarda_sin_medidas_y_con_su_tipo(): void
    {
        ['tenantId' => $tenantId, 'userId' => $userId, 'planId' => $planId] = $this->entorno();

        $this->actingAs(User::find($userId));

        Livewire::test(CreateIndoor::class)
            ->fillForm([
                'name' => 'Balcón 1',
                'type' => 'balcony',
                'postal_code' => '1425',
                'sun_exposure' => 'full_sun',
                'crop_plan_id' => $planId,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $indoor = Indoor::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('name', 'Balcón 1')->firstOrFail();

        $this->assertSame('balcony', $indoor->type);
        $this->assertSame('1425', $indoor->postal_code);
        $this->assertSame('full_sun', $indoor->sun_exposure);
        $this->assertNull($indoor->large);
        $this->assertNull($indoor->width);
        $this->assertNull($indoor->height);
    }

    public function test_la_lista_muestra_el_balcon_con_su_tipo_y_condiciones(): void
    {
        ['tenantId' => $tenantId, 'userId' => $userId] = $this->entorno();

        $balcon = Indoor::withoutGlobalScopes()->create([
            'name' => 'Balcón Norte',
            'type' => 'balcony',
            'postal_code' => '1425',
            'sun_exposure' => 'full_sun',
            'tenant_id' => $tenantId,
        ]);

        $this->actingAs(User::find($userId));

        Livewire::test(ListIndoors::class)
            ->assertCanSeeTableRecords([$balcon])
            ->assertSee('Balcón Norte')
            ->assertSee('Balcón')
            ->assertSee('Pleno sol')
            ->assertSee('1425');
    }

    public function test_un_indoor_sigue_pidiendo_las_medidas(): void
    {
        ['tenantId' => $tenantId, 'userId' => $userId, 'planId' => $planId] = $this->entorno();

        $this->actingAs(User::find($userId));

        Livewire::test(CreateIndoor::class)
            ->fillForm([
                'name' => 'Carpa 1',
                'type' => 'indoor',
                'crop_plan_id' => $planId,
            ])
            ->call('create')
            ->assertHasFormErrors(['large' => 'required', 'width' => 'required', 'height' => 'required']);

        $this->assertSame(0, Indoor::withoutGlobalScopes()->where('tenant_id', $tenantId)->count());
    }

    public function test_la_ficha_del_balcon_muestra_tipo_sol_y_cp_sin_equipamiento(): void
    {
        ['tenantId' => $tenantId, 'userId' => $userId] = $this->entorno();

        $balcon = Indoor::withoutGlobalScopes()->create([
            'name' => 'Balcón Ficha',
            'type' => 'balcony',
            'postal_code' => '1425',
            'sun_exposure' => 'full_sun',
            'tenant_id' => $tenantId,
        ]);

        $this->actingAs(User::find($userId));

        Livewire::test(ViewIndoor::class, ['record' => $balcon->getKey()])
            ->assertSee('Balcón Ficha')
            ->assertSee('Balcón')
            ->assertSee('Pleno sol (+6 h)')
            ->assertSee('CP 1425')
            ->assertSee('Sin plan de cultivo')
            ->assertDontSee('Equipamiento')
            ->assertDontSee('Sin iluminación cargada');
    }

    public function test_la_ficha_del_indoor_muestra_el_equipamiento(): void
    {
        ['tenantId' => $tenantId, 'userId' => $userId, 'planId' => $planId] = $this->entorno();

        $carpa = Indoor::withoutGlobalScopes()->create([
            'name' => 'Carpa Ficha',
            'type' => 'indoor',
            'large' => 100,
            'width' => 100,
            'height' => 200,
            'crop_plan_id' => $planId,
            'lamps' => [['power' => 240, 'technology' => 'led', 'coverage_area' => 1.44]],
            'fans' => [['inches' => 6]],
            'hygometer' => true,
            'peak_quantity' => 4,
            'times_a_day' => 3,
            'tenant_id' => $tenantId,
        ]);

        $this->actingAs(User::find($userId));

        Livewire::test(ViewIndoor::class, ['record' => $carpa->getKey()])
            ->assertSee('Carpa Ficha')
            ->assertSee('Equipamiento')
            ->assertSee('240W LED')
            ->assertSee('100 × 100 × 200 cm')
            ->assertSee('Higrómetro')
            ->assertSee('4 picos por planta')
            ->assertSee('3 veces al día')
            ->assertDontSee('Sin plan de cultivo');
    }

    public function test_un_balcon_puede_usar_un_plan_de_cultivo_global(): void
    {
        ['tenantId' => $tenantId, 'userId' => $userId] = $this->entorno();

        $globalId = DB::table('crop_plans')->insertGetId(
            array_fill_keys(
                array_diff(Schema::getColumnListing('crop_plans'), ['id', 'tenant_id', 'name', 'created_at', 'updated_at', 'deleted_at']),
                1
            ) + [
                'name' => 'Plan global',
                'tenant_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $this->actingAs(User::find($userId));

        Livewire::test(CreateIndoor::class)
            ->fillForm([
                'name' => 'Balcón con plan global',
                'type' => 'balcony',
                'postal_code' => '1425',
                'crop_plan_id' => $globalId,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $indoor = Indoor::withoutGlobalScopes()->where('tenant_id', $tenantId)->firstOrFail();
        $this->assertSame($globalId, (int) $indoor->crop_plan_id);
    }

    public function test_el_desplegable_de_planes_muestra_los_globales_y_los_del_tenant(): void
    {
        ['tenantId' => $tenantId, 'userId' => $userId, 'planId' => $planPropio] = $this->entorno();

        $columnas = array_diff(
            Schema::getColumnListing('crop_plans'),
            ['id', 'tenant_id', 'name', 'created_at', 'updated_at', 'deleted_at']
        );

        $globalId = DB::table('crop_plans')->insertGetId(
            array_fill_keys($columnas, 1) + [
                'name' => 'Plan global',
                'tenant_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $otroTenant = DB::table('tenants')->insertGetId([
            'name' => 'Otro grupo',
            'email' => 'otro@test.local',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ajenoId = DB::table('crop_plans')->insertGetId(
            array_fill_keys($columnas, 1) + [
                'name' => 'Plan ajeno',
                'tenant_id' => $otroTenant,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $this->actingAs(User::find($userId));

        $ids = CropPlan::query()->pluck('id')->all();

        $this->assertContains($planPropio, $ids);
        $this->assertContains($globalId, $ids);
        $this->assertNotContains($ajenoId, $ids);
    }
}
