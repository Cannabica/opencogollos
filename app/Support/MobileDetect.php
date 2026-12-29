<?php

namespace App\Support;

/**
 * Detector mínimo de navegador móvil a partir del User-Agent.
 *
 * Lo usa la telemetría de uso (`usage_events`) para guardar un booleano
 * `is_mobile` y no el User-Agent: el dato interesante es «cuánto del uso
 * viene del celular», sin identificar el dispositivo.
 *
 * Ojo: iPadOS 13+ manda un UA de escritorio («Macintosh») y no se detecta
 * desde el servidor; eso se mide en el cliente si alguna vez hace falta.
 */
class MobileDetect
{
    private const PATTERN = '/Mobile|Android|iPhone|iPad|iPod|Windows Phone|IEMobile|Opera Mini|BlackBerry|webOS|PlayBook|Kindle|Silk/i';

    public static function fromUserAgent(?string $userAgent): bool
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return false;
        }

        // Las tablets Android no traen la palabra «Mobile» en el UA: alcanza con
        // que diga Android para considerar el acceso como móvil.
        return (bool) preg_match(self::PATTERN, $userAgent);
    }
}
