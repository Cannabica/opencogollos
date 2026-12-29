<?php

namespace App\Support;

/**
 * Textos humanos del clima, compartidos por el panel, el dashboard y el bot.
 *
 * Los datos los arma `App\Services\Weather\WeatherService`; acá sólo se formatean
 * (sin HTML: cada llamador escapa lo que corresponda).
 */
final class WeatherText
{
    public static function alertIcon(string $type): string
    {
        return match ($type) {
            'wind' => '💨',
            'rain' => '🌧️',
            'cold' => '🥶',
            default => '⚠️',
        };
    }

    /** Ícono del estado del cielo según el código WMO. */
    public static function conditionIcon(int $code): string
    {
        return match (true) {
            $code === 0, $code === 1 => '☀️',
            $code === 2 => '🌤️',
            $code === 3 => '☁️',
            in_array($code, [45, 48], true) => '🌫️',
            in_array($code, [51, 53, 55, 56, 57], true) => '🌦️',
            in_array($code, [61, 63, 65, 66, 67, 80, 81, 82], true) => '🌧️',
            in_array($code, [71, 73, 75, 77, 85, 86], true) => '🌨️',
            in_array($code, [95, 96, 99], true) => '⛈️',
            default => '🌡️',
        };
    }

    public static function formatDuration(int $minutes): string
    {
        $minutes = max(0, $minutes);
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        if ($hours === 0) {
            return $rest.' min';
        }

        return $rest === 0 ? $hours.' h' : $hours.' h '.$rest.' min';
    }

    /** "26 °C · Despejado · viento 12 km/h" */
    public static function nowLine(array $weather): string
    {
        $current = is_array($weather['current'] ?? null) ? $weather['current'] : [];

        $parts = [];
        if (isset($current['temperature']) && $current['temperature'] !== null) {
            $parts[] = ActionText::number($current['temperature']).' °C';
        }
        if (! empty($current['condition'])) {
            $parts[] = (string) $current['condition'];
        }
        if (isset($current['wind']) && $current['wind'] !== null) {
            $wind = 'viento '.$current['wind'].' km/h';
            if (! empty($current['gusts'])) {
                $wind .= ' (ráfagas '.$current['gusts'].' km/h)';
            }
            $parts[] = $wind;
        }

        return implode(' · ', $parts);
    }

    /** "Amanecer 05:41 · Atardecer 20:08 · 14 h 27 min de luz" */
    public static function sunLine(array $weather): string
    {
        $sun = is_array($weather['sun'] ?? null) ? $weather['sun'] : [];
        $sunrise = (string) ($sun['sunrise'] ?? '—');
        $sunset = (string) ($sun['sunset'] ?? '—');
        $minutes = (int) ($sun['daylight_minutes'] ?? 0);

        $line = 'Amanecer '.$sunrise.' · Atardecer '.$sunset;
        if ($minutes > 0) {
            $line .= ' · '.self::formatDuration($minutes).' de luz';
        }

        return $line;
    }

    /** "Hoy: 19 °C / 29 °C · lluvia 0 mm (0%) · viento máx 18 km/h (ráfagas 43 km/h)" */
    public static function dayLine(array $day): string
    {
        $parts = [
            ActionText::number($day['min'] ?? 0).' °C / '.ActionText::number($day['max'] ?? 0).' °C',
            'lluvia '.ActionText::number($day['rain_mm'] ?? 0).' mm ('.(int) ($day['rain_prob'] ?? 0).'%)',
            'viento máx '.ActionText::number($day['wind_max'] ?? 0).' km/h (ráfagas '.ActionText::number($day['wind_gusts'] ?? 0).' km/h)',
        ];

        return ($day['label'] ?? '').': '.implode(' · ', $parts);
    }

    /**
     * @return array<int, string>
     */
    public static function daysLines(array $weather, ?int $limit = null): array
    {
        $days = is_array($weather['days'] ?? null) ? $weather['days'] : [];
        if ($limit !== null) {
            $days = array_slice($days, 0, $limit);
        }

        return array_map(fn (array $day): string => self::dayLine($day), $days);
    }

    public static function alertLine(array $alert): string
    {
        return self::alertIcon((string) ($alert['type'] ?? ''))
            .' '.($alert['title'] ?? 'Alerta')
            .': '.($alert['detail'] ?? '');
    }

    /**
     * @return array<int, string>
     */
    public static function alertLines(array $weather): array
    {
        $alerts = is_array($weather['alerts'] ?? null) ? $weather['alerts'] : [];

        return array_map(fn (array $alert): string => self::alertLine($alert), $alerts);
    }

    /**
     * Consejo corto según la acción que se está registrando, con las alertas del lugar.
     * Tipos con clima relevante: 1 riego, 3 aplicación/lavado, 4 trasplante.
     *
     * @return array<int, string> vacío si el tipo de acción no usa clima.
     */
    public static function actionAdvice(?array $weather, int $actionTypeId): array
    {
        if ($weather === null || ! in_array($actionTypeId, [1, 3, 4], true)) {
            return [];
        }

        $alerts = is_array($weather['alerts'] ?? null) ? $weather['alerts'] : [];
        $deTipo = function (string $type) use ($alerts): array {
            return array_values(array_filter($alerts, fn ($alert) => ($alert['type'] ?? null) === $type));
        };

        $wind = $deTipo('wind');
        $rain = $deTipo('rain');
        $cold = $deTipo('cold');
        $lines = [];

        if ($actionTypeId === 1) {
            if ($rain !== []) {
                $lines[] = '🌧️ Lluvia prevista: '.$rain[0]['detail'].'. Podés ajustar el riego.';
            } else {
                $lines[] = '☀️ Sin lluvia prevista en los próximos días.';
            }
        } elseif ($actionTypeId === 3) {
            if ($wind !== []) {
                $lines[] = '💨 Viento fuerte: '.$wind[0]['detail'].'. Evitá aplicar o lavar con jabón potásico con viento fuerte.';
            }
            if ($rain !== []) {
                $lines[] = '🌧️ Lluvia prevista: '.$rain[0]['detail'].'. La lluvia puede lavar el producto aplicado.';
            }
            if ($wind === [] && $rain === []) {
                $lines[] = '✅ Sin alertas de viento ni lluvia para aplicar producto o lavar con jabón potásico.';
            }
        } elseif ($actionTypeId === 4) {
            if ($wind !== []) {
                $lines[] = '💨 Viento fuerte: '.$wind[0]['detail'].'. Asegurá o protegé las plantas recién trasplantadas.';
            }
            if ($rain !== []) {
                $lines[] = '🌧️ Lluvia prevista: '.$rain[0]['detail'].'. El sustrato nuevo puede quedar muy húmedo.';
            }
            if ($cold !== []) {
                $lines[] = '🥶 Frío intenso: '.$cold[0]['detail'].'. Las plantas recién trasplantadas son más sensibles.';
            }
            if ($lines === []) {
                $lines[] = '✅ Sin alertas de viento, lluvia ni frío para trasplantar.';
            }
        }

        return $lines;
    }
}
