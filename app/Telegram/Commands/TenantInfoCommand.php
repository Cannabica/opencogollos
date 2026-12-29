<?php

namespace App\Telegram\Commands;

use App\Models\CropPlan;
use App\Models\Seed;
use App\Models\TelegramUserTenant;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TelegramDate;
use Log;
use Telegram\Bot\Commands\Command;
use Telegram\Bot\Keyboard\Keyboard;

class TenantInfoCommand extends Command
{
    use ChecksTelegramExpiration;

    protected string $name = 'tenantinfo';
    protected string $description = 'Obtiene información del tenant actual';

    public function handle()
    {
        try {
            $telegramUserId = $this->getUpdate()->getMessage()->getFrom()->getId();

            $existingAssociation = $this->checkTelegramAssociation($telegramUserId);
            if (!$existingAssociation) {
                $this->replyWithMessage([
                    'text' => '🔒 Tu asociación venció o no existe. Renovala con /auth TU_TOKEN.',
                    'parse_mode' => 'HTML',
                ]);
                return;
            }

            $tenant = Tenant::find($existingAssociation->tenant_id);

            if (!$tenant) {
                $this->replyWithMessage([
                    'text' => '❌ Primero debes autenticarte con /auth TU_TOKEN',
                    'parse_mode' => 'HTML',
                ]);
                return;
            }

            $indoors = $tenant->indoors()
                ->withCount([
                    'plants as active_plants_count' => fn ($query) => $query->where('state', '!=', 'muerta'),
                ])
                ->orderBy('name')
                ->get();

            $totalPlants = $indoors->sum('active_plants_count');
            $ownSeeds = Seed::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count();
            $cropPlans = CropPlan::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count();

            $telegramUsers = TelegramUserTenant::where('tenant_id', $tenant->id)
                ->select('telegram_username', 'telegram_user_id')
                ->distinct()
                ->get();

            $webUsers = User::where('tenant_id', $tenant->id)
                ->select('name', 'email')
                ->get();

            $lines = [
                '👤 <b>Mi grupo</b>',
                '',
                '🏷️ <b>Nombre:</b> '.e($tenant->name ?: 'Sin nombre'),
            ];

            if ($tenant->created_at) {
                $lines[] = '📅 <b>Creado:</b> '.TelegramDate::format($tenant->created_at);
            }

            $lines[] = '🏠 <b>Indoors:</b> '.$indoors->count();
            $lines[] = '🌱 <b>Plantas activas:</b> '.$totalPlants;
            $lines[] = '🌰 <b>Semillas propias:</b> '.$ownSeeds;
            $lines[] = '📋 <b>Planes de cultivo:</b> '.$cropPlans;
            $lines[] = '';

            $lines[] = '👥 <b>Usuarios Telegram ('.$telegramUsers->count().'):</b>';
            if ($telegramUsers->isEmpty()) {
                $lines[] = '• Sin usuarios vinculados';
            } else {
                foreach ($telegramUsers as $user) {
                    $username = trim((string) $user->telegram_username);
                    $label = $username !== '' ? '@'.ltrim($username, '@') : 'Usuario';
                    $lines[] = '• '.e($label).' ('.e((string) $user->telegram_user_id).')';
                }
            }

            $lines[] = '';
            $lines[] = '💻 <b>Usuarios web ('.$webUsers->count().'):</b>';
            if ($webUsers->isEmpty()) {
                $lines[] = '• Sin usuarios web';
            } else {
                foreach ($webUsers as $user) {
                    $name = trim((string) $user->name);
                    $email = trim((string) $user->email);
                    $lines[] = '• '.e($name !== '' ? $name : 'Sin nombre').($email !== '' ? ' · '.e($email) : '');
                }
            }

            $lines[] = '';
            $lines[] = '🏠 <b>Plantas por indoor:</b>';
            if ($indoors->isEmpty()) {
                $lines[] = '• Todavía no hay indoors cargados';
            } else {
                foreach ($indoors as $indoor) {
                    $count = (int) $indoor->active_plants_count;
                    $lines[] = '• '.e($indoor->name).' — '.$count.' '.($count === 1 ? 'planta' : 'plantas');
                }
            }

            $keyboard = Keyboard::make()->inline();
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '🌱 Mis plantas',
                    'callback_data' => 'plants_page:0',
                ]),
                Keyboard::inlineButton([
                    'text' => '📋 Últimas acciones',
                    'callback_data' => 'actions_page:0',
                ]),
            ]);

            $this->replyWithMessage([
                'text' => implode("\n", $lines),
                'parse_mode' => 'HTML',
                'reply_markup' => $keyboard,
            ]);

        } catch (\Exception $e) {
            $this->replyWithMessage([
                'text' => '❌ Error: '.htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'),
                'parse_mode' => 'HTML',
            ]);
            Log::error('TenantInfoCommand error: '.$e->getMessage());
        }
    }
}
