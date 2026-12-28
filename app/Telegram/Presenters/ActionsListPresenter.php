<?php

namespace App\Telegram\Presenters;

use App\Models\Action;
use App\Models\ActionType;
use App\Models\Indoor;
use App\Models\Plant;
use App\Models\Tenant;
use App\Support\ActionText;
use App\Support\TelegramDate;
use Telegram\Bot\Keyboard\Keyboard;

/**
 * Texto + botones del listado de acciones del tenant, paginado de a 5.
 *
 * Soporta filtro por indoor (`actions_indoor:<id>:<page>`) y por tipo
 * (`actions_type:<id>:<page>`). Botones con label truncado para no desbordar.
 */
final class ActionsListPresenter
{
    public const LIMIT = 5;

    /**
     * @return array{text: string, keyboard: Keyboard, page: int, pages: int, total: int}|null
     *         null si no hay acciones.
     */
    public function render(Tenant $tenant, int $page = 0, ?int $indoorId = null, ?int $typeId = null): ?array
    {
        $indoor = $indoorId !== null
            ? Indoor::where('tenant_id', $tenant->id)->find($indoorId)
            : null;
        if ($indoorId !== null && ! $indoor) {
            $indoorId = null;
        }

        $type = $typeId !== null ? ActionType::find($typeId) : null;
        if ($typeId !== null && ! $type) {
            $typeId = null;
        }

        $baseQuery = fn () => $tenant->actions()
            ->when($indoorId, fn ($q) => $q->where('indoor_id', $indoorId))
            ->when($typeId, fn ($q) => $q->where('action_type_id', $typeId));

        $total = $baseQuery()->count();
        if ($total === 0) {
            return null;
        }

        $pages = (int) max(1, ceil($total / self::LIMIT));
        $page = max(0, min($page, $pages - 1));
        $offset = $page * self::LIMIT;

        $actions = $baseQuery()
            ->with(['indoor', 'action_type', 'plants'])
            ->orderByDesc('action_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->skip($offset)
            ->take(self::LIMIT)
            ->get()
            ->map(function (Action $action) {
                if (isset($action->data['plants'])) {
                    $action->setRelation('plants', $action->plants->merge(
                        Plant::findMany($action->data['plants'])
                    )->unique());
                }

                return $action;
            });

        if ($actions->isEmpty()) {
            return null;
        }

        $header = '📋 <b>Últimas acciones</b>';
        if ($indoor) {
            $header .= ' · 🏠 '.e($indoor->name);
        } elseif ($type) {
            $header .= ' · '.ActionText::typeWithIcon((int) $type->id, $type->name);
        }

        $first = $offset + 1;
        $last = $offset + $actions->count();
        $header .= ' · '.$first.'–'.$last.' de '.$total;
        if ($pages > 1) {
            $header .= ' · Página '.($page + 1).'/'.$pages;
        }

        $lines = [$header, ''];

        foreach ($actions as $action) {
            $indoorName = e($action->indoor->name ?? 'Sin indoor');
            $when = TelegramDate::dateOnlyRelative($action->action_date);
            $plants = ActionText::plantsLabel($action->plants->count());

            $lines[] = ActionText::headline($action);
            $lines[] = '   🌱 '.$plants.' · 🏠 '.$indoorName.' · 🕒 '.$when;
            $lines[] = '';
        }

        $lines[] = 'Seleccioná una acción para ver el detalle:';

        $keyboard = Keyboard::make()->inline();

        foreach ($actions as $action) {
            $label = ActionText::typeWithIcon((int) $action->action_type_id, $action->action_type?->name)
                .' · '.ActionText::detail($action)
                .' — '.TelegramDate::dateOnlyRelative($action->action_date);

            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => ActionText::limit($label, 42),
                    'callback_data' => 'actiondetails:'.$action->id,
                ]),
            ]);
        }

        if ($pages > 1) {
            $navButtons = [];
            if ($page > 0) {
                $navButtons[] = Keyboard::inlineButton([
                    'text' => '⬅️ Anterior',
                    'callback_data' => $this->pageCallback($page - 1, $indoorId, $typeId),
                ]);
            }
            if ($page < $pages - 1) {
                $navButtons[] = Keyboard::inlineButton([
                    'text' => 'Siguiente ➡️',
                    'callback_data' => $this->pageCallback($page + 1, $indoorId, $typeId),
                ]);
            }
            if ($navButtons !== []) {
                $keyboard->row($navButtons);
            }
        }

        $keyboard->row([
            Keyboard::inlineButton(['text' => '🏠 Por indoor', 'callback_data' => 'actions_filter:indoor']),
            Keyboard::inlineButton(['text' => '🧩 Por tipo', 'callback_data' => 'actions_filter:type']),
        ]);

        if ($indoorId !== null || $typeId !== null) {
            $keyboard->row([
                Keyboard::inlineButton(['text' => '✖️ Quitar filtro', 'callback_data' => 'actions_page:0']),
            ]);
        }

        return [
            'text' => implode("\n", $lines),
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
        $indoors = Indoor::where('tenant_id', $tenant->id)
            ->withCount('actions')
            ->orderBy('name')
            ->get()
            ->filter(fn (Indoor $indoor) => $indoor->actions_count > 0)
            ->values();

        if ($indoors->isEmpty()) {
            return null;
        }

        $keyboard = Keyboard::make()->inline();
        foreach ($indoors as $indoor) {
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '🏠 '.ActionText::limit($indoor->name, 28).' ('.$indoor->actions_count.')',
                    'callback_data' => 'actions_indoor:'.$indoor->id.':0',
                ]),
            ]);
        }
        $keyboard->row([
            Keyboard::inlineButton(['text' => '📋 Todas', 'callback_data' => 'actions_page:0']),
        ]);

        return [
            'text' => "📋 <b>Últimas acciones</b>\n\nElegí un indoor para filtrar:",
            'keyboard' => $keyboard,
        ];
    }

    /**
     * @return array{text: string, keyboard: Keyboard}|null
     */
    public function renderTypeMenu(Tenant $tenant): ?array
    {
        $counts = $tenant->actions()
            ->selectRaw('action_type_id, count(*) as total')
            ->groupBy('action_type_id')
            ->pluck('total', 'action_type_id');

        if ($counts->isEmpty()) {
            return null;
        }

        $types = ActionType::whereIn('id', $counts->keys())->orderBy('id')->get();
        $keyboard = Keyboard::make()->inline();
        foreach ($types as $type) {
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => ActionText::typeWithIcon((int) $type->id, $type->name).' ('.$counts[$type->id].')',
                    'callback_data' => 'actions_type:'.$type->id.':0',
                ]),
            ]);
        }
        $keyboard->row([
            Keyboard::inlineButton(['text' => '📋 Todas', 'callback_data' => 'actions_page:0']),
        ]);

        return [
            'text' => "📋 <b>Últimas acciones</b>\n\nElegí un tipo para filtrar:",
            'keyboard' => $keyboard,
        ];
    }

    private function pageCallback(int $page, ?int $indoorId, ?int $typeId): string
    {
        if ($indoorId !== null) {
            return 'actions_indoor:'.$indoorId.':'.$page;
        }
        if ($typeId !== null) {
            return 'actions_type:'.$typeId.':'.$page;
        }

        return 'actions_page:'.$page;
    }
}
