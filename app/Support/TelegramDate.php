<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Fechas que se muestran en los mensajes del bot.
 *
 * La app guarda/usa UTC (config/app.php), pero el usuario final lee en su hora local:
 * sin convertir, una acción de las 18:02 UTC aparecía como "18:02" cuando en Argentina
 * eran las 15:02. La zona se configura con `telegram.display_timezone`
 * (env TELEGRAM_DISPLAY_TIMEZONE, default America/Argentina/Buenos_Aires).
 */
final class TelegramDate
{
    public static function timezone(): string
    {
        return (string) config('telegram.display_timezone', 'America/Argentina/Buenos_Aires');
    }

    public static function format(DateTimeInterface|string|null $date, string $format = 'd/m/Y H:i'): string
    {
        if ($date === null || $date === '') {
            return 'N/A';
        }

        $carbon = $date instanceof DateTimeInterface ? Carbon::instance($date) : Carbon::parse($date);

        return $carbon->setTimezone(self::timezone())->format($format);
    }

    public static function now(string $format = 'd/m/Y H:i'): string
    {
        return now()->setTimezone(self::timezone())->format($format);
    }

    /**
     * `actions.action_date` es una columna DATE (no tiene hora). Convertirla con
     * zona horaria la corría al día anterior a las 21:00; estas dos funciones
     * trabajan sólo con la fecha.
     */
    private static function asDate(DateTimeInterface|string|null $date): ?Carbon
    {
        if ($date === null || $date === '') {
            return null;
        }

        if ($date instanceof DateTimeInterface) {
            return Carbon::parse($date->format('Y-m-d'));
        }

        $value = trim((string) $date);
        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $matches)) {
            return Carbon::parse($matches[1]);
        }

        return Carbon::parse($value)->startOfDay();
    }

    /** Fecha de una acción (sin hora): "23/12/2026". */
    public static function dateOnly(DateTimeInterface|string|null $date): string
    {
        $carbon = self::asDate($date);

        return $carbon ? $carbon->format('d/m/Y') : 'N/A';
    }

    /** Fecha de una acción en formato amigable: "Hoy", "Ayer", "20/12" o "20/12/2025". */
    public static function dateOnlyRelative(DateTimeInterface|string|null $date): string
    {
        $carbon = self::asDate($date);

        if (! $carbon) {
            return 'N/A';
        }

        $today = now()->setTimezone(self::timezone())->startOfDay();

        if ($carbon->isSameDay($today)) {
            return 'Hoy';
        }

        if ($carbon->isSameDay($today->copy()->subDay())) {
            return 'Ayer';
        }

        if ($carbon->year === $today->year) {
            return $carbon->format('d/m');
        }

        return $carbon->format('d/m/Y');
    }

    /**
     * Fecha amigable: "Hoy 16:03", "Ayer 21:00", "20/12 14:10" o "20/12/2025 14:10".
     */
    public static function relative(DateTimeInterface|string|null $date): string
    {
        if ($date === null || $date === '') {
            return 'N/A';
        }

        $carbon = ($date instanceof DateTimeInterface ? Carbon::instance($date) : Carbon::parse($date))
            ->setTimezone(self::timezone());
        $now = now()->setTimezone(self::timezone());

        if ($carbon->isSameDay($now)) {
            return 'Hoy '.$carbon->format('H:i');
        }

        if ($carbon->isSameDay($now->copy()->subDay())) {
            return 'Ayer '.$carbon->format('H:i');
        }

        if ($carbon->year === $now->year) {
            return $carbon->format('d/m H:i');
        }

        return $carbon->format('d/m/Y H:i');
    }
}
