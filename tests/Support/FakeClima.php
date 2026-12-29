<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Http;

/**
 * Fixture de clima por código postal (Nominatim + Open-Meteo) con Http::fake():
 * 1425 = Palermo, Buenos Aires, 26.3 °C despejado, amanecer 05:41 / atardecer 20:08,
 * viento fuerte (ráfagas 60.8 km/h) y lluvia 13 mm (76%) pasado mañana, en 3 días.
 */
trait FakeClima
{
    protected function habilitarClimaFake(): void
    {
        config(['services.weather.enabled' => true]);

        Http::fake([
            'https://nominatim.openstreetmap.org/*' => Http::response([[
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
            ]], 200),
            'https://api.open-meteo.com/*' => Http::response([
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
            ], 200),
        ]);
    }
}
