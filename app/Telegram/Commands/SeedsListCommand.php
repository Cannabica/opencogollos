<?php

namespace App\Telegram\Commands;

use App\Models\Plant;
use App\Models\Seed;
use App\Models\Tenant;
use App\Support\ActionText;
use Log;
use Telegram\Bot\Commands\Command;
use Telegram\Bot\Keyboard\Keyboard;

class SeedsListCommand extends Command
{
    use ChecksTelegramExpiration;

    protected string $name = 'seedslist';
    protected string $description = 'Lista las semillas disponibles para el cultivo del tenant';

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

            // Las semillas globales tienen tenant_id NULL y el scope del tenant las permite
            // (allowGlobal). Antes se filtraba sólo tenant_id = X y el bot decía "no hay
            // semillas" aunque las plantas del grupo usaran semillas del catálogo global.
            $usedIds = Plant::withoutGlobalScopes()
                ->whereHas('indoor', fn ($query) => $query->where('tenant_id', $tenant->id))
                ->whereNotNull('seed_id')
                ->pluck('seed_id')
                ->unique()
                ->values();

            $ownSeeds = Seed::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->orderBy('name')
                ->get();

            $usedSeeds = Seed::withoutGlobalScopes()
                ->whereIn('id', $usedIds)
                ->orderBy('name')
                ->get();

            $globalCount = Seed::withoutGlobalScopes()->whereNull('tenant_id')->count();

            $relevant = $ownSeeds->concat($usedSeeds)->unique('id')->sortBy('name')->values();

            if ($relevant->isEmpty()) {
                $lines = [
                    '🌰 <b>Mis semillas</b>',
                    '',
                    'Todavía no tenés semillas propias ni plantas con semilla asociada.',
                ];
                if ($globalCount > 0) {
                    $lines[] = 'Hay '.$globalCount.' semillas en el catálogo global disponibles para tus plantas.';
                }
                $lines[] = 'Podés cargar semillas propias desde el panel web.';

                $this->replyWithMessage([
                    'text' => implode("\n", $lines),
                    'parse_mode' => 'HTML',
                ]);
                return;
            }

            $usedCount = $usedSeeds->count();
            $ownCount = $ownSeeds->count();

            $lines = [
                '🌰 <b>Mis semillas</b>',
                '',
                '🌱 <b>Usadas en tu cultivo:</b> '.$usedCount.' · <b>Propias:</b> '.$ownCount.' · <b>Catálogo global:</b> '.$globalCount,
                '',
            ];

            $shown = 0;
            $limit = 20;

            foreach ($relevant as $seed) {
                if ($shown >= $limit) {
                    break;
                }

                $origin = $seed->isGlobal() ? 'Catálogo' : 'Propia';
                $lines[] = '• <b>'.e($seed->name).'</b> — '.e($this->seedTypeLabel($seed->seed_type)).' · '.$origin;

                $details = [];
                if ($seed->ratio_thc !== null) {
                    $details[] = 'THC '.ActionText::number($seed->ratio_thc).'%';
                }
                if ($seed->ratio_cbd !== null) {
                    $details[] = 'CBD '.ActionText::number($seed->ratio_cbd).'%';
                }
                if ($seed->flowering_time) {
                    $details[] = 'Floración '.ActionText::number($seed->flowering_time).' sem.';
                }
                if (filled($seed->provider)) {
                    $details[] = 'Proveedor: '.e($seed->provider);
                }
                if ($seed->aprobado_inase) {
                    $details[] = 'INASE ✅';
                }

                if ($details !== []) {
                    $lines[] = '   '.implode(' · ', $details);
                }

                $shown++;
            }

            if ($relevant->count() > $limit) {
                $lines[] = '';
                $lines[] = '… y '.($relevant->count() - $limit).' semillas más.';
            }

            $keyboard = Keyboard::make()->inline();
            $keyboard->row([
                Keyboard::inlineButton([
                    'text' => '🌱 Mis plantas',
                    'callback_data' => 'plants_page:0',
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
            Log::error('SeedsListCommand error: '.$e->getMessage());
        }
    }

    private function seedTypeLabel(?string $type): string
    {
        $type = trim((string) $type);

        if ($type === '') {
            return 'Sin tipo';
        }

        return strtr(ucfirst($type), [
            'Fotoperiodica' => 'Fotoperiódica',
            'Automatica' => 'Automática',
        ]);
    }
}
