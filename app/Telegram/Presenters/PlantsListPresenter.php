<?php

namespace App\Telegram\Presenters;

use App\Models\Indoor;
use App\Models\Plant;
use App\Models\Tenant;
use App\Support\ActionText;
use App\Support\PlantState;
use Telegram\Bot\Keyboard\Keyboard;

/**
 * Texto + botones del listado de plantas del tenant, paginado de a 6.
 *
 * Soporta filtros por indoor (`plants_indoor:<id>:<page>`) y por estado
 * (`plants_state:<key>:<page>`). Devuelve también los menús de filtros
 * (`plants_filter:indoor|state`) para no duplicar botones en el callback.
 *
 * El texto se arma por página (Página X/Y) para que coincida con los botones que
 * se ven: antes el texto listaba TODAS las plantas y sólo cambiaban los botones.
 */
final class PlantsListPresenter
{
    public const PAGE_SIZE = 6;

    private const LABEL_LIMIT = 22;

    /**
     * @return array{text: string, keyboard: Keyboard, page: int, pages: int, total: int}|null
     *         null si el tenant no tiene plantas activas.
     */
    public function render(Tenant $tenant, int $page = 0, ?int $indoorId = null, ?string $stateKey = null): ?array
    {
        $indoors = $tenant->indoors()->with(['plants.seedType'])->orderBy('name')->get();

        $indoorFilter = $indoorId !== null ? $indoors->firstWhere('id', $indoorId) : null;
        if ($indoorId !== null && ! $indoorFilter) {
            $indoorId = null;
        }

        if ($stateKey !== null && ! array_key_exists($stateKey, PlantState::filterable())) {
            $stateKey = null;
        }

        $allItems = [];
        foreach ($indoors as $indoor) {
            foreach ($indoor->plants->where('state', '!=', 'muerta')->sortBy('name')->values() as $plant) {
                $allItems[] = ['plant' => $plant, 'indoor' => $indoor];
            }
        }

        $overallTotal = count($allItems);
        if ($overallTotal === 0) {
            return null;
        }

        $items = array_values(array_filter($allItems, function (array $item) use ($indoorId, $stateKey): bool {
            if ($indoorId !== null && (int) $item['indoor']->id !== $indoorId) {
                return false;
            }
            if ($stateKey !== null && PlantState::key($item['plant']->state) !== $stateKey) {
                return false;
            }

            return true;
        }));

        $total = count($items);

        if ($total === 0) {
            $text = '🌱 <b>Mis plantas</b>';
            if ($indoorFilter) {
                $text .= ' · 🏠 '.e($indoorFilter->name);
            }
            if ($stateKey !== null) {
                $text .= ' · '.PlantState::labelForKey($stateKey);
            }
            $text .= "\n\nNo hay plantas activas con ese filtro.";

            $keyboard = Keyboard::make()->inline();
            $keyboard->row([$this->clearFilterButton()]);
            $keyboard->row($this->filterButtons(false));

            return [
                'text' => $text,
                'keyboard' => $keyboard,
                'page' => 0,
                'pages' => 1,
                'total' => 0,
            ];
        }

        $pages = (int) max(1, ceil($total / self::PAGE_SIZE));
        $page = max(0, min($page, $pages - 1));
        $pageItems = array_slice($items, $page * self::PAGE_SIZE, self::PAGE_SIZE);

        $allPlants = collect(array_column($items, 'plant'));
        $indoorCount = count(array_unique(array_map(fn (array $item) => $item['indoor']->id, $items)));

        $header = '🌱 <b>Mis plantas</b> · ';
        if ($total !== $overallTotal) {
            $header .= $total.' de '.$overallTotal.' activas';
        } else {
            $header .= $total.' activas';
        }
        if ($indoorFilter) {
            $header .= ' · 🏠 '.e($indoorFilter->name);
        } else {
            $header .= ' · '.$indoorCount.' '.($indoorCount === 1 ? 'indoor' : 'indoors');
        }
        if ($stateKey !== null) {
            $header .= ' · '.PlantState::labelForKey($stateKey);
        }

        $text = $header;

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
            /** @var Indoor $indoor */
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
            $label = $number.'. '.$plant->name;
            $plantButtons[] = Keyboard::inlineButton([
                'text' => ActionText::limit($label, self::LABEL_LIMIT),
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
                    'callback_data' => $this->pageCallback($page - 1, $indoorId, $stateKey),
                ]);
            }
            if ($page < $pages - 1) {
                $navButtons[] = Keyboard::inlineButton([
                    'text' => 'Siguiente ➡️',
                    'callback_data' => $this->pageCallback($page + 1, $indoorId, $stateKey),
                ]);
            }
            if ($navButtons !== []) {
                $keyboard->row($navButtons);
            }
        }

        $keyboard->row($this->filterButtons($indoorId !== null || $stateKey !== null));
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

    /**
     * @return array{text: string, keyboard: Keyboard}|null
     */
    public function renderIndoorMenu(Tenant $tenant): ?array
    {
        $indoors = $tenant->indoors()
            ->withCount(['plants as active_plants_count' => fn ($q) => $q->where('state', '!=', 'muerta')])
            ->orderBy('name')
            ->get()
            ->filter(fn (Indoor $indoor) => $indoor->active_plants_count > 0)
            ->values();

        if ($indoors->isEmpty()) {
            return null;
        }

        $keyboard = Keyboard::make()->inline();
        foreach ($indoors as $indoor) {
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '🏠 '.ActionText::limit($indoor->name, 28).' ('.$indoor->active_plants_count.')',
                    'callback_data' => 'plants_indoor:'.$indoor->id.':0',
                ]),
            ]);
        }
        $keyboard->row([
            Keyboard::inlineButton(['text' => '🌱 Todas', 'callback_data' => 'plants_page:0']),
        ]);

        return [
            'text' => "🌱 <b>Mis plantas</b>\n\nElegí un indoor para filtrar:",
            'keyboard' => $keyboard,
        ];
    }

    /**
     * @return array{text: string, keyboard: Keyboard}|null
     */
    public function renderStateMenu(Tenant $tenant): ?array
    {
        $indoors = $tenant->indoors()->with('plants')->get();
        $counts = [];
        foreach ($indoors as $indoor) {
            foreach ($indoor->plants->where('state', '!=', 'muerta') as $plant) {
                $key = PlantState::key($plant->state);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        if ($counts === []) {
            return null;
        }

        $keyboard = Keyboard::make()->inline();
        foreach (PlantState::filterable() as $key => $label) {
            if (empty($counts[$key])) {
                continue;
            }
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => $label.' ('.$counts[$key].')',
                    'callback_data' => 'plants_state:'.$key.':0',
                ]),
            ]);
        }
        $keyboard->row([
            Keyboard::inlineButton(['text' => '🌱 Todas', 'callback_data' => 'plants_page:0']),
        ]);

        return [
            'text' => "🌱 <b>Mis plantas</b>\n\nElegí un estado para filtrar:",
            'keyboard' => $keyboard,
        ];
    }

    private function pageCallback(int $page, ?int $indoorId, ?string $stateKey): string
    {
        if ($indoorId !== null) {
            return 'plants_indoor:'.$indoorId.':'.$page;
        }
        if ($stateKey !== null) {
            return 'plants_state:'.$stateKey.':'.$page;
        }

        return 'plants_page:'.$page;
    }

    /** @return list<array> */
    private function filterButtons(bool $hasFilter): array
    {
        $buttons = [
            Keyboard::inlineButton(['text' => '🏠 Por indoor', 'callback_data' => 'plants_filter:indoor']),
            Keyboard::inlineButton(['text' => '🌸 Por estado', 'callback_data' => 'plants_filter:state']),
        ];

        if ($hasFilter) {
            $buttons[] = $this->clearFilterButton();
        }

        return $buttons;
    }

    private function clearFilterButton()
    {
        return Keyboard::inlineButton(['text' => '✖️ Quitar filtro', 'callback_data' => 'plants_page:0']);
    }
}
