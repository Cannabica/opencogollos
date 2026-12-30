<?php

namespace App\Models;

use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Model;

/**
 * Lugar (carpa, habitación, balcón, patio) donde crecen las plantas.
 *
 * @property string $type indoor | balcony | terrace | outdoor
 * @property string|null $postal_code Código postal del espacio al aire libre (para el clima de la zona).
 * @property string|null $sun_exposure full_sun | partial_shade | shade (sólo al aire libre).
 * @property int|null $plants_count Cantidad de plantas; sólo existe cuando la consulta trae
 *                                  `withCount('plants')` (lo usa el selector de lugar del dashboard).
 * @property int|null $active_plants_count Plantas no muertas; viene de `withCount([... as active_plants_count])`.
 * @property int|null $actions_count Acciones asociadas; viene de `withCount('actions')`.
 */
class Indoor extends Model
{
    use HasFactory;

    use SoftDeletes;

    /** Tipos de espacio donde puede crecer una planta. */
    public const TYPES = [
        'indoor' => 'Interior',
        'balcony' => 'Balcón',
        'terrace' => 'Terraza',
        'outdoor' => 'Exterior / tierra firme',
    ];

    /** Exposición solar de los espacios al aire libre. */
    public const SUN_EXPOSURES = [
        'full_sun' => 'Pleno sol (+6 h)',
        'partial_shade' => 'Media sombra (3 a 6 h)',
        'shade' => 'Sombra (menos de 3 h)',
    ];

    /** Condiciones climáticas que el bot ofrece registrar en una observación de espacio al aire libre. */
    public const CLIMATE_TAGS = [
        'Tormenta' => '⛈️',
        'Granizo' => '🧊',
        'Vientos Fuertes' => '💨',
        'Ola de Calor' => '🔥',
    ];

    protected $fillable = ['name', 'type', 'postal_code', 'sun_exposure', 'large', 'width', 'fans', 'hygometer', 'humidifier', 'peak_quantity', 'scheduled_time', 'times_a_day', 'scheduled_days', 'height', 'tenant_id', 'fan_number', 'lamps', 'crop_plan_id'];

    protected $casts = [
        'scheduled_days' => 'array',
        'fans' => 'array',
        'lamps' => 'array',
    ];

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return HasMany<Plant, $this> */
    public function plants(): HasMany
    {
        return $this->hasMany(Plant::class, 'indoor_id');
    }

    /** @return HasMany<Action, $this> */
    public function actions(): HasMany
    {
        return $this->hasMany(Action::class, 'indoor_id');
    }

    /** @return BelongsTo<CropPlan, $this> */
    public function cropPlan(): BelongsTo
    {
        return $this->belongsTo(CropPlan::class);
    }

    /** ¿El espacio está al aire libre (balcón, terraza o exterior)? */
    public function isOutdoor(): bool
    {
        return $this->type !== null && $this->type !== 'indoor';
    }

    public function typeLabel(): string
    {
        $type = $this->type ?? 'indoor';

        return self::TYPES[$type] ?? $type;
    }

    public function sunExposureLabel(): ?string
    {
        if ($this->sun_exposure === null || $this->sun_exposure === '') {
            return null;
        }

        return self::SUN_EXPOSURES[$this->sun_exposure] ?? $this->sun_exposure;
    }

    public static function boot()
    {
        parent::boot();

        static::deleting(function ($indoor) {
            // Eliminar todas las plantas asociadas
            foreach ($indoor->plants as $plant) {
                $plant->delete();
            }

            foreach ($indoor->actions as $action) {
                 // Eliminar todas las acciones asociadas
                $action->delete();
            }
        });
    }

    protected static function booted()
    {
        static::addGlobalScope(new TenantScope);
    }

}
