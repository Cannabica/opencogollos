<?php

namespace App\Services\Weather;

use App\Support\ActionText;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Clima por código postal para los lugares de cultivo.
 *
 * - Ubica el código postal con OpenStreetMap/Nominatim (geocoding) y trae el pronóstico
 *   de Open-Meteo: temperatura, viento, lluvia, amanecer/atardecer y horas de luz.
 * - Sin API key. Si un servicio falla o tarda, devuelve null y la app sigue funcionando
 *   sin datos de clima (nunca rompe una pantalla).
 * - Cachea: geocoding por 30 días (las coordenadas de un CP no cambian), pronóstico por
 *   30 minutos, y un fallo por 10 minutos para no insistir contra un servicio caído.
 * - Los umbrales de alerta son heurísticas deterministas y están como constantes:
 *   viento sostenido >= 40 km/h o ráfagas >= 60 km/h, lluvia >= 5 mm o >= 70% de
 *   probabilidad con algo de agua, y mínima <= 3 °C (posible helada).
 */
class WeatherService
{
    public const WIND_ALERT_KMH = 40.0;
    public const WIND_GUSTS_ALERT_KMH = 60.0;
    public const RAIN_ALERT_MM = 5.0;
    public const RAIN_PROB_ALERT = 70;
    public const COLD_ALERT_C = 3.0;

    /** Cuántos días se muestran en el pronóstico. */
    public const FORECAST_DAYS = 4;

    /** @var array<string, array<string, mixed>|null> memo por request */
    private array $memo = [];

    /**
     * @return array<string, mixed>|null null si no hay código postal válido o el clima no está disponible.
     */
    public function forPostalCode(?string $postalCode): ?array
    {
        if (! (bool) config('services.weather.enabled', true)) {
            return null;
        }

        $cp = self::normalizePostalCode($postalCode);
        if ($cp === null) {
            return null;
        }

        if (array_key_exists($cp, $this->memo)) {
            return $this->memo[$cp];
        }

        $place = $this->geocode($cp);
        if ($place === null) {
            return $this->memo[$cp] = null;
        }

        $forecast = $this->forecast($place['latitude'], $place['longitude']);
        if ($forecast === null) {
            return $this->memo[$cp] = null;
        }

        return $this->memo[$cp] = $this->buildWeather($cp, $place, $forecast);
    }

    /** Normaliza el CP: sin espacios ni guiones, en mayúsculas. null si no parece un CP. */
    public static function normalizePostalCode(?string $postalCode): ?string
    {
        $cp = strtoupper(preg_replace('/[\s\-]+/u', '', trim((string) $postalCode)) ?? '');
        if ($cp === '' || ! preg_match('/^[A-Z0-9]{3,12}$/', $cp)) {
            return null;
        }

        return $cp;
    }

    /**
     * @return array{latitude: float, longitude: float, place: string}|null
     */
    private function geocode(string $cp): ?array
    {
        $key = 'weather:geo:'.sha1($cp);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            if (! ($cached['ok'] ?? false)) {
                return null;
            }

            return ['latitude' => (float) $cached['latitude'], 'longitude' => (float) $cached['longitude'], 'place' => (string) $cached['place']];
        }

        $result = $this->fetchGeocode($cp);
        if ($result === null) {
            Cache::put($key, ['ok' => false], now()->addMinutes(10));

            return null;
        }

        Cache::put($key, [
            'ok' => true,
            'latitude' => $result['latitude'],
            'longitude' => $result['longitude'],
            'place' => $result['place'],
        ], now()->addDays((int) config('services.weather.geocode_cache_days', 30)));

        return $result;
    }

    /**
     * @return array{latitude: float, longitude: float, place: string}|null
     */
    private function fetchGeocode(string $cp): ?array
    {
        try {
            $response = Http::withHeaders([
                'User-Agent' => (string) config('services.weather.user_agent', 'OpenIndoor/1.0'),
                'Accept-Language' => 'es',
            ])
                ->timeout((int) config('services.weather.timeout', 4))
                ->connectTimeout(min(3, max(1, (int) config('services.weather.timeout', 4))))
                ->get((string) config('services.weather.geocoding_url'), [
                    'postalcode' => $cp,
                    'country' => 'Argentina',
                    'format' => 'json',
                    'limit' => 1,
                    'addressdetails' => 1,
                ]);

            if (! $response->successful()) {
                return null;
            }

            $data = $response->json();
            if (! is_array($data) || ! isset($data[0]) || ! is_array($data[0])) {
                return null;
            }

            $first = $data[0];
            if (! isset($first['lat'], $first['lon']) || ! is_numeric($first['lat']) || ! is_numeric($first['lon'])) {
                return null;
            }

            return [
                'latitude' => round((float) $first['lat'], 4),
                'longitude' => round((float) $first['lon'], 4),
                'place' => self::placeLabel(is_array($first['address'] ?? null) ? $first['address'] : [], (string) ($first['display_name'] ?? '')),
            ];
        } catch (Throwable $e) {
            Log::warning('WeatherService: fallo el geocoding del código postal', [
                'postal_code' => $cp,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Etiqueta corta del lugar: barrio + localidad ("Palermo, Buenos Aires").
     *
     * @param  array<string, mixed>  $address
     */
    private static function placeLabel(array $address, string $displayName): string
    {
        $neighbourhood = $address['suburb'] ?? $address['neighbourhood'] ?? null;
        $locality = $address['city'] ?? $address['town'] ?? $address['village'] ?? $address['municipality'] ?? $address['county'] ?? $address['state'] ?? null;

        $parts = [];
        foreach ([$neighbourhood, $locality] as $part) {
            if (is_string($part) && trim($part) !== '' && ! in_array(trim($part), $parts, true)) {
                $parts[] = trim($part);
            }
        }

        if ($parts !== []) {
            return ActionText::limit(implode(', ', $parts), 60);
        }

        $fallback = trim((string) strtok($displayName, ','));
        if ($fallback !== '') {
            return ActionText::limit($fallback, 60);
        }

        return $address['postcode'] ?? '';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function forecast(float $latitude, float $longitude): ?array
    {
        $key = 'weather:fc:'.round($latitude, 2).':'.round($longitude, 2);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return ($cached['ok'] ?? false) ? (array) $cached['data'] : null;
        }

        $data = $this->fetchForecast($latitude, $longitude);
        if ($data === null) {
            Cache::put($key, ['ok' => false], now()->addMinutes(10));

            return null;
        }

        Cache::put($key, ['ok' => true, 'data' => $data], now()->addMinutes((int) config('services.weather.cache_minutes', 30)));

        return $data;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchForecast(float $latitude, float $longitude): ?array
    {
        try {
            $response = Http::timeout((int) config('services.weather.timeout', 4))
                ->connectTimeout(min(3, max(1, (int) config('services.weather.timeout', 4))))
                ->get((string) config('services.weather.forecast_url'), [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'current' => 'temperature_2m,wind_speed_10m,wind_gusts_10m,weather_code',
                    'daily' => 'sunrise,sunset,daylight_duration,precipitation_sum,precipitation_probability_max,wind_speed_10m_max,wind_gusts_10m_max,temperature_2m_min,temperature_2m_max,weather_code',
                    'timezone' => (string) config('services.weather.timezone', 'America/Argentina/Buenos_Aires'),
                    'forecast_days' => self::FORECAST_DAYS,
                ]);

            if (! $response->successful()) {
                return null;
            }

            $data = $response->json();
            if (! is_array($data) || ! isset($data['daily']['time']) || ! is_array($data['daily']['time']) || $data['daily']['time'] === []) {
                return null;
            }

            return $data;
        } catch (Throwable $e) {
            Log::warning('WeatherService: fallo el pronóstico', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array{latitude: float, longitude: float, place: string}  $place
     * @param  array<string, mixed>  $forecast
     * @return array<string, mixed>
     */
    private function buildWeather(string $cp, array $place, array $forecast): array
    {
        $daily = is_array($forecast['daily'] ?? null) ? $forecast['daily'] : [];
        $current = is_array($forecast['current'] ?? null) ? $forecast['current'] : [];

        $days = [];
        foreach ((array) ($daily['time'] ?? []) as $i => $date) {
            $code = (int) ($daily['weather_code'][$i] ?? 0);
            $days[] = [
                'date' => (string) $date,
                'label' => self::dayLabel((string) $date, (int) $i),
                'min' => round((float) ($daily['temperature_2m_min'][$i] ?? 0), 1),
                'max' => round((float) ($daily['temperature_2m_max'][$i] ?? 0), 1),
                'rain_mm' => round((float) ($daily['precipitation_sum'][$i] ?? 0), 1),
                'rain_prob' => (int) round((float) ($daily['precipitation_probability_max'][$i] ?? 0)),
                'wind_max' => round((float) ($daily['wind_speed_10m_max'][$i] ?? 0), 1),
                'wind_gusts' => round((float) ($daily['wind_gusts_10m_max'][$i] ?? 0), 1),
                'code' => $code,
                'condition' => self::condition($code),
                'sunrise' => self::timePart($daily['sunrise'][$i] ?? null),
                'sunset' => self::timePart($daily['sunset'][$i] ?? null),
                'daylight_minutes' => (int) round(((float) ($daily['daylight_duration'][$i] ?? 0)) / 60),
            ];
        }

        $today = $days[0];
        $currentCode = (int) ($current['weather_code'] ?? $today['code']);

        return [
            'postal_code' => $cp,
            'place' => $place['place'],
            'latitude' => $place['latitude'],
            'longitude' => $place['longitude'],
            'current' => [
                'temperature' => isset($current['temperature_2m'])
                    ? round((float) $current['temperature_2m'], 1)
                    : $today['max'],
                'wind' => isset($current['wind_speed_10m'])
                    ? (int) round((float) $current['wind_speed_10m'])
                    : null,
                'gusts' => isset($current['wind_gusts_10m'])
                    ? (int) round((float) $current['wind_gusts_10m'])
                    : null,
                'code' => $currentCode,
                'condition' => self::condition($currentCode),
            ],
            'sun' => [
                'sunrise' => $today['sunrise'],
                'sunset' => $today['sunset'],
                'daylight_minutes' => $today['daylight_minutes'],
            ],
            'days' => $days,
            'alerts' => self::buildAlerts($days),
        ];
    }

    /**
     * Alertas deterministas para hoy y los próximos dos días.
     *
     * @param  array<int, array<string, mixed>>  $days
     * @return array<int, array<string, string>>
     */
    private static function buildAlerts(array $days): array
    {
        $alerts = [];

        foreach (array_slice($days, 0, 3) as $day) {
            $label = (string) $day['label'];
            $wind = (float) $day['wind_max'];
            $gusts = (float) $day['wind_gusts'];
            if ($wind >= self::WIND_ALERT_KMH || $gusts >= self::WIND_GUSTS_ALERT_KMH) {
                $alerts[] = [
                    'type' => 'wind',
                    'severity' => 'warning',
                    'date' => (string) $day['date'],
                    'day' => $label,
                    'title' => 'Viento fuerte',
                    'detail' => 'viento máx '.ActionText::number($wind).' km/h (ráfagas '.ActionText::number($gusts).' km/h) el '.$label,
                ];
            }

            $rain = (float) $day['rain_mm'];
            $prob = (int) $day['rain_prob'];
            if ($rain >= self::RAIN_ALERT_MM || ($prob >= self::RAIN_PROB_ALERT && $rain >= 1.0)) {
                $alerts[] = [
                    'type' => 'rain',
                    'severity' => 'info',
                    'date' => (string) $day['date'],
                    'day' => $label,
                    'title' => 'Lluvia prevista',
                    'detail' => ActionText::number($rain).' mm (probabilidad '.$prob.'%) el '.$label,
                ];
            }

            $min = (float) $day['min'];
            if ($min <= self::COLD_ALERT_C) {
                $alerts[] = [
                    'type' => 'cold',
                    'severity' => 'warning',
                    'date' => (string) $day['date'],
                    'day' => $label,
                    'title' => 'Posible helada',
                    'detail' => 'mínima de '.ActionText::number($min).' °C el '.$label,
                ];
            }
        }

        return $alerts;
    }

    private static function dayLabel(string $date, int $index): string
    {
        if ($index === 0) {
            return 'Hoy';
        }
        if ($index === 1) {
            return 'Mañana';
        }

        try {
            // Carbon es devuelve "mié. 30": se le quita el punto para que lea "el mié 30".
            return str_replace('.', '', Carbon::createFromFormat('Y-m-d', $date)->locale('es')->isoFormat('ddd D'));
        } catch (Throwable) {
            return $date;
        }
    }

    private static function timePart(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return '—';
        }

        // Open-Meteo devuelve "2026-12-28T05:41" (sin zona).
        $time = str_contains($value, 'T') ? substr($value, strpos($value, 'T') + 1, 5) : $value;

        return $time !== '' ? $time : '—';
    }

    /** Descripción en español del código WMO de Open-Meteo. */
    public static function condition(int $code): string
    {
        return match ($code) {
            0 => 'Despejado',
            1 => 'Mayormente despejado',
            2 => 'Parcialmente nublado',
            3 => 'Nublado',
            45, 48 => 'Niebla',
            51, 53, 55 => 'Llovizna',
            56, 57 => 'Llovizna helada',
            61, 80 => 'Lluvia débil',
            63, 81 => 'Lluvia',
            65, 82 => 'Lluvia fuerte',
            66, 67 => 'Lluvia helada',
            71, 73, 75, 77 => 'Nieve',
            85, 86 => 'Chubascos de nieve',
            95 => 'Tormenta',
            96, 99 => 'Tormenta con granizo',
            default => 'Sin datos',
        };
    }
}
