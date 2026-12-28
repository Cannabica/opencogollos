<?php

namespace Tests\Feature;

use App\Models\Indoor;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Un indoor puede ser un espacio al aire libre (balcón, terraza, exterior).
 *
 * Lo que se guarda para poder acompañar el cultivo exterior sin sensores: el tipo de espacio,
 * el código postal (para el clima de la zona) y la exposición solar. Los registros viejos
 * siguen siendo 'indoor' por el default de la columna.
 */
class EspaciosExterioresTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(): Tenant
    {
        return Tenant::factory()->create(['name' => 'GRUPO-EXTERIOR', 'active' => true]);
    }

    public function test_un_espacio_creado_sin_tipo_es_indoor(): void
    {
        $indoor = Indoor::create([
            'name' => 'CARPA-1',
            'large' => 100, 'width' => 100, 'height' => 200,
            'tenant_id' => $this->tenant()->id,
        ]);

        $indoor->refresh();

        $this->assertSame('indoor', $indoor->type);
        $this->assertFalse($indoor->isOutdoor());
        $this->assertSame('Interior', $indoor->typeLabel());
        $this->assertNull($indoor->sunExposureLabel());
    }

    public function test_un_balcon_guarda_tipo_codigo_postal_y_exposicion_solar(): void
    {
        $indoor = Indoor::create([
            'name' => 'BALCON-1',
            'type' => 'balcony',
            'postal_code' => '1425',
            'sun_exposure' => 'full_sun',
            'tenant_id' => $this->tenant()->id,
        ]);

        $indoor->refresh();

        $this->assertTrue($indoor->isOutdoor());
        $this->assertSame('Balcón', $indoor->typeLabel());
        $this->assertSame('1425', $indoor->postal_code);
        $this->assertSame('Pleno sol (+6 h)', $indoor->sunExposureLabel());
    }

    public function test_un_espacio_al_aire_libre_puede_no_tener_medidas(): void
    {
        $indoor = Indoor::create([
            'name' => 'PATIO-1',
            'type' => 'outdoor',
            'postal_code' => '2000',
            'sun_exposure' => 'partial_shade',
            'tenant_id' => $this->tenant()->id,
        ]);

        $indoor->refresh();

        $this->assertNull($indoor->large);
        $this->assertSame('Exterior / tierra firme', $indoor->typeLabel());
        $this->assertSame('Media sombra (3 a 6 h)', $indoor->sunExposureLabel());
    }

    public function test_un_tipo_o_exposicion_desconocidos_se_muestran_tal_cual(): void
    {
        $indoor = Indoor::create([
            'name' => 'RARO-1',
            'type' => 'invernadero',
            'postal_code' => '1425',
            'sun_exposure' => 'artificial',
            'tenant_id' => $this->tenant()->id,
        ]);

        $indoor->refresh();

        $this->assertTrue($indoor->isOutdoor());
        $this->assertSame('invernadero', $indoor->typeLabel());
        $this->assertSame('artificial', $indoor->sunExposureLabel());
    }
}
