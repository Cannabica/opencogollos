<?php

namespace App\Telegram\Presenters;

use App\Models\Plant;
use App\Models\Tenant;
use App\Support\ActionText;
use App\Support\TelegramDate;
use Telegram\Bot\Keyboard\Keyboard;

/**
 * Texto + botones de las últimas 5 acciones del tenant.
 *
 * Lo usan `/acciones` (y el botón "Últimas acciones") y el callback
 * `actions_page:0` del botón "Volver a acciones" en los detalles.
 * Formato compacto y en español; sin IDs ni "Registrar ...".
 */
final class ActionsListPresenter
{
    public const LIMIT = 5;

    /**
     * @return array{text: string, keyboard: Keyboard}|null null si no hay acciones.
     */
    public function render(Tenant $tenant): ?array
    {
        $recentActions = $tenant->actions()
            ->with(['indoor', 'action_type', 'plants'])
            ->orderByDesc('action_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->take(self::LIMIT)
            ->get()
            ->map(function ($action) {
                if (isset($action->data['plants'])) {
                    $action->plants = $action->plants->merge(
                        Plant::findMany($action->data['plants'])
                    )->unique();
                }

                return $action;
            });

        if ($recentActions->isEmpty()) {
            return null;
        }

        $total = $tenant->actions()->count();
        $header = '📋 <b>Últimas acciones</b>';
        if ($total > $recentActions->count()) {
            $header .= ' ('.$recentActions->count().' de '.$total.')';
        }

        $lines = [$header, ''];

        foreach ($recentActions as $action) {
            $indoorName = e($action->indoor->name ?? 'Sin indoor');
            $when = TelegramDate::dateOnlyRelative($action->action_date);
            $plants = ActionText::plantsLabel($action->plants->count());

            $lines[] = ActionText::headline($action);
            $lines[] = '   🌱 '.$plants.' · 🏠 '.$indoorName.' · 🕒 '.$when;
            $lines[] = '';
        }

        $lines[] = 'Seleccioná una acción para ver el detalle:';

        $keyboard = Keyboard::make()->inline();

        foreach ($recentActions as $action) {
            $label = ActionText::typeWithIcon((int) $action->action_type_id, $action->action_type?->name)
                .' · '.ActionText::limit(ActionText::detail($action), 28)
                .' — '.TelegramDate::dateOnlyRelative($action->action_date);

            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => e($label),
                    'callback_data' => 'actiondetails:'.$action->id,
                ]),
            ]);
        }

        return ['text' => implode("\n", $lines), 'keyboard' => $keyboard];
    }
}
