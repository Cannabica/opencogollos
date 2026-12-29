<?php

namespace App\Support;

use App\Models\Action;

/**
 * Traducción de acciones a texto humano para el bot.
 *
 * El catálogo de `action_types` se llama "Registrar Riego", "Registrar Poda", etc., y
 * `Action::detalle_accion` devuelve etiquetas en inglés ("Irrigation: 2 liters"). Al
 * usuario final hay que mostrarle "💧 Riego · 2 L", sin IDs ni el verbo "Registrar".
 */
final class ActionText
{
    /** @var array<int, array{label: string, icon: string}> */
    private const TYPES = [
        1 => ['label' => 'Riego', 'icon' => '💧'],
        2 => ['label' => 'Poda', 'icon' => '✂️'],
        3 => ['label' => 'Aplicación de producto', 'icon' => '🧪'],
        4 => ['label' => 'Trasplante', 'icon' => '🪴'],
        5 => ['label' => 'Observación', 'icon' => '📷'],
        6 => ['label' => 'Baja de planta', 'icon' => '🥀'],
        7 => ['label' => 'Cambio de estado', 'icon' => '🔄'],
    ];

    private const PRUNING_TYPES = [
        'excess' => 'Excedente de hojas',
        'dry' => 'Hojas amarillentas o secas',
        'apical' => 'Apical',
        'topping' => 'Topping',
        'scrog' => 'Scrog',
        'bajeras' => 'Bajeras',
        'defoliation' => 'Defoliación',
        'lollipop' => 'Lollipop',
    ];

    private const APPLICATION_TYPES = [
        'vege' => 'Vegetativo',
        'flora' => 'Floración',
        'plantula' => 'Plántula',
        'plague' => 'Anti-plaga',
        'soap' => 'Lavado con jabón potásico',
        'other' => 'Otro',
    ];

    public static function typeLabel(int $typeId, ?string $fallback = null): string
    {
        if (isset(self::TYPES[$typeId])) {
            return self::TYPES[$typeId]['label'];
        }

        $name = trim((string) $fallback);
        $name = preg_replace('/^Registrar\s+/iu', '', $name) ?? $name;

        return $name !== '' ? $name : 'Acción';
    }

    public static function typeIcon(int $typeId): string
    {
        return self::TYPES[$typeId]['icon'] ?? '📋';
    }

    public static function typeWithIcon(int $typeId, ?string $fallback = null): string
    {
        return self::typeIcon($typeId).' '.self::typeLabel($typeId, $fallback);
    }

    public static function number(float|int|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '0';
        }

        $formatted = number_format((float) $value, 2, '.', '');

        return rtrim(rtrim($formatted, '0'), '.');
    }

    public static function amount(?float $liters = null, ?int $minutes = null): string
    {
        if ($liters !== null) {
            return self::number($liters).' L';
        }

        if ($minutes !== null) {
            return $minutes.' min';
        }

        return 'Sin cantidad';
    }

    public static function pruningTypes(mixed $types): string
    {
        if (is_string($types)) {
            $types = [$types];
        }

        if (! is_array($types)) {
            return '';
        }

        $labels = [];
        foreach ($types as $type) {
            $key = mb_strtolower(trim((string) $type));
            $labels[] = self::PRUNING_TYPES[$key] ?? ucfirst(str_replace('_', ' ', $key));
        }

        $labels = array_values(array_filter($labels, fn (string $l) => $l !== ''));

        return implode(', ', $labels);
    }

    public static function applicationType(?string $type): string
    {
        $key = mb_strtolower(trim((string) $type));

        if ($key === '') {
            return 'Sin tipo';
        }

        return self::APPLICATION_TYPES[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    /**
     * Resumen corto de una acción (sin tipo ni fecha): "2 L", "15 min",
     * "Floración · BioBizz Bloom", "Hoy 16:03" no; sólo el detalle.
     */
    public static function detail(Action $action): string
    {
        $data = is_array($action->data) ? $action->data : [];

        switch ((int) $action->action_type_id) {
            case 1:
                $irrigation = $data['irrigation'] ?? [];
                $type = $irrigation['irrigation_type'] ?? null;

                if ($type === 'liters') {
                    return self::amount(isset($irrigation['liters']) ? (float) $irrigation['liters'] : null);
                }
                if ($type === 'timer') {
                    return self::amount(null, isset($irrigation['timer']) ? (int) $irrigation['timer'] : null);
                }

                return 'Sin cantidad';

            case 2:
                $types = self::pruningTypes($data['pruning']['pruning_type'] ?? []);

                return $types !== '' ? $types : 'Sin detalle';

            case 3:
                $app = $data['product_application'] ?? [];
                $type = self::applicationType($app['application_type'] ?? null);
                $product = trim((string) ($app['observation'] ?? ''));

                return $product !== '' ? $type.' · '.$product : $type;

            case 4:
                $transplant = $data['transplant'] ?? [];
                $pot = trim((string) ($transplant['new_flowerpot'] ?? ''));
                $capacity = $transplant['new_capacity'] ?? null;
                $parts = [];
                if ($pot !== '') {
                    $parts[] = 'Maceta '.$pot;
                }
                if ($capacity !== null && $capacity !== '') {
                    $parts[] = self::number($capacity).' L';
                }

                return $parts !== [] ? implode(' · ', $parts) : 'Sin detalle';

            case 5:
                $observation = $data['observation'] ?? [];
                $comments = trim((string) ($observation['comments'] ?? ''));
                $images = $observation['image'] ?? [];
                $imageCount = is_array($images) ? count($images) : ($images ? 1 : 0);

                $text = $comments !== '' ? self::limit($comments, 60) : 'Sin descripción';
                if ($imageCount > 0) {
                    $text .= ' · '.$imageCount.' '.($imageCount === 1 ? 'foto' : 'fotos');
                }

                return $text;

            case 6:
                return 'Planta dada de baja';

            case 7:
                $state = $data['change_state']['state'] ?? null;

                return '→ '.PlantState::label($state, true);

            default:
                return 'Sin detalle';
        }
    }

    /**
     * Línea compacta para listados: "💧 Riego · 2 L".
     */
    public static function headline(Action $action, ?string $fallbackName = null): string
    {
        $typeId = (int) $action->action_type_id;
        $label = self::typeWithIcon($typeId, $fallbackName ?? $action->action_type?->name);
        $detail = self::detail($action);

        return $detail !== '' ? $label.' · '.$detail : $label;
    }

    public static function plantsLabel(int $count): string
    {
        return $count.' '.($count === 1 ? 'planta' : 'plantas');
    }

    public static function limit(string $text, int $limit = 60): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        return mb_substr($text, 0, max(1, $limit - 1)).'…';
    }
}
