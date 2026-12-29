<?php

namespace App\Telegram\Presenters;

use App\Models\Indoor;
use App\Models\Tenant;
use App\Services\Weather\WeatherService;
use App\Support\ActionText;
use App\Support\WeatherText;
use Telegram\Bot\Keyboard\Keyboard;

/**
 * Listado compacto de indoors + detalle navegable de cada uno.
 *
 * El listado ya no repite equipamiento y programación de todos los indoors en un
 * solo mensaje: muestra un resumen por indoor con un botón para abrir el detalle,
 * donde están "Ver plantas" y "Ver acciones" filtradas por ese indoor.
 */
final class IndoorDetailsPresenter
{
    /**
     * @return array{text: string, keyboard: Keyboard}|null null si no hay indoors.
     */
    public function renderList(Tenant $tenant): ?array
    {
        $indoors = Indoor::withCount([
            'plants as active_plants_count' => fn ($query) => $query->where('state', '!=', 'muerta'),
            'actions',
        ])
            ->where('tenant_id', $tenant->id)
            ->orderBy('name')
            ->get();

        if ($indoors->isEmpty()) {
            return null;
        }

        $totalPlants = $indoors->sum('active_plants_count');
        $totalActions = $indoors->sum('actions_count');
        $indoorsWord = $indoors->count() === 1 ? 'indoor' : 'indoors';

        $text = '🏠 <b>Mis indoors</b> · '.$indoors->count().' '.$indoorsWord
            .' · '.$totalPlants.' '.($totalPlants === 1 ? 'planta' : 'plantas')
            .' · '.$totalActions.' '.($totalActions === 1 ? 'acción' : 'acciones');

        $keyboard = Keyboard::make()->inline();

        foreach ($indoors as $indoor) {
            $text .= "\n\n🏠 <b>".e($indoor->name).'</b>'."\n";

            if ($indoor->isOutdoor()) {
                $text .= '🌤️ '.e($indoor->typeLabel());
                if ($indoor->sunExposureLabel() !== null) {
                    $text .= ' · ☀️ '.e($indoor->sunExposureLabel());
                }
                if (! empty($indoor->postal_code)) {
                    $text .= ' · 📍 CP '.e((string) $indoor->postal_code);
                }
                $text .= ' · 🌱 '.$indoor->active_plants_count.' '.($indoor->active_plants_count === 1 ? 'planta activa' : 'plantas activas')
                    .' · 📋 '.$indoor->actions_count.' '.($indoor->actions_count === 1 ? 'acción' : 'acciones');
            } else {
                $dimensions = ActionText::number($indoor->large).'×'
                    .ActionText::number($indoor->width).'×'
                    .ActionText::number($indoor->height).' cm';

                $text .= '📏 '.e($dimensions)
                    .' · 🌱 '.$indoor->active_plants_count.' '.($indoor->active_plants_count === 1 ? 'planta activa' : 'plantas activas')
                    .' · 📋 '.$indoor->actions_count.' '.($indoor->actions_count === 1 ? 'acción' : 'acciones');
            }

            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '🏠 '.ActionText::limit($indoor->name, 28),
                    'callback_data' => 'indoor_detail:'.$indoor->id,
                ]),
            ]);
        }

        $text .= "\n\nElegí un indoor para ver equipamiento, programación y su historial.";

        return ['text' => $text, 'keyboard' => $keyboard];
    }

    /**
     * @return array{text: string, keyboard: Keyboard}|null null si el indoor no es del tenant.
     */
    public function renderDetail(Tenant $tenant, int $indoorId): ?array
    {
        $indoor = Indoor::withCount([
            'plants as active_plants_count' => fn ($query) => $query->where('state', '!=', 'muerta'),
            'actions',
        ])
            ->where('tenant_id', $tenant->id)
            ->find($indoorId);

        if (! $indoor) {
            return null;
        }

        $message = '🏠 <b>'.e($indoor->name).'</b>'."\n";

        if ($indoor->isOutdoor()) {
            $message .= '🌤️ '.e($indoor->typeLabel());
            if ($indoor->sunExposureLabel() !== null) {
                $message .= ' · ☀️ '.e($indoor->sunExposureLabel());
            }
            if (! empty($indoor->postal_code)) {
                $message .= ' · 📍 CP '.e((string) $indoor->postal_code);
            }
            $message .= ' · 🌱 '.$indoor->active_plants_count.' '.($indoor->active_plants_count === 1 ? 'planta activa' : 'plantas activas')
                .' · 📋 '.$indoor->actions_count.' '.($indoor->actions_count === 1 ? 'acción' : 'acciones')."\n\n";
        } else {
            $dimensions = ActionText::number($indoor->large).'×'
                .ActionText::number($indoor->width).'×'
                .ActionText::number($indoor->height).' cm';

            $message .= '📏 '.e($dimensions)
                .' · 🌱 '.$indoor->active_plants_count.' '.($indoor->active_plants_count === 1 ? 'planta activa' : 'plantas activas')
                .' · 📋 '.$indoor->actions_count.' '.($indoor->actions_count === 1 ? 'acción' : 'acciones')."\n\n";
        }

        $equipment = [];
        $lamps = is_array($indoor->lamps) ? $indoor->lamps : [];
        if ($lamps !== []) {
            $lampParts = [];
            foreach ($lamps as $lamp) {
                if (! is_array($lamp)) {
                    continue;
                }
                $power = ! empty($lamp['power']) ? ActionText::number($lamp['power']).'W' : '';
                $tech = ! empty($lamp['technology']) ? mb_strtoupper((string) $lamp['technology']) : '';
                $lampParts[] = trim($power.' '.$tech);
            }
            $lampParts = array_values(array_filter($lampParts));
            if ($lampParts !== []) {
                $equipment[] = '💡 '.e(implode(', ', $lampParts));
            }
        }

        $fans = is_array($indoor->fans) ? $indoor->fans : [];
        if ($fans !== []) {
            $sizes = [];
            foreach ($fans as $fan) {
                if (is_array($fan) && ! empty($fan['inches'])) {
                    $sizes[] = ActionText::number($fan['inches']).'″';
                }
            }
            $equipment[] = '🌀 '.count($fans).' '.(count($fans) === 1 ? 'ventilador' : 'ventiladores')
                .($sizes !== [] ? ' ('.implode(', ', $sizes).')' : '');
        }

        if ($equipment !== []) {
            $message .= implode(' · ', $equipment)."\n";
        }

        if (! $indoor->isOutdoor()) {
            $message .= '💧 Higrómetro: '.($indoor->hygometer ? 'sí' : 'no')
                .' · 💨 Humidificador: '.($indoor->humidifier ? 'sí' : 'no')."\n";

            $schedule = [];
            if ($indoor->scheduled_time !== null) {
                $schedule[] = $indoor->scheduled_time.' min de apertura';
            }
            if ($indoor->times_a_day !== null) {
                $schedule[] = $indoor->times_a_day.' '.($indoor->times_a_day === 1 ? 'vez' : 'veces').' por día';
            }
            if ($indoor->peak_quantity !== null) {
                $schedule[] = $indoor->peak_quantity.' '.($indoor->peak_quantity === 1 ? 'pico' : 'picos').' por planta';
            }
            $days = is_array($indoor->scheduled_days) ? array_values(array_filter($indoor->scheduled_days)) : [];
            if ($days !== []) {
                $schedule[] = 'días: '.implode(', ', array_map(fn ($d) => mb_strtolower((string) $d), $days));
            }

            $message .= $schedule !== []
                ? '⏰ Programación: '.e(implode(' · ', $schedule))
                : '⏰ Programación: sin configurar';
        }

        // Clima del lugar (si tiene código postal): ahora, sol/luz, alertas y próximos días.
        if (! empty($indoor->postal_code)) {
            $clima = app(WeatherService::class)->forPostalCode($indoor->postal_code);
            if ($clima !== null) {
                $lugar = trim((string) ($clima['place'] ?? ''));
                $message .= "\n\n🌤️ <b>Clima".($lugar !== '' ? ' en '.e($lugar) : '').'</b>';
                $message .= "\n".WeatherText::conditionIcon((int) ($clima['current']['code'] ?? 0)).' '.e(WeatherText::nowLine($clima));
                $message .= "\n🌅 ".e(WeatherText::sunLine($clima));

                $alertas = WeatherText::alertLines($clima);
                if ($alertas === []) {
                    $message .= "\n✅ Sin alertas para los próximos días";
                } else {
                    foreach ($alertas as $alerta) {
                        $message .= "\n".e($alerta);
                    }
                }

                foreach (WeatherText::daysLines($clima, 3) as $linea) {
                    $message .= "\n📅 ".e($linea);
                }
            }
        }

        $keyboard = Keyboard::make()->inline();
        $keyboard->row([
            Keyboard::inlineButton([
                'text' => '🌱 Ver plantas ('.$indoor->active_plants_count.')',
                'callback_data' => 'plants_indoor:'.$indoor->id.':0',
            ]),
            Keyboard::inlineButton([
                'text' => '📋 Ver acciones ('.$indoor->actions_count.')',
                'callback_data' => 'actions_indoor:'.$indoor->id.':0',
            ]),
        ]);
        $keyboard->row([
            Keyboard::inlineButton([
                'text' => '⬅️ Volver a indoors',
                'callback_data' => 'indoor_list',
            ]),
        ]);

        return ['text' => $message, 'keyboard' => $keyboard];
    }
}
