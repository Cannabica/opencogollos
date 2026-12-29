<?php

namespace App\Telegram;

/**
 * Menú principal del bot tenant.
 *
 * Los botones son de tipo "reply keyboard": Telegram manda el texto del botón tal cual lo
 * escribe el usuario, así que el router traduce la etiqueta amigable a su comando real
 * (ver `UpdateRouter`). Así el usuario no necesita acordarse de la sintaxis de los comandos.
 */
final class Menu
{
    /** Filas de botones (etiqueta visible). */
    public const BUTTONS = [
        ['🌱 Mis plantas', '🏠 Mis indoors'],
        ['📋 Últimas acciones', '💧 Repetir riego'],
        ['➕ Registrar acción', '👤 Mi grupo'],
        ['❓ Ayuda'],
    ];

    /** Etiqueta normalizada (minúsculas, sin emoji ni acentos) => nombre del comando. */
    private const ALIASES = [
        'mis plantas' => 'plantslist',
        'mis indoors' => 'indoordetails',
        'ultimas acciones' => 'acciones',
        'repetir riego' => 'repetirriego',
        'registrar accion' => 'registrar',
        'registrar' => 'registrar',
        'mi grupo' => 'tenantinfo',
        'ayuda' => 'help',
    ];

    /**
     * Traduce el texto de un botón del menú (o lo que el usuario escriba parecido) al
     * nombre del comando que hay que disparar. null si no es una opción del menú.
     */
    public static function commandFor(string $text): ?string
    {
        $normalized = mb_strtolower(trim($text));

        // Sacar emoji / signos del comienzo ("🌱 Mis plantas" -> "mis plantas").
        $normalized = preg_replace('/^[^\p{L}\p{N}]+/u', '', $normalized) ?? $normalized;
        $normalized = trim($normalized);

        // Normalizar acentos (Últimas -> ultimas).
        $ascii = strtr($normalized, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);

        return self::ALIASES[$ascii] ?? null;
    }
}
