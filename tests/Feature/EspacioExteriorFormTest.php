<?php

namespace Tests\Feature;

use App\Filament\Tenant\Resources\IndoorResource\Pages\CreateIndoor;
use App\Filament\Tenant\Resources\IndoorResource\Pages\ListIndoors;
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
}
