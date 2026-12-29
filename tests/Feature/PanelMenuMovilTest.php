<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Menú lateral del panel en el celular.
 *
 * Filament persiste el estado del sidebar en localStorage y en móvil no trae botón para
 * cerrarlo (el de Filament es sólo de escritorio): sin el arreglo, una vez abierto quedaba
 * tapando la pantalla en cada carga y no se llegaba a los botones del dashboard.
 */
class PanelMenuMovilTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(): User
    {
        $tenant = Tenant::factory()->create();

        return User::factory()->create(['tenant_id' => $tenant->id]);
    }

    public function test_el_menu_en_el_celular_arranca_cerrado_y_se_cierra_tocando_afuera(): void
    {
        $html = (string) $this->actingAs($this->usuario())->get('/tenant')->assertOk()->getContent();

        // En pantallas chicas el store de Alpine arranca cerrado aunque haya quedado abierto
        // persistido en el celular.
        $this->assertStringContainsString('if (window.innerWidth < 1024) { localStorage.setItem("isOpen", "false"); }', $html);
        // El menú abierto se cierra tocando afuera (el fondo), sin botón extra en el menú.
        $this->assertStringContainsString('$store.sidebar.close()', $html);
        $this->assertStringNotContainsString('Cerrar menú', $html);
    }
}
