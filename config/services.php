<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Web Push (VAPID) — Fase 4 de la entrega Mobile/PWA
    |--------------------------------------------------------------------------
    |
    | Sin claves el botón «Activar notificaciones» no se muestra y no se manda nada.
    | La pública la usa el navegador para suscribirse; la privada la usará el envío
    | (minishlink/web-push). Ver ESTADO.md → «Envío de push».
    |
    */
    'webpush' => [
        'public_key' => env('WEBPUSH_VAPID_PUBLIC_KEY'),
        'private_key' => env('WEBPUSH_VAPID_PRIVATE_KEY'),
        'subject' => env('WEBPUSH_VAPID_SUBJECT'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Clima por código postal (Open-Meteo + OpenStreetMap/Nominatim)
    |--------------------------------------------------------------------------
    |
    | Sin API key. El geocoding traduce el código postal argentino a coordenadas;
    | el pronóstico trae temperatura, viento, lluvia, amanecer/atardecer y horas
    | de luz. Si los servicios no responden la app sigue sin datos de clima.
    |
    */
    'weather' => [
        'enabled' => env('WEATHER_ENABLED', true),
        'geocoding_url' => env('WEATHER_GEOCODING_URL', 'https://nominatim.openstreetmap.org/search'),
        'forecast_url' => env('WEATHER_FORECAST_URL', 'https://api.open-meteo.com/v1/forecast'),
        'timezone' => env('WEATHER_TIMEZONE', 'America/Argentina/Buenos_Aires'),
        'user_agent' => env('WEATHER_USER_AGENT', 'OpenIndoor/1.0'),
        'timeout' => (int) env('WEATHER_TIMEOUT', 4),
        'cache_minutes' => (int) env('WEATHER_CACHE_MINUTES', 30),
        'geocode_cache_days' => (int) env('WEATHER_GEOCODE_CACHE_DAYS', 30),
    ],

];
