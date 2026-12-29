<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class PwaPushTest extends TestCase
{
    use RefreshDatabase;

    private function suscripcion(array $extra = []): array
    {
        return array_merge([
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123',
            'keys' => [
                'p256dh' => str_repeat('B', 87),
                'auth' => str_repeat('a', 22),
            ],
        ], $extra);
    }

    public function test_el_service_worker_atiende_push_y_click_en_la_notificacion(): void
    {
        $js = (string) $this->get('/sw.js')->assertOk()->getContent();

        $this->assertStringContainsString("addEventListener('push'", $js);
        $this->assertStringContainsString('showNotification', $js);
        $this->assertStringContainsString("addEventListener('notificationclick'", $js);
        $this->assertStringContainsString('openWindow', $js);
    }

    public function test_la_tarjeta_de_notificaciones_no_aparece_sin_clave_vapid(): void
    {
        Config::set('services.webpush.public_key', null);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $html = (string) $this->actingAs($user)->get('/tenant')->assertOk()->getContent();

        $this->assertStringNotContainsString('carta--push', $html);
    }

    public function test_la_tarjeta_de_notificaciones_aparece_con_clave_vapid(): void
    {
        Config::set('services.webpush.public_key', 'clave-publica-de-prueba');
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $html = (string) $this->actingAs($user)->get('/tenant')->assertOk()->getContent();

        $this->assertStringContainsString('carta--push', $html);
        $this->assertStringContainsString('/push/subscribe', $html);
    }

    public function test_suscribir_guarda_la_suscripcion_del_usuario(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $this->actingAs($user)
            ->postJson('/push/subscribe', $this->suscripcion())
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertDatabaseHas('push_subscriptions', [
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'endpoint_hash' => PushSubscription::hashEndpoint('https://fcm.googleapis.com/fcm/send/abc123'),
            'is_active' => true,
        ]);
    }

    public function test_suscribir_dos_veces_el_mismo_endpoint_no_duplica_la_fila(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $this->actingAs($user)->postJson('/push/subscribe', $this->suscripcion())->assertOk();
        $this->actingAs($user)->postJson('/push/subscribe', $this->suscripcion([
            'keys' => ['p256dh' => str_repeat('C', 87), 'auth' => str_repeat('b', 22)],
        ]))->assertOk();

        $this->assertDatabaseCount('push_subscriptions', 1);
        $this->assertDatabaseHas('push_subscriptions', [
            'user_id' => $user->id,
            'p256dh' => str_repeat('C', 87),
        ]);
    }

    public function test_suscribir_valida_los_datos(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $this->actingAs($user)
            ->postJson('/push/subscribe', ['endpoint' => 'no-es-url'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['endpoint', 'keys.p256dh', 'keys.auth']);
    }

    public function test_un_usuario_no_puede_borrar_la_suscripcion_de_otro(): void
    {
        $tenant = Tenant::factory()->create();
        $duenio = User::factory()->create(['tenant_id' => $tenant->id]);
        $otro = User::factory()->create(['tenant_id' => $tenant->id]);

        $this->actingAs($duenio)->postJson('/push/subscribe', $this->suscripcion())->assertOk();

        $this->actingAs($otro)
            ->deleteJson('/push/unsubscribe', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123'])
            ->assertOk();

        $this->assertDatabaseCount('push_subscriptions', 1);

        $this->actingAs($duenio)
            ->deleteJson('/push/unsubscribe', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123'])
            ->assertOk();

        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_las_rutas_de_push_piden_sesion(): void
    {
        $this->postJson('/push/subscribe', $this->suscripcion())->assertStatus(401);
        $this->deleteJson('/push/unsubscribe', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123'])->assertStatus(401);
    }
}
