<?php

namespace App\Telegram\Presenters;

use App\Models\Plant;
use App\Models\Tenant;
use App\Support\PlantState;
use Telegram\Bot\Keyboard\Keyboard;

/**
 * Texto + botones del listado de plantas del tenant, paginado de a 6.
 *
 * Lo usan tanto `/plantslist` (y el botón "Mis plantas") como los callbacks de
 * paginación `plants_page:<n>` y el botón "Volver a plantas" de los detalles.
 * El texto se arma por página (Página X/Y) para que coincida con los botones que
 * se ven: antes el texto listaba TODAS las plantas y sólo cambiaban los botones.
 */
final class PlantsListPresenter
{
    public const PAGE_SIZE = 6;

    /**
     * @return array{text: string, keyboard: Keyboard, page: int, pages: int, total: int}|null
     *         null si el tenant no tiene plantas activas.
     */
    public function render(Tenant $tenant, int $page = 0): ?array
    {
        $indoors = $tenant->indoors()->with(['plants.seedType'])->orderBy('name')->get();

        $items = [];
        $allPlants = collect();
        $indoorIds = [];

        foreach ($indoors as $indoor) {
            $activePlants = $indoor->plants
                ->where('state', '!=', 'muerta')
                ->sortBy('name')
                ->values();

            foreach ($activePlants as $plant) {
                $items[] = ['plant' => $plant, 'indoor' => $indoor];
                $allPlants->push($plant);
                $indoorIds[$indoor->id] = true;
            }
        }

        $total = count($items);

        if ($total === 0) {
            return null;
        }

        $pages = (int) max(1, ceil($total / self::PAGE_SIZE));
        $page = max(0, min($page, $pages - 1));
        $pageItems = array_slice($items, $page * self::PAGE_SIZE, self::PAGE_SIZE);

        $indoorCount = count($indoorIds);
        $text = '🌱 <b>Mis plantas</b> · '.$total.' activas · '.$indoorCount.' '.($indoorCount === 1 ? 'indoor' : 'indoors');

        $stateSummary = PlantState::summary($allPlants);
        if ($stateSummary !== '') {
            $text .= "\n".$stateSummary;
        }
        if ($pages > 1) {
            $text .= "\n📄 <b>Página ".($page + 1).'/'.$pages.'</b>';
        }
        $text .= "\n\n";

        $offset = $page * self::PAGE_SIZE;

        foreach ($pageItems as $i => $item) {
            /** @var Plant $plant */
            $plant = $item['plant'];
            /** @var \App\Models\Indoor $indoor */
            $indoor = $item['indoor'];

            $number = $offset + $i + 1;
            $text .= $number.'. <b>'.e($plant->name).'</b> — '.PlantState::label($plant->state, true)."\n";

            $details = ['🏠 '.e($indoor->name)];
            if ($plant->seedType) {
                $details[] = 'Semilla: '.e($plant->seedType->name);
            }
            $age = PlantState::ageDays($plant->germination_date);
            if ($age !== null) {
                $details[] = 'día '.$age;
            }

            $text .= '   '.implode(' · ', $details)."\n";
        }

        $text .= "\nSeleccioná una planta para ver el detalle:";

        $keyboard = Keyboard::make()->inline();

        $plantButtons = [];
        foreach ($pageItems as $i => $item) {
            $plant = $item['plant'];
            $number = $offset + $i + 1;
            $plantButtons[] = Keyboard::inlineButton([
                'text' => $number.'. '.e($plant->name),
                'callback_data' => 'plantdetails:'.$plant->id,
            ]);
        }

        foreach (array_chunk($plantButtons, 2) as $group) {
            $keyboard->row($group);
        }

        if ($pages > 1) {
            $navButtons = [];
            if ($page > 0) {
                $navButtons[] = Keyboard::inlineButton([
                    'text' => '⬅️ Anterior',
                    'callback_data' => 'plants_page:'.($page - 1),
                ]);
            }
            if ($page < $pages - 1) {
                $navButtons[] = Keyboard::inlineButton([
                    'text' => 'Siguiente ➡️',
                    'callback_data' => 'plants_page:'.($page + 1),
                ]);
            }
            if ($navButtons !== []) {
                $keyboard->row($navButtons);
            }
        }

        $keyboard->row([
            Keyboard::inlineButton([
                'text' => '📋 Últimas acciones',
                'callback_data' => 'actions_page:0',
            ]),
        ]);

        return [
            'text' => $text,
            'keyboard' => $keyboard,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ];
    }
}
