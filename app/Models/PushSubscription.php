<?php

namespace App\Models;

use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Suscripción Web Push de un navegador/dispositivo (Fase 4 de la entrega Mobile/PWA).
 *
 * La crea POST /push/subscribe con lo que devuelve `PushSubscription.toJSON()` en el
 * cliente (endpoint + claves p256dh y auth). Se indexa por `endpoint_hash` (sha256
 * del endpoint) para poder hacer upsert sin un índice sobre el texto largo.
 */
class PushSubscription extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    protected $fillable = [
        'user_id',
        'tenant_id',
        'endpoint_hash',
        'endpoint',
        'p256dh',
        'auth',
        'user_agent',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public static function hashEndpoint(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
