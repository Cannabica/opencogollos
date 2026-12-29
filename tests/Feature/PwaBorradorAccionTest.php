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
}
