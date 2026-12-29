<?php

namespace Tests\Feature;

use App\Services\Weather\WeatherService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Clima por código postal: geocoding (Nominatim) + pronóstico (Open-Meteo), armado de
 * días/amanecer/atardecer/horas de luz y alertas deterministas. Todo con Http::fake():
 * ningún test sale a la red.
 */
class WeatherServiceTest extends TestCase
{
    private function habilitarClima(): void
    {
        config(['services.weather.enabled' => true]);
    }

    private function respuestaGeocoding(): array
    {
        return [[
            'lat' => '-34.5862734',
            'lon' => '-58.4149432',
            'display_name' => '1425, Palermo, Buenos Aires, Argentina',
            'address' => [
                'postcode' => '1425',
                'suburb' => 'Palermo',
                'city' => 'Buenos Aires',
                'state' => 'Ciudad Autónoma de Buenos Aires',
                'country_code' => 'ar',
            ],
        ]];
    }

    private function respuestaPronostico(): array
    {
        return [
            'current' => [
                'temperature_2m' => 26.3,
                'wind_speed_10m' => 12.3,
                'wind_gusts_10m' => 30.0,
                'weather_code' => 0,
            ],
            'daily' => [
                'time' => ['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31'],
                'sunrise' => ['2026-12-28T05:41', '2026-12-29T05:41', '2026-12-30T05:42', '2026-12-31T05:43'],
                'sunset' => ['2026-12-28T20:08', '2026-12-29T20:09', '2026-12-30T20:09', '2026-12-31T20:09'],
                'daylight_duration' => [52042.27, 52018.73, 51991.66, 51961.17],
                'precipitation_sum' => [0.0, 0.0, 13.0, 0.0],
                'precipitation_probability_max' => [0, 2, 76, 2],
                'wind_speed_10m_max' => [18.1, 17.6, 24.6, 12.4],
                'wind_gusts_10m_max' => [42.8, 43.9, 60.8, 34.6],
                'temperature_2m_min' => [19.1, 21.9, 15.0, 12.6],
                'temperature_2m_max' => [28.9, 31.1, 28.2, 23.9],
                'weather_code' => [3, 2, 95, 0],
            ],
        ];
    }

    private function fakeClima(): void
    {
        Http::fake([
            'https://nominatim.openstreetmap.org/*' => Http::response($this->respuestaGeocoding(), 200),
            'https://api.open-meteo.com/*' => Http::response($this->respuestaPronostico(), 200),
        ]);
    }

    public function test_arma_el_clima_con_lugar_sol_y_alertas(): void
    {
        $this->habilitarClima();
        $this->fakeClima();

        $clima = app(WeatherService::class)->forPostalCode('1425');

        $this->assertNotNull($clima);
        $this->assertSame('1425', $clima['postal_code']);
        $this->assertSame('Palermo, Buenos Aires', $clima['place']);
        $this->assertSame(26.3, $clima['current']['temperature']);
        $this->assertSame('Despejado', $clima['current']['condition']);

        $this->assertSame('05:41', $clima['sun']['sunrise']);
        $this->assertSame('20:08', $clima['sun']['sunset']);
        $this->assertSame(867, $clima['sun']['daylight_minutes']);

        $this->assertCount(4, $clima['days']);
        $this->assertSame('Hoy', $clima['days'][0]['label']);
        $this->assertSame('Mañana', $clima['days'][1]['label']);
        $this->assertSame(13.0, $clima['days'][2]['rain_mm']);
        $this->assertSame(76, $clima['days'][2]['rain_prob']);

        $tipos = array_column($clima['alerts'], 'type');
        $this->assertContains('wind', $tipos);
        $this->assertContains('rain', $tipos);

        $viento = collect($clima['alerts'])->firstWhere('type', 'wind');
        $this->assertStringContainsString('ráfagas 60.8 km/h', $viento['detail']);

        $lluvia = collect($clima['alerts'])->firstWhere('type', 'rain');
        $this->assertStringContainsString('13 mm (probabilidad 76%)', $lluvia['detail']);
    }

    public function test_cachea_geocoding_y_pronostico_entre_llamadas(): void
    {
        $this->habilitarClima();
        $this->fakeClima();

        $service = app(WeatherService::class);
        $service->forPostalCode('1425');

        // Otra instancia (otro request) toma el resultado de cache, no vuelve a pedir.
        (new WeatherService())->forPostalCode('1425');

        Http::assertSentCount(2);
    }

    public function test_un_codigo_postal_invalido_no_consulta_servicios(): void
    {
        $this->habilitarClima();
        $this->fakeClima();

        $service = app(WeatherService::class);

        $this->assertNull($service->forPostalCode(null));
        $this->assertNull($service->forPostalCode(''));
        $this->assertNull($service->forPostalCode('--'));
        $this->assertNull($service->forPostalCode('un codigo postal demasiado largo'));

        Http::assertNothingSent();
    }

    public function test_si_el_servicio_falla_devuelve_null_y_no_reintenta_enseguida(): void
    {
        $this->habilitarClima();
        Http::fake([
            'https://nominatim.openstreetmap.org/*' => Http::response([], 500),
            'https://api.open-meteo.com/*' => Http::response([], 500),
        ]);

        $service = app(WeatherService::class);

        $this->assertNull($service->forPostalCode('1425'));
        // Segundo intento (otra instancia): fallo cacheado 10 minutos, no vuelve a salir.
        $this->assertNull((new WeatherService())->forPostalCode('1425'));

        Http::assertSentCount(1);
    }

    public function test_deshabilitado_no_hace_ningun_pedido(): void
    {
        config(['services.weather.enabled' => false]);
        $this->fakeClima();

        $this->assertNull(app(WeatherService::class)->forPostalCode('1425'));

        Http::assertNothingSent();
    }

    public function test_alerta_de_posible_helada_cuando_la_minima_es_baja(): void
    {
        $this->habilitarClima();
        $pronostico = $this->respuestaPronostico();
        $pronostico['daily']['temperature_2m_min'] = [19.1, 2.0, 15.0, 12.6];
        $pronostico['daily']['precipitation_sum'] = [0.0, 0.0, 0.0, 0.0];
        $pronostico['daily']['wind_gusts_10m_max'] = [20.0, 20.0, 20.0, 20.0];
        $pronostico['daily']['wind_speed_10m_max'] = [10.0, 10.0, 10.0, 10.0];

        Http::fake([
            'https://nominatim.openstreetmap.org/*' => Http::response($this->respuestaGeocoding(), 200),
            'https://api.open-meteo.com/*' => Http::response($pronostico, 200),
        ]);

        $clima = app(WeatherService::class)->forPostalCode('1425');

        $helada = collect($clima['alerts'] ?? [])->firstWhere('type', 'cold');
        $this->assertNotNull($helada);
        $this->assertStringContainsString('mínima de 2 °C', $helada['detail']);
    }
}
