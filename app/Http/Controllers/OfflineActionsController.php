<?php

namespace App\Http\Controllers;

use App\Filament\Tenant\Resources\Actions\Services\ActionRecordService;
use App\Filament\Tenant\Resources\ActionsResource;
use App\Models\ActionType;
use App\Models\Indoor;
use App\Models\Plant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

/**
 * Acciones cargadas sin conexión (PWA, Fase 3 punto 15).
 *
 * La pantalla `/offline/accion` (precacheada por el service worker) deja cargar una acción
 * sin señal: guarda el JSON en localStorage (cola `oi_acciones_pendientes`) y, cuando vuelve
 * la red, el navegador manda la cola acá (ver resources/views/pwa/offline-queue.blade.php).
 *
 *  - `catalogo`: lo mínimo para armar el formulario sin servidor (indoor del grupo, plantas
 *    vivas por indoor y tipos de acción, más las listas fijas que usa el form del panel).
 *    El formulario offline lo guarda en localStorage mientras hay conexión.
 *  - `store`: crea la acción con el MISMO servicio que el panel (ActionRecordService) y
 *    dispara el mismo trigger (ActionsResource::executeActionTrigger), así una acción
 *    cargada sin señal queda igual a una cargada en el panel (riego → planta regada,
 *    aplicación → recordatorio programado, trasplante → maceta nueva, etc.).
 *
 * Seguridad: todo se valida contra el grupo del usuario logueado — el indoor tiene que ser
 * suyo, las plantas del indoor elegido y el tipo de acción de su catálogo. Una acción de la
 * cola no puede escribir en otro grupo aunque el celular haya quedado con datos de antes.
 */
class OfflineActionsController extends Controller
{
    public const TIPOS_RIEGO = ['liters', 'timer'];

    public const TIPOS_APLICACION = ['vege', 'flora', 'plantula', 'plague', 'soap', 'other'];

    public const RECORDATORIOS = ['none', '1d', '7d', '14d', '5s'];

    public const MACETAS = ['Geotextiles', 'Plásticas', 'Bolsones'];

    public const CAPACIDADES = [3, 5, 7, 10, 12, 15, 20, 30, 40, 50, 75];

    public const ESTADOS = ['Etapa de Germinación', 'Etapa de Plantula', 'Etapa Vegetativa', 'Etapa Floracion'];

    public const PODAS = ['excess', 'dry', 'apical', 'topping', 'scrog'];

    public const RIEGOS = ['liters' => 'Litros fijos', 'timer' => 'Riego con timer'];

    public const APLICACIONES = [
        'vege' => 'Producto para etapa vegetativa',
        'flora' => 'Producto para etapa de floracion',
        'plantula' => 'Producto para etapa de plantula',
        'plague' => 'Anti-plaga',
        'soap' => 'Lavado con jabón potásico',
        'other' => 'Otro',
    ];

    public const RECORDATORIO_NOMBRES = [
        'none' => 'No',
        '1d' => 'En 1 día',
        '7d' => 'En 7 días',
        '14d' => 'En 14 días',
        '5s' => 'En 5 segundos (DEBUG)',
    ];

    public const PODA_NOMBRES = [
        'excess' => 'Excedente de hojas',
        'dry' => 'Hojas amarillentas o secas',
        'apical' => 'Apical',
        'topping' => 'Topping',
        'scrog' => 'Scrog',
    ];

    public function catalogo(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $indoor = Indoor::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']);

        $plantas = Plant::query()
            ->whereIn('indoor_id', $indoor->pluck('id'))
            ->where('state', '!=', 'muerta')
            ->orderBy('name')
            ->get(['id', 'name', 'indoor_id'])
            ->groupBy('indoor_id')
            ->map(fn ($lista) => $lista->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values())
            ->toArray();

        return response()->json([
            'indoor' => $indoor->map(fn ($i) => ['id' => $i->id, 'name' => $i->name])->values(),
            'plantas' => (object) $plantas,
            'tipos' => ActionType::orderBy('id')->pluck('name', 'id'),
            'reglas' => [
                'riegos' => self::RIEGOS,
                'aplicaciones' => self::APLICACIONES,
                'recordatorios' => self::RECORDATORIO_NOMBRES,
                'macetas' => self::MACETAS,
                'capacidades' => self::CAPACIDADES,
                'estados' => self::ESTADOS,
                'podas' => self::PODA_NOMBRES,
            ],
            'generado' => now()->toIso8601String(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $datos = $request->input('datos');

        if (! is_array($datos)) {
            return response()->json(['ok' => false, 'message' => 'Falta el contenido de la acción.'], 422);
        }

        $payload = [
            'action_date' => $datos['action_date'] ?? null,
            'indoor_id' => isset($datos['indoor_id']) ? (int) $datos['indoor_id'] : null,
            'action_type_id' => isset($datos['action_type_id']) ? (int) $datos['action_type_id'] : null,
            'plants' => array_values(array_filter(array_map('intval', (array) ($datos['plants'] ?? [])))),
            'data' => is_array($datos['data'] ?? null) ? $datos['data'] : [],
        ];

        $validador = Validator::make($payload, [
            'action_date' => ['required', 'date'],
            'indoor_id' => ['required', 'integer'],
            'action_type_id' => ['required', 'integer'],
            'plants' => ['required', 'array', 'min:1'],
            'plants.*' => ['integer'],
            'data' => ['array'],
        ]);

        if ($validador->fails()) {
            return response()->json([
                'ok' => false,
                'message' => 'La acción está incompleta: ' . $validador->errors()->first(),
                'errors' => $validador->errors()->toArray(),
            ], 422);
        }

        // El indoor tiene que ser del grupo del usuario (el celular pudo quedar con datos
        // de otro grupo o de antes de un cambio de cuenta).
        $indoor = Indoor::find($payload['indoor_id']);
        if (! $indoor || (int) $indoor->tenant_id !== (int) $user->tenant_id) {
            return response()->json(['ok' => false, 'message' => 'El lugar elegido no corresponde a tu grupo.'], 403);
        }

        // Las plantas tienen que ser de ese indoor y estar vivas (como el selector del panel).
        $validas = Plant::where('indoor_id', $indoor->id)
            ->where('state', '!=', 'muerta')
            ->whereIn('id', $payload['plants'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (count($validas) !== count($payload['plants'])) {
            return response()->json([
                'ok' => false,
                'message' => 'Alguna de las plantas elegidas no está en ese lugar o ya no está viva.',
            ], 422);
        }

        $tipo = ActionType::find($payload['action_type_id']);
        if (! $tipo) {
            return response()->json(['ok' => false, 'message' => 'El tipo de acción ya no existe.'], 422);
        }

        $errorDatos = $this->validarDatosPorTipo($payload['action_type_id'], $payload['data']);
        if ($errorDatos !== null) {
            return response()->json(['ok' => false, 'message' => $errorDatos], 422);
        }

        // Idempotencia: si el celular reenvía una acción que ya se creó (se cortó la respuesta),
        // devolvemos la misma y no duplicamos.
        $clave = $request->input('clave');
        $clave = is_string($clave) && $clave !== '' ? substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $clave), 0, 64) : null;
        if ($clave && Cache::has('offline_accion:' . $clave)) {
            return response()->json(['ok' => true, 'id' => Cache::get('offline_accion:' . $clave), 'duplicada' => true]);
        }

        $accion = (new ActionRecordService())->handleRecordCreation($payload);
        ActionsResource::executeActionTrigger($accion);

        if ($clave) {
            Cache::put('offline_accion:' . $clave, $accion->id, now()->addDays(7));
        }

        return response()->json(['ok' => true, 'id' => $accion->id]);
    }

    /**
     * Reglas por tipo de acción (las mismas que tiene el formulario del panel).
     *
     * @param  array<string, mixed>  $data
     */
    private function validarDatosPorTipo(int $tipo, array $data): ?string
    {
        switch ($tipo) {
            case 1: // Riego
                $riego = $data['irrigation'] ?? [];
                $modo = $riego['irrigation_type'] ?? null;
                if (! in_array($modo, self::TIPOS_RIEGO, true)) {
                    return 'Elegí el tipo de riego.';
                }
                $valor = $modo === 'liters' ? ($riego['liters'] ?? null) : ($riego['timer'] ?? null);
                if (! is_numeric($valor) || (float) $valor <= 0) {
                    return $modo === 'liters'
                        ? 'Los litros de riego tienen que ser mayores a 0.'
                        : 'Los minutos del timer tienen que ser mayores a 0.';
                }
                break;

            case 2: // Poda
                $podas = (array) ($data['pruning']['pruning_type'] ?? []);
                $invalidas = array_diff($podas, array_keys(self::PODA_NOMBRES));
                if ($invalidas) {
                    return 'Hay un tipo de poda desconocido.';
                }
                break;

            case 3: // Aplicación de producto
                $app = $data['product_application'] ?? [];
                if (! in_array($app['application_type'] ?? null, self::TIPOS_APLICACION, true)) {
                    return 'Elegí el tipo de producto.';
                }
                $recordatorio = $app['reminder_time'] ?? 'none';
                if (! in_array($recordatorio, self::RECORDATORIOS, true)) {
                    return 'El recordatorio elegido no es válido.';
                }
                if ($recordatorio === '5s' && ! config('app.debug')) {
                    return 'El recordatorio de 5 segundos es sólo para debug.';
                }
                break;

            case 4: // Trasplante
                $tras = $data['transplant'] ?? [];
                if (! in_array($tras['new_flowerpot'] ?? null, self::MACETAS, true)) {
                    return 'Elegí el tipo de maceta nueva.';
                }
                if (! in_array((int) ($tras['new_capacity'] ?? 0), self::CAPACIDADES, true)) {
                    return 'Elegí la capacidad nueva.';
                }
                break;

            case 7: // Cambio de estado
                if (! in_array($data['change_state']['state'] ?? null, self::ESTADOS, true)) {
                    return 'Elegí el estado nuevo.';
                }
                break;
        }

        return null;
    }
}
