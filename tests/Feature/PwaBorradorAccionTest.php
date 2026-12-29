<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PwaBorradorAccionTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_pantalla_de_crear_accion_incluye_el_borrador_offline(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $html = (string) $this->actingAs($user)->get('/tenant/actions/create')->assertOk()->getContent();

        $this->assertStringContainsString('id="oi-borrador-accion"', $html);
        $this->assertStringContainsString('id="oi-borrador-aviso"', $html);
        $this->assertStringContainsString('oi_accion_borrador_', $html);
        // El borrador se muestra oculto por defecto (display:none inline, no el atributo
        // hidden: el style inline le ganaba al [hidden] del navegador).
        $this->assertStringContainsString('display:none', $html);
    }

    public function test_el_borrador_no_se_carga_en_otras_pantallas(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $html = (string) $this->actingAs($user)->get('/tenant')->assertOk()->getContent();

        $this->assertStringNotContainsString('id="oi-borrador-aviso"', $html);
    }

    public function test_el_borrador_no_pisa_el_prellenado_de_repetir_ultimo_riego(): void
    {
        // «Repetir último riego» arma el form por query string (selected_plants y cía): el
        // borrador no tiene que restaurarse ahí ni guardarse si no se tocó nada.
        $blade = (string) file_get_contents(resource_path('views/filament/tenant/pages/partials/borrador-accion.blade.php'));

        $this->assertStringContainsString("has('selected_plants')", $blade);
        $this->assertStringContainsString('conPrellenado', $blade);
        // Base del formulario: recién cuando el estado se aparta de la base se guarda.
        $this->assertStringContainsString('serial === inicial', $blade);
    }
}
