<?php

namespace Tests\Feature\Telegram;

use App\Models\Action;
use App\Models\ActionType;
use App\Models\Indoor;
use App\Models\Plant;
use App\Models\Seed;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\TelegramUserTenant;
use App\Services\TelegramObservationService;
use App\Services\TenantTokenService;
use App\Support\TenantContext;
use App\Telegram\UpdateRouter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Telegram\Bot\BotsManager;
use Telegram\Bot\Objects\Update;
use Tests\Support\FakeTelegramHttpClient;
use Tests\TestCase;

/**
 * Flujo foto -> observación, arreglos de /auth y mejoras de interacción del bot tenant
 * (menú de /start, ayuda curada, texto libre). Todo sin red con FakeTelegramHttpClient.
 */
class ObservationFlowTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT_A = 111111111;

    private const CHAT_B = 222222222;

    private const FOTO_MSG_ID = 20;

    private const BOTONES_MSG_ID = 21;

    private FakeTelegramHttpClient $fake;

    private ActionType $observacion;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::forget();

        $this->fake = new FakeTelegramHttpClient;

        config([
            'telegram.http_client_handler' => $this->fake,
            'telegram.base_bot_url' => 'http://emulador.test/bot',
            'telegram.bots.default.token' => 'emulador-cultivador',
        ]);

        $this->app->instance(BotsManager::class, new BotsManager(config('telegram')));

        // El handler usa el id fijo 5 para "Observación con foto" (igual que producción).
        // Se inserta con id explícito para no depender de la secuencia de autoincremento.
        if (! DB::table('action_types')->where('id', 5)->exists()) {
            DB::table('action_types')->insert([
                'id' => 5,
                'name' => 'Observación con foto',
                'action_class' => 'App\\Utilities\\PlantActions\\RegisterState',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $this->observacion = ActionType::withoutGlobalScopes()->findOrFail(5);

        cache()->flush();
    }

    protected function tearDown(): void
    {
        TenantContext::forget();

        parent::tearDown();
    }

    private function grupo(string $nombre, int $chatId): array
    {
        $tenant = Tenant::factory()->create(['name' => 'GRUPO-'.$nombre, 'active' => true]);

        $indoor = Indoor::create([
            'name' => 'INDOOR-'.$nombre, 'large' => 2, 'width' => 2, 'height' => 2,
            'tenant_id' => $tenant->id, 'fans' => ['f1'], 'lamps' => ['l1'],
        ]);

        $seed = Seed::create([
            'name' => 'SEMILLA-'.$nombre, 'tenant_id' => $tenant->id, 'seed_type' => 'auto',
            'flowering_time' => 60, 'ratio_thc' => 20, 'ratio_cbd' => 1,
        ]);

        $plant = Plant::create([
            'name' => 'PLANTA-'.$nombre, 'seed_id' => $seed->id, 'indoor_id' => $indoor->id,
            'state' => 'Vegetativa', 'flowerpot' => '11L', 'capacity' => 11,
        ]);

        TelegramUserTenant::create([
            'telegram_user_id' => $chatId,
            'tenant_id' => $tenant->id,
            'telegram_username' => 'chat-'.$nombre,
            'expires_at' => now()->addDay(),
        ]);

        return compact('tenant', 'indoor', 'seed', 'plant');
    }

    private function updateDeTexto(string $texto, int $chatId, bool $comoComando = true): Update
    {
        $message = [
            'message_id' => 10,
            'date' => time(),
            'text' => $texto,
            'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'Tester'],
            'chat' => ['id' => $chatId, 'type' => 'private', 'first_name' => 'Tester'],
        ];

        if ($comoComando) {
            $nombre = (string) strtok($texto, ' ');
            $message['entities'] = [[
                'offset' => 0,
                'length' => strlen($nombre),
                'type' => 'bot_command',
            ]];
        }

        return new Update([
            'update_id' => 1,
            'message' => $message,
        ]);
    }

    private function updateDeFoto(int $chatId): Update
    {
        return new Update([
            'update_id' => 3,
            'message' => [
                'message_id' => self::FOTO_MSG_ID,
                'date' => time(),
                'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'Tester'],
                'chat' => ['id' => $chatId, 'type' => 'private', 'first_name' => 'Tester'],
                'photo' => [
                    ['file_id' => 'foto-chica', 'file_unique_id' => 'u1', 'width' => 90, 'height' => 60, 'file_size' => 500],
                    ['file_id' => 'foto-grande', 'file_unique_id' => 'u2', 'width' => 600, 'height' => 400, 'file_size' => 1955],
                ],
            ],
        ]);
    }

    private function updateDeCallback(string $data, int $chatId, string $textoDelMensaje = '', ?int $replyToMessageId = null): Update
    {
        $message = [
            'message_id' => self::BOTONES_MSG_ID,
            'date' => time(),
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'text' => $textoDelMensaje,
        ];

        if ($replyToMessageId !== null) {
            $message['reply_to_message'] = [
                'message_id' => $replyToMessageId,
                'date' => time(),
                'chat' => ['id' => $chatId, 'type' => 'private'],
            ];
        }

        return new Update([
            'update_id' => 2,
            'callback_query' => [
                'id' => 'callback-1',
                'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'Tester'],
                'chat_instance' => '1',
                'data' => $data,
                'message' => $message,
            ],
        ]);
    }

    private function ruta(Update $update): void
    {
        app(UpdateRouter::class)->route($update);
    }

    private function correrComando(string $nombre, Update $update): void
    {
        app(BotsManager::class)->bot('default')->triggerCommand($nombre, $update);
    }

    private function respuestas(): string
    {
        return implode("\n", $this->fake->texts());
    }

    private function accionesDeObservacion(?int $tenantId = null): int
    {
        $query = Action::withoutGlobalScope(TenantScope::class)
            ->where('action_type_id', $this->observacion->id);

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        return $query->count();
    }

    /** Deja el flujo en el paso "ask_description" (foto -> indoor -> plantas). */
    private function llegarAPedirDescripcion(array $grupo, int $chatId): void
    {
        $this->ruta($this->updateDeFoto($chatId));
        $this->ruta($this->updateDeCallback('select_indoor:'.$grupo['indoor']->id, $chatId, '', self::FOTO_MSG_ID));
        $this->ruta($this->updateDeCallback('select_plants:all', $chatId));
    }

    // ------------------------------------------------------------------
    // Flujo foto -> observación completo
    // ------------------------------------------------------------------

    public function test_flujo_completo_con_texto_crea_la_observacion_con_plantas(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);

        $this->llegarAPedirDescripcion($grupo, self::CHAT_A);

        $estado = cache()->get(TelegramObservationService::CACHE_PREFIX.self::CHAT_A);
        $this->assertSame('ask_description', $estado['step'] ?? null);

        // El prompt ofrece guardar sin descripción o cancelar.
        $prompt = json_encode($this->fake->lastCall()['params'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Guardar sin descripción', $prompt);
        $this->assertStringContainsString('confirm_observation_skip', $prompt);
        $this->assertStringContainsString('cancel_observation', $prompt);

        $descripcion = 'Hojas amarillas en la punta, riego normal';
        $this->ruta($this->updateDeTexto($descripcion, self::CHAT_A, false));

        $this->assertSame(1, $this->accionesDeObservacion($grupo['tenant']->id));

        $accion = Action::withoutGlobalScope(TenantScope::class)
            ->where('action_type_id', $this->observacion->id)
            ->firstOrFail();

        $this->assertSame($grupo['indoor']->id, $accion->indoor_id);
        $this->assertSame($descripcion, $accion->data['observation']['comments'] ?? null);
        $this->assertArrayHasKey('image', $accion->data['observation']);
        $this->assertSame([$grupo['plant']->id], $accion->plants()->pluck('plants.id')->all());
        $this->assertStringContainsString('Observación con foto creada', $this->respuestas());

        // El estado se consumió: un segundo mensaje no duplica la observación.
        $this->ruta($this->updateDeTexto('otro texto', self::CHAT_A, false));
        $this->assertSame(1, $this->accionesDeObservacion($grupo['tenant']->id));
        $this->assertStringContainsString('No entendí ese mensaje', $this->respuestas());
    }

    public function test_texto_largo_se_conserva_completo(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $this->llegarAPedirDescripcion($grupo, self::CHAT_A);

        // > 64 bytes: no puede ir por callback_data, por eso se toma del mensaje.
        $descripcion = str_repeat('observación larga con acentos y comillas "dobles" ', 4);
        $this->ruta($this->updateDeTexto($descripcion, self::CHAT_A, false));

        $accion = Action::withoutGlobalScope(TenantScope::class)
            ->where('action_type_id', $this->observacion->id)
            ->firstOrFail();

        $this->assertSame(trim($descripcion), $accion->data['observation']['comments']);
    }

    public function test_skip_crea_la_observacion_sin_descripcion(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $this->llegarAPedirDescripcion($grupo, self::CHAT_A);

        $this->ruta($this->updateDeTexto('/skip', self::CHAT_A));

        $accion = Action::withoutGlobalScope(TenantScope::class)
            ->where('action_type_id', $this->observacion->id)
            ->firstOrFail();

        $this->assertSame('', $accion->data['observation']['comments']);
        $this->assertSame(1, $this->accionesDeObservacion($grupo['tenant']->id));
        $this->assertStringContainsString('Sin descripción', $this->respuestas());
    }

    public function test_cancelar_descarta_el_flujo_sin_crear_accion(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $this->llegarAPedirDescripcion($grupo, self::CHAT_A);

        $this->ruta($this->updateDeTexto('/cancelar', self::CHAT_A));

        $this->assertSame(0, $this->accionesDeObservacion($grupo['tenant']->id));
        $this->assertNull(cache()->get(TelegramObservationService::CACHE_PREFIX.self::CHAT_A));
        $this->assertStringContainsString('Observación cancelada', $this->respuestas());

        // Después de cancelar, el texto libre ya no crea nada.
        $this->ruta($this->updateDeTexto('texto suelto', self::CHAT_A, false));
        $this->assertSame(0, $this->accionesDeObservacion($grupo['tenant']->id));
    }

    public function test_boton_guardar_sin_descripcion_crea_la_observacion(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $this->llegarAPedirDescripcion($grupo, self::CHAT_A);

        $this->ruta($this->updateDeCallback('confirm_observation_skip', self::CHAT_A));

        $this->assertSame(1, $this->accionesDeObservacion($grupo['tenant']->id));
        $this->assertStringContainsString('Observación con foto creada', $this->respuestas());
        $this->assertNull(cache()->get(TelegramObservationService::CACHE_PREFIX.self::CHAT_A));
    }

    public function test_boton_cancelar_observacion_limpia_el_estado(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $this->llegarAPedirDescripcion($grupo, self::CHAT_A);

        $this->ruta($this->updateDeCallback('cancel_observation', self::CHAT_A));

        $this->assertSame(0, $this->accionesDeObservacion($grupo['tenant']->id));
        $this->assertNull(cache()->get(TelegramObservationService::CACHE_PREFIX.self::CHAT_A));
    }

    public function test_boton_guardar_sin_descripcion_no_escribe_en_indoor_de_otro_grupo(): void
    {
        $this->grupo('A', self::CHAT_A);
        $b = $this->grupo('B', self::CHAT_B);

        cache()->put(TelegramObservationService::CACHE_PREFIX.self::CHAT_A, [
            'indoor_id' => $b['indoor']->id,
            'photo_info' => ['file_id' => 'foto-1', 'is_album' => false],
            'selected_plants' => [$b['plant']->id],
            'step' => 'ask_description',
        ], now()->addHour());

        $this->ruta($this->updateDeCallback('confirm_observation_skip', self::CHAT_A));

        $this->assertSame(0, $this->accionesDeObservacion());
        $this->assertStringContainsString('ya no está disponible', $this->respuestas());
    }

    public function test_el_callback_viejo_confirm_observation_sigue_creando_con_plantas(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $this->llegarAPedirDescripcion($grupo, self::CHAT_A);

        $this->ruta($this->updateDeCallback(
            'confirm_observation:'.$grupo['indoor']->id.':'.urlencode('desde el botón viejo'),
            self::CHAT_A
        ));

        $accion = Action::withoutGlobalScope(TenantScope::class)
            ->where('action_type_id', $this->observacion->id)
            ->firstOrFail();

        $this->assertSame('desde el botón viejo', $accion->data['observation']['comments']);
        $this->assertSame([$grupo['plant']->id], $accion->plants()->pluck('plants.id')->all());
        $this->assertNull(cache()->get(TelegramObservationService::CACHE_PREFIX.self::CHAT_A));
    }

    // ------------------------------------------------------------------
    // Interacción: menú, ayuda, texto libre
    // ------------------------------------------------------------------

    public function test_start_incluye_menu_de_botones(): void
    {
        $this->grupo('A', self::CHAT_A);

        $this->correrComando('start', $this->updateDeTexto('/start', self::CHAT_A));

        $params = $this->fake->lastCall()['params'];

        $this->assertStringContainsString('Buenas', $params['text']);
        $this->assertStringContainsString('Mis plantas', json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Repetir riego', json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE));
    }

    public function test_boton_del_menu_dispara_el_comando_correspondiente(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);

        $this->ruta($this->updateDeTexto('🌱 Mis plantas', self::CHAT_A, false));

        $this->assertStringContainsString('Mis plantas', $this->respuestas());
        $this->assertStringContainsString('PLANTA-A', $this->respuestas());
    }

    public function test_help_es_espanol_y_no_expone_comandos_internos(): void
    {
        $this->grupo('A', self::CHAT_A);

        $this->correrComando('help', $this->updateDeTexto('/help', self::CHAT_A));

        $respuesta = $this->respuestas();

        $this->assertStringContainsString('Ayuda', $respuesta);
        $this->assertStringContainsString('/plantslist', $respuesta);
        $this->assertStringNotContainsString('Get a list of available commands', $respuesta);
        $this->assertStringNotContainsString('/callback', $respuesta);
        $this->assertStringNotContainsString('/photo', $respuesta);
    }

    public function test_texto_suelto_recibe_respuesta_amable(): void
    {
        $this->grupo('A', self::CHAT_A);

        $this->ruta($this->updateDeTexto('hola', self::CHAT_A, false));

        $this->assertStringContainsString('No entendí ese mensaje', $this->respuestas());
    }

    // ------------------------------------------------------------------
    // /auth
    // ------------------------------------------------------------------

    public function test_auth_al_mismo_tenant_no_avisa_cambio(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $token = app(TenantTokenService::class)->generateToken($grupo['tenant']);

        $this->correrComando('auth', $this->updateDeTexto('/auth '.$token, self::CHAT_A));

        $respuesta = $this->respuestas();
        $this->assertStringContainsString('Autenticado correctamente', $respuesta);
        $this->assertStringNotContainsString('Ya estás asociado', $respuesta);
    }

    public function test_auth_a_otro_tenant_avisa_el_cambio(): void
    {
        $this->grupo('A', self::CHAT_A);
        $b = $this->grupo('B', self::CHAT_B);
        $token = app(TenantTokenService::class)->generateToken($b['tenant']);

        $this->correrComando('auth', $this->updateDeTexto('/auth '.$token, self::CHAT_A));

        $respuesta = $this->respuestas();
        $this->assertStringContainsString('Ya estás asociado', $respuesta);
        $this->assertStringContainsString('GRUPO-B', $respuesta);
    }

    public function test_auth_con_token_invalido_no_repite_el_token(): void
    {
        $this->grupo('A', self::CHAT_A);

        $this->correrComando('auth', $this->updateDeTexto('/auth TOKEN_SECRETO_123', self::CHAT_A));

        $respuesta = $this->respuestas();
        $this->assertStringContainsString('Token inválido', $respuesta);
        $this->assertStringNotContainsString('TOKEN_SECRETO_123', $respuesta);
    }

    private function agregarPlanta(array $grupo, string $nombre): Plant
    {
        return Plant::create([
            'name' => $nombre,
            'seed_id' => $grupo['seed']->id,
            'indoor_id' => $grupo['indoor']->id,
            'state' => 'Vegetativa',
            'flowerpot' => '11L',
            'capacity' => 11,
        ]);
    }

    private function tipoRiego(): ActionType
    {
        if (! DB::table('action_types')->where('id', 1)->exists()) {
            DB::table('action_types')->insert([
                'id' => 1,
                'name' => 'Riego',
                'action_class' => 'App\\\\Utilities\\\\PlantActions\\\\RegisterState',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return ActionType::withoutGlobalScopes()->findOrFail(1);
    }

    private function tipoAccion(int $id, string $nombre): ActionType
    {
        if (! DB::table('action_types')->where('id', $id)->exists()) {
            DB::table('action_types')->insert([
                'id' => $id,
                'name' => $nombre,
                'action_class' => 'App\\\\Utilities\\\\PlantActions\\\\RegisterState',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return ActionType::withoutGlobalScopes()->findOrFail($id);
    }

    private function crearRiego(array $grupo, ActionType $riego): Action
    {
        $accion = Action::withoutGlobalScope(TenantScope::class)->create([
            'action_type_id' => $riego->id,
            'action_date' => now(),
            'indoor_id' => $grupo['indoor']->id,
            'tenant_id' => $grupo['tenant']->id,
            'data' => ['irrigation' => ['irrigation_type' => 'liters', 'liters' => 3]],
        ]);
        $accion->plants()->attach($grupo['plant']->id);

        return $accion;
    }

    // ------------------------------------------------------------------
    // Paginación, selección múltiple, detalles con Volver y zona horaria
    // ------------------------------------------------------------------

    public function test_lista_de_plantas_pagina_texto_y_botones_con_pagina_actual(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        foreach (['EXTRA-01', 'EXTRA-02', 'EXTRA-03', 'EXTRA-04', 'EXTRA-05', 'EXTRA-06'] as $nombre) {
            $this->agregarPlanta($grupo, $nombre);
        }

        $this->correrComando('plantslist', $this->updateDeTexto('/plantslist', self::CHAT_A));

        $params = $this->fake->lastCall()['params'];
        $this->assertStringContainsString('Página 1/2', $params['text']);
        $this->assertStringContainsString('EXTRA-01', $params['text']);
        $this->assertStringNotContainsString('PLANTA-A', $params['text']);
        $this->assertStringContainsString('plants_page:1', json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE));

        // Siguiente página: el TEXTO y los botones cambian juntos.
        $this->ruta($this->updateDeCallback('plants_page:1', self::CHAT_A));

        $pagina2 = $this->fake->lastCall()['params'];
        $this->assertStringContainsString('Página 2/2', $pagina2['text']);
        $this->assertStringContainsString('PLANTA-A', $pagina2['text']);
        $this->assertStringNotContainsString('EXTRA-01', $pagina2['text']);
        $this->assertStringContainsString('plants_page:0', json_encode($pagina2['reply_markup'], JSON_UNESCAPED_UNICODE));
    }

    public function test_seleccion_multiple_en_observacion_crea_accion_con_las_plantas_marcadas(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $extra = $this->agregarPlanta($grupo, 'EXTRA-01');

        $this->ruta($this->updateDeFoto(self::CHAT_A));
        $this->ruta($this->updateDeCallback('select_indoor:'.$grupo['indoor']->id, self::CHAT_A, '', self::FOTO_MSG_ID));

        $estado = cache()->get(TelegramObservationService::CACHE_PREFIX.self::CHAT_A);
        $this->assertSame('select_plants', $estado['step'] ?? null);
        $this->assertStringContainsString('toggle_plant:'.$grupo['plant']->id, json_encode($this->fake->lastCall()['params'], JSON_UNESCAPED_UNICODE));

        $this->ruta($this->updateDeCallback('toggle_plant:'.$grupo['plant']->id, self::CHAT_A));
        $this->ruta($this->updateDeCallback('toggle_plant:'.$extra->id, self::CHAT_A));

        $estado = cache()->get(TelegramObservationService::CACHE_PREFIX.self::CHAT_A);
        $this->assertEqualsCanonicalizing([$grupo['plant']->id, $extra->id], $estado['selected_plants']);

        $this->ruta($this->updateDeCallback('select_plants:done', self::CHAT_A));
        $estado = cache()->get(TelegramObservationService::CACHE_PREFIX.self::CHAT_A);
        $this->assertSame('ask_description', $estado['step'] ?? null);
        $this->assertEqualsCanonicalizing([$grupo['plant']->id, $extra->id], $estado['selected_plants']);

        $this->ruta($this->updateDeTexto('dos plantas marcadas', self::CHAT_A, false));

        $accion = Action::withoutGlobalScope(TenantScope::class)
            ->where('action_type_id', $this->observacion->id)
            ->firstOrFail();

        $this->assertEqualsCanonicalizing([$grupo['plant']->id, $extra->id], $accion->plants()->pluck('plants.id')->all());
        $this->assertSame('dos plantas marcadas', $accion->data['observation']['comments']);
    }

    public function test_guardar_sin_descripcion_con_seleccion_multiple_no_repite_plantas(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $extra = $this->agregarPlanta($grupo, 'EXTRA-01');

        $this->ruta($this->updateDeFoto(self::CHAT_A));
        $this->ruta($this->updateDeCallback('select_indoor:'.$grupo['indoor']->id, self::CHAT_A, '', self::FOTO_MSG_ID));
        $this->ruta($this->updateDeCallback('toggle_plant:'.$grupo['plant']->id, self::CHAT_A));
        $this->ruta($this->updateDeCallback('toggle_plant:'.$extra->id, self::CHAT_A));
        $this->ruta($this->updateDeCallback('select_plants:done', self::CHAT_A));
        $this->ruta($this->updateDeCallback('confirm_observation_skip', self::CHAT_A));

        $accion = Action::withoutGlobalScope(TenantScope::class)
            ->where('action_type_id', $this->observacion->id)
            ->firstOrFail();

        $this->assertEqualsCanonicalizing([$grupo['plant']->id, $extra->id], $accion->plants()->pluck('plants.id')->all());
    }

    public function test_detalle_de_planta_tiene_boton_volver_a_plantas(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);

        $this->ruta($this->updateDeCallback('plantdetails:'.$grupo['plant']->id, self::CHAT_A));

        $params = $this->fake->lastCall()['params'];
        $this->assertStringContainsString('PLANTA-A', $params['text']);
        $this->assertStringContainsString('plants_page:0', json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Volver a plantas', json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE));
    }

    public function test_detalle_de_riego_tiene_repetir_y_volver_mas_idempotencia(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $riego = $this->tipoRiego();
        $accion = $this->crearRiego($grupo, $riego);

        $this->ruta($this->updateDeCallback('actiondetails:'.$accion->id, self::CHAT_A));

        $params = $this->fake->lastCall()['params'];
        $markup = json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('repeat_irrigation:'.$accion->id, $markup);
        $this->assertStringContainsString('actions_page:0', $markup);

        // Dos toques seguidos del botón (doble tap): se crea UN solo riego nuevo.
        $totalAntes = Action::withoutGlobalScope(TenantScope::class)->where('action_type_id', $riego->id)->count();

        $this->ruta($this->updateDeCallback('repeat_irrigation:'.$accion->id, self::CHAT_A));
        $this->ruta($this->updateDeCallback('repeat_irrigation:'.$accion->id, self::CHAT_A));

        $totalDespues = Action::withoutGlobalScope(TenantScope::class)->where('action_type_id', $riego->id)->count();
        $this->assertSame($totalAntes + 1, $totalDespues);
    }

    public function test_boton_volver_a_acciones_edita_el_mensaje_con_la_lista(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $riego = $this->tipoRiego();
        $accion = $this->crearRiego($grupo, $riego);

        $this->ruta($this->updateDeCallback('actions_page:0', self::CHAT_A));

        $params = $this->fake->lastCall()['params'];
        $this->assertStringContainsString('Últimas', $params['text']);
        $this->assertStringContainsString('actiondetails:'.$accion->id, json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE));
    }

    public function test_detalles_sin_id_ofrecen_boton_para_elegir_de_la_lista(): void
    {
        $this->grupo('A', self::CHAT_A);

        $this->correrComando('plantdetails', $this->updateDeTexto('/plantdetails', self::CHAT_A));
        $paramsPlanta = $this->fake->lastCall()['params'];
        $this->assertStringContainsString('Falta el ID de la planta', $paramsPlanta['text']);
        $this->assertStringContainsString('plants_page:0', json_encode($paramsPlanta['reply_markup'], JSON_UNESCAPED_UNICODE));

        $this->correrComando('actiondetails', $this->updateDeTexto('/actiondetails', self::CHAT_A));
        $paramsAccion = $this->fake->lastCall()['params'];
        $this->assertStringContainsString('Falta el ID de la acción', $paramsAccion['text']);
        $this->assertStringContainsString('actions_page:0', json_encode($paramsAccion['reply_markup'], JSON_UNESCAPED_UNICODE));
    }

    public function test_nueva_foto_descarta_la_seleccion_previa(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);

        $this->ruta($this->updateDeFoto(self::CHAT_A));
        $this->ruta($this->updateDeCallback('select_indoor:'.$grupo['indoor']->id, self::CHAT_A, '', self::FOTO_MSG_ID));
        $this->ruta($this->updateDeCallback('toggle_plant:'.$grupo['plant']->id, self::CHAT_A));

        $estado = cache()->get(TelegramObservationService::CACHE_PREFIX.self::CHAT_A);
        $this->assertSame([$grupo['plant']->id], $estado['selected_plants']);

        // Al mandar otra foto sin cancelar, la observación arranca de cero.
        $this->ruta($this->updateDeFoto(self::CHAT_A));
        $this->assertNull(cache()->get(TelegramObservationService::CACHE_PREFIX.self::CHAT_A));

        $this->ruta($this->updateDeCallback('select_indoor:'.$grupo['indoor']->id, self::CHAT_A, '', self::FOTO_MSG_ID));
        $estado = cache()->get(TelegramObservationService::CACHE_PREFIX.self::CHAT_A);
        $this->assertSame([], $estado['selected_plants']);
    }

    public function test_fechas_del_bot_salen_en_hora_de_argentina(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 18:02:00', 'UTC'));

        try {
            $grupo = $this->grupo('A', self::CHAT_A);
            $riego = $this->tipoRiego();
            $accion = $this->crearRiego($grupo, $riego);

            $this->assertSame('23/12/2026 15:02', \App\Support\TelegramDate::now());

            $this->ruta($this->updateDeCallback('actiondetails:'.$accion->id, self::CHAT_A));

            $texto = (string) $this->fake->lastCall()['params']['text'];
            $this->assertStringContainsString('23/12/2026', $texto);
            $this->assertStringNotContainsString('22/12/2026', $texto);
        } finally {
            Carbon::setTestNow();
        }
    }

    // ------------------------------------------------------------------
    // Presentación P0: texto humano, estados traducidos, indoors y fallbacks
    // ------------------------------------------------------------------

    public function test_lista_de_acciones_usa_texto_humano_fechas_relativas_y_singular(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 18:02:00', 'UTC'));

        try {
            $grupo = $this->grupo('A', self::CHAT_A);
            $riego = $this->tipoRiego();
            $accion = $this->crearRiego($grupo, $riego);

            $this->ruta($this->updateDeCallback('actions_page:0', self::CHAT_A));

            $params = $this->fake->lastCall()['params'];
            $text = (string) $params['text'];
            $markup = json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE);

            $this->assertStringContainsString('Últimas acciones', $text);
            $this->assertStringContainsString('💧 Riego · 3 L', $text);
            $this->assertStringContainsString('1 planta', $text);
            $this->assertStringContainsString('Hoy', $text);
            $this->assertStringNotContainsString('Ayer', $text);
            $this->assertStringNotContainsString('Registrar', $text);
            $this->assertStringNotContainsString('#'.$accion->id, $text);
            $this->assertStringNotContainsString('liters', $text);
            $this->assertStringContainsString('actiondetails:'.$accion->id, $markup);
            $this->assertStringNotContainsString('#'.$accion->id, $markup);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_detalle_de_accion_es_humano_y_ofrece_boton_para_cada_planta(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $grupo['plant']->update(['state' => 'Etapa Floracion']);
        $riego = $this->tipoRiego();
        $accion = $this->crearRiego($grupo, $riego);

        $this->ruta($this->updateDeCallback('actiondetails:'.$accion->id, self::CHAT_A));

        $params = $this->fake->lastCall()['params'];
        $text = (string) $params['text'];
        $markup = json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('💧 <b>Riego</b>', $text);
        $this->assertStringContainsString('Cantidad:</b> 3 L', $text);
        $this->assertStringContainsString('Tipo:</b> Por litros', $text);
        $this->assertStringContainsString('Plantas (1)', $text);
        $this->assertStringContainsString('🌸 Floración', $text);
        $this->assertStringNotContainsString('Registrar', $text);
        $this->assertStringNotContainsString('Irrigation:', $text);
        $this->assertStringNotContainsString('==', $text);
        $this->assertStringNotContainsString('#'.$accion->id, $text);
        $this->assertStringContainsString('plantdetails:'.$grupo['plant']->id, $markup);
        $this->assertStringContainsString('repeat_irrigation:'.$accion->id, $markup);
    }

    public function test_detalle_traduce_poda_trasplante_y_estados_de_planta(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $this->tipoAccion(2, 'Registrar Poda');
        $this->tipoAccion(4, 'Registrar Trasplante');

        $poda = Action::withoutGlobalScope(TenantScope::class)->create([
            'action_type_id' => 2,
            'action_date' => now(),
            'indoor_id' => $grupo['indoor']->id,
            'tenant_id' => $grupo['tenant']->id,
            'data' => ['pruning' => ['pruning_type' => ['defoliation', 'apical']]],
        ]);
        $poda->plants()->attach($grupo['plant']->id);

        $this->ruta($this->updateDeCallback('actiondetails:'.$poda->id, self::CHAT_A));
        $this->assertStringContainsString('✂️ <b>Poda</b>', (string) $this->fake->lastCall()['params']['text']);
        $this->assertStringContainsString('Defoliación, Apical', (string) $this->fake->lastCall()['params']['text']);

        $trasplante = Action::withoutGlobalScope(TenantScope::class)->create([
            'action_type_id' => 4,
            'action_date' => now(),
            'indoor_id' => $grupo['indoor']->id,
            'tenant_id' => $grupo['tenant']->id,
            'data' => ['transplant' => ['new_flowerpot' => 'Geotextiles', 'new_capacity' => 10]],
        ]);
        $trasplante->plants()->attach($grupo['plant']->id);

        $this->ruta($this->updateDeCallback('actiondetails:'.$trasplante->id, self::CHAT_A));
        $textoTrasplante = (string) $this->fake->lastCall()['params']['text'];
        $this->assertStringContainsString('🪴 <b>Trasplante</b>', $textoTrasplante);
        $this->assertStringContainsString('Geotextiles · 10 L', $textoTrasplante);
        $this->assertStringNotContainsString('No especificado', $textoTrasplante);
    }

    public function test_detalle_de_planta_usa_estados_y_acciones_en_espanol(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $grupo['plant']->update(['state' => 'Etapa Floracion']);
        $riego = $this->tipoRiego();
        $this->crearRiego($grupo, $riego);

        $this->ruta($this->updateDeCallback('plantdetails:'.$grupo['plant']->id, self::CHAT_A));

        $text = (string) $this->fake->lastCall()['params']['text'];

        $this->assertStringContainsString('PLANTA-A', $text);
        $this->assertStringContainsString('Estado:</b> 🌸 Floración', $text);
        $this->assertStringContainsString('💧 Riego', $text);
        $this->assertStringContainsString('3 L', $text);
        $this->assertStringContainsString('Floración 60 sem.', $text);
        $this->assertStringNotContainsString('Floración 60 días', $text);
        $this->assertStringNotContainsString('Registrar', $text);
        $this->assertStringNotContainsString('No especificado', $text);
    }

    public function test_indoordetails_formatea_equipamiento_y_programacion_sin_fallbacks_raros(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $grupo['indoor']->update([
            'large' => 60,
            'width' => 90,
            'height' => 160,
            'fans' => [['inches' => 4]],
            'lamps' => [['power' => 150, 'technology' => 'led']],
            'hygometer' => true,
            'humidifier' => false,
            'scheduled_time' => 10,
            'times_a_day' => 2,
            'peak_quantity' => 3,
            'scheduled_days' => ['lunes', 'miércoles'],
        ]);

        $this->correrComando('indoordetails', $this->updateDeTexto('/indoordetails', self::CHAT_A));

        $text = $this->respuestas();

        $this->assertStringContainsString('Mis indoors', $text);
        $this->assertStringContainsString('60×90×160 cm', $text);
        $this->assertStringContainsString('150W LED', $text);
        $this->assertStringContainsString('1 ventilador (4″)', $text);
        $this->assertStringContainsString('Higrómetro: sí', $text);
        $this->assertStringContainsString('Humidificador: no', $text);
        $this->assertStringContainsString('10 min de apertura', $text);
        $this->assertStringContainsString('2 veces por día', $text);
        $this->assertStringContainsString('3 picos por planta', $text);
        $this->assertStringContainsString('días: lunes, miércoles', $text);
        $this->assertStringContainsString('1 planta activa', $text);
        $this->assertStringNotContainsString('No configurada', $text);
        $this->assertStringNotContainsString('├', $text);
        $this->assertStringNotContainsString('min. ', $text);
    }

    public function test_indoordetails_sin_configuracion_lo_dice_en_una_linea(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $grupo['indoor']->update([
            'fans' => [], 'lamps' => [], 'scheduled_time' => null, 'times_a_day' => null,
            'peak_quantity' => null, 'scheduled_days' => null,
        ]);

        $this->correrComando('indoordetails', $this->updateDeTexto('/indoordetails', self::CHAT_A));

        $text = $this->respuestas();

        $this->assertStringContainsString('Programación: sin configurar', $text);
        $this->assertStringNotContainsString('No configurado', $text);
        $this->assertStringNotContainsString('picos por planta', $text);
    }

    // ------------------------------------------------------------------
    // P1: mis semillas, mi grupo y repetir último riego
    // ------------------------------------------------------------------

    public function test_seedslist_muestra_semillas_globales_usadas_por_el_cultivo(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        // La semilla pasa a ser del catálogo global (tenant_id NULL), como en producción.
        DB::table('seeds')->where('id', $grupo['seed']->id)->update(['tenant_id' => null]);

        $this->correrComando('seedslist', $this->updateDeTexto('/seedslist', self::CHAT_A));

        $params = $this->fake->lastCall()['params'];
        $text = (string) $params['text'];

        $this->assertStringContainsString('Mis semillas', $text);
        $this->assertStringContainsString('SEMILLA-A', $text);
        $this->assertStringContainsString('Catálogo', $text);
        $this->assertStringContainsString('Usadas en tu cultivo:</b> 1', $text);
        $this->assertStringNotContainsString('No hay semillas registradas', $text);
        $this->assertStringNotContainsString('no estas asociado', $text);
        $this->assertStringContainsString('plants_page:0', json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE));
    }

    public function test_seedslist_sin_semillas_ofrece_mensaje_util(): void
    {
        $tenant = Tenant::factory()->create(['name' => 'SIN-SEMILLAS', 'active' => true]);
        TelegramUserTenant::create([
            'telegram_user_id' => self::CHAT_B,
            'tenant_id' => $tenant->id,
            'telegram_username' => 'chat-sin',
            'expires_at' => now()->addDay(),
        ]);

        $this->correrComando('seedslist', $this->updateDeTexto('/seedslist', self::CHAT_B));

        $text = (string) $this->fake->lastCall()['params']['text'];

        $this->assertStringContainsString('Todavía no tenés semillas propias ni plantas con semilla asociada', $text);
        $this->assertStringContainsString('panel web', $text);
    }

    public function test_tenantinfo_muestra_resumen_compacto_y_botones(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);

        $this->correrComando('tenantinfo', $this->updateDeTexto('/tenantinfo', self::CHAT_A));

        $params = $this->fake->lastCall()['params'];
        $text = (string) $params['text'];
        $markup = json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Mi grupo', $text);
        $this->assertStringContainsString('GRUPO-A', $text);
        $this->assertStringContainsString('INDOOR-A', $text);
        $this->assertStringContainsString('1 planta', $text);
        $this->assertStringContainsString('Usuarios Telegram (1)', $text);
        $this->assertStringContainsString('@chat-A', $text);
        $this->assertStringNotContainsString('Información del Tenant', $text);
        $this->assertStringNotContainsString('├', $text);
        $this->assertStringContainsString('plants_page:0', $markup);
        $this->assertStringContainsString('actions_page:0', $markup);
    }

    public function test_repetir_ultimo_riego_en_espanol_y_confirmacion_html(): void
    {
        $grupo = $this->grupo('A', self::CHAT_A);
        $riego = $this->tipoRiego();
        $accion = $this->crearRiego($grupo, $riego);

        $this->correrComando('repetirriego', $this->updateDeTexto('/repetirriego', self::CHAT_A));

        $params = $this->fake->lastCall()['params'];
        $text = (string) $params['text'];
        $markup = json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Repetir último riego', $text);
        $this->assertStringContainsString('INDOOR-A', $text);
        $this->assertStringContainsString('Riego:</b> 3 L', $text);
        $this->assertStringContainsString('Plantas (1)', $text);
        $this->assertStringContainsString('PLANTA-A', $text);
        $this->assertStringNotContainsString('litros', $text);
        $this->assertStringNotContainsString('Deseas', $text);
        $this->assertStringContainsString('repeat_irrigation:'.$accion->id, $markup);
        $this->assertStringContainsString('cancel_repeat_irrigation', $markup);

        $this->ruta($this->updateDeCallback('repeat_irrigation:'.$accion->id, self::CHAT_A));

        $confirmacion = $this->fake->lastCall();
        $this->assertSame('HTML', $confirmacion['params']['parse_mode'] ?? null);
        $this->assertStringContainsString('Riego repetido', (string) $confirmacion['params']['text']);
        $this->assertStringContainsString('Riego:</b> 3 L', (string) $confirmacion['params']['text']);
        $this->assertStringContainsString('PLANTA-A', (string) $confirmacion['params']['text']);
        $this->assertStringNotContainsString('*', (string) $confirmacion['params']['text']);
        $this->assertStringNotContainsString('litros', (string) $confirmacion['params']['text']);
    }
}
