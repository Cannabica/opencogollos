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
        return ($alert['title'] ?? 'Alerta')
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
     * Con $conDetalle = false devuelve sólo el consejo (sin repetir el detalle de la
     * alerta), para el panel cuando las alertas ya se muestran aparte.
     *
     * @return array<int, string> vacío si el tipo de acción no usa clima.
     */
    public static function actionAdvice(?array $weather, int $actionTypeId, bool $conDetalle = true): array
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
                $lines[] = $conDetalle
                    ? 'Lluvia prevista: '.$rain[0]['detail'].'. Podés ajustar el riego.'
                    : 'Podés ajustar el riego: hay lluvia prevista.';
            } else {
                $lines[] = 'Sin lluvia prevista en los próximos días.';
            }
        } elseif ($actionTypeId === 3) {
            if ($wind !== []) {
                $lines[] = $conDetalle
                    ? 'Viento fuerte: '.$wind[0]['detail'].'. Evitá aplicar o lavar con jabón potásico con viento fuerte.'
                    : 'Evitá aplicar o lavar con jabón potásico con viento fuerte.';
            }
            if ($rain !== []) {
                $lines[] = $conDetalle
                    ? 'Lluvia prevista: '.$rain[0]['detail'].'. La lluvia puede lavar el producto aplicado.'
                    : 'La lluvia puede lavar el producto aplicado.';
            }
            if ($wind === [] && $rain === []) {
                $lines[] = 'Sin alertas de viento ni lluvia para aplicar producto o lavar con jabón potásico.';
            }
        } elseif ($actionTypeId === 4) {
            if ($wind !== []) {
                $lines[] = $conDetalle
                    ? 'Viento fuerte: '.$wind[0]['detail'].'. Asegurá o protegé las plantas recién trasplantadas.'
                    : 'Asegurá o protegé las plantas recién trasplantadas.';
            }
            if ($rain !== []) {
                $lines[] = $conDetalle
                    ? 'Lluvia prevista: '.$rain[0]['detail'].'. El sustrato nuevo puede quedar muy húmedo.'
                    : 'El sustrato nuevo puede quedar muy húmedo.';
            }
            if ($cold !== []) {
                $lines[] = $conDetalle
                    ? 'Frío intenso: '.$cold[0]['detail'].'. Las plantas recién trasplantadas son más sensibles.'
                    : 'Las plantas recién trasplantadas son más sensibles.';
            }
            if ($lines === []) {
                $lines[] = 'Sin alertas de viento, lluvia ni frío para trasplantar.';
            }
        }

        return $lines;
    }
}
