<?php

namespace App\Support;

/**
 * Etiquetas legibles para los estados de planta del sistema.
 *
 * En la base los estados se guardan como "Etapa Floracion", "Etapa de Plantula",
 * "Etapa de Germinación", "Etapa Vegetativa" (sin tilde en algunos). El bot muestra
 * siempre el nombre en español con tilde y, cuando aplica, un emoji.
 */
final class PlantState
{
    /** Orden fijo para el resumen de conteos por estado. */
    private const ORDER = ['Germinación', 'Plántula', 'Vegetativa', 'Floración', 'Cosecha', 'Muerta'];

    /**
     * @return array{0: string, 1: string} [etiqueta, emoji]
     */
    private static function resolve(?string $state): array
    {
        $raw = trim((string) $state);

        if ($raw === '') {
            return ['Sin estado', '❔'];
        }

        $key = mb_strtolower(strtr($raw, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]));

        return match (true) {
            str_contains($key, 'germin') => ['Germinación', '🌱'],
            str_contains($key, 'plantul') => ['Plántula', '🌿'],
            str_contains($key, 'veget') => ['Vegetativa', '🌿'],
            str_contains($key, 'flora') => ['Floración', '🌸'],
            str_contains($key, 'cosech') => ['Cosecha', '🌾'],
            str_contains($key, 'muert') => ['Muerta', '🥀'],
            default => [ucfirst($raw), '🌱'],
        };
    }

    public static function label(?string $state, bool $withEmoji = false): string
    {
        [$label, $emoji] = self::resolve($state);

        return $withEmoji ? $emoji.' '.$label : $label;
    }

    /**
     * Clave estable para filtrar por estado en callbacks: germinacion, plantula,
     * vegetativa, floracion, cosecha, muerta u otro.
     */
    public static function key(?string $state): string
    {
        $label = self::resolve($state)[0];

        return match ($label) {
            'Germinación' => 'germinacion',
            'Plántula' => 'plantula',
            'Vegetativa' => 'vegetativa',
            'Floración' => 'floracion',
            'Cosecha' => 'cosecha',
            'Muerta' => 'muerta',
            default => 'otro',
        };
    }

    /** @return array<string, string> Clave de filtro => etiqueta con emoji. */
    public static function filterable(): array
    {
        return [
            'germinacion' => '🌱 Germinación',
            'plantula' => '🌿 Plántula',
            'vegetativa' => '🌿 Vegetativa',
            'floracion' => '🌸 Floración',
            'cosecha' => '🌾 Cosecha',
        ];
    }

    public static function labelForKey(string $key, bool $withEmoji = true): string
    {
        $labels = [
            'germinacion' => ['Germinación', '🌱'],
            'plantula' => ['Plántula', '🌿'],
            'vegetativa' => ['Vegetativa', '🌿'],
            'floracion' => ['Floración', '🌸'],
            'cosecha' => ['Cosecha', '🌾'],
            'muerta' => ['Muerta', '🥀'],
        ];

        [$label, $emoji] = $labels[$key] ?? ['Sin estado', '❔'];

        return $withEmoji ? $emoji.' '.$label : $label;
    }

    /**
     * Resumen tipo "🌸 Floración 2 · 🌱 Germinación 1" a partir de una colección de plantas.
     *
     * @param  iterable<\App\Models\Plant>  $plants
     */
    public static function summary(iterable $plants): string
    {
        $counts = [];

        foreach ($plants as $plant) {
            [$label, $emoji] = self::resolve($plant->state ?? null);
            if (! isset($counts[$label])) {
                $counts[$label] = ['emoji' => $emoji, 'count' => 0];
            }
            $counts[$label]['count']++;
        }

        uksort($counts, function (string $a, string $b): int {
            $ia = array_search($a, self::ORDER, true);
            $ib = array_search($b, self::ORDER, true);
            $ia = $ia === false ? 99 : $ia;
            $ib = $ib === false ? 99 : $ib;

            return $ia <=> $ib ?: strcasecmp($a, $b);
        });

        $parts = [];
        foreach ($counts as $label => $data) {
            $parts[] = $data['emoji'].' '.$label.' '.$data['count'];
        }

        return implode(' · ', $parts);
    }

    /**
     * Días desde la germinación (null si no hay fecha o está en el futuro).
     */
    public static function ageDays(?string $germinationDate): ?int
    {
        if (empty($germinationDate)) {
            return null;
        }

        try {
            $start = \Illuminate\Support\Carbon::parse($germinationDate)->startOfDay();
        } catch (\Throwable) {
            return null;
        }

        $today = \Illuminate\Support\Carbon::now()->startOfDay();

        if ($start->greaterThan($today)) {
            return null;
        }

        // Carbon 3 devuelve float y con signo: absolute: true reproduce el valor de Carbon 2.
        return (int) $start->diffInDays($today, absolute: true);
    }
}
