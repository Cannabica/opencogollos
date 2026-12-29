<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

class ManifestController extends Controller
{
    /** Azul de marca (el mismo de `--primary` en el panel). */
    public const THEME_COLOR = '#2369B5';

    /** Color de fondo del splash de la app instalada. */
    public const BACKGROUND_COLOR = '#ffffff';

    /**
     * Manifest de la PWA (épica open-core, WS4 · T4.6).
     *
     * Antes era `public/manifest.json` con el nombre de una instalación concreta
     * clavado en el archivo. Ahora el nombre sale de `config('platform.brand_name')`
     * con fallback a `config('app.name')` (decisión C4e de WS9/T9.5: UNA sola key de
     * nombre visible): una instalación que configura su marca (`PLATFORM_BRAND_NAME`)
     * la ve también en la PWA; una que no la configura muestra el nombre del producto.
     *
     * El resto de los campos (id, scope, theme_color, iconos 512/maskable, shortcuts)
     * es lo que pide el instalador de Chrome Android para armar el WebAPK y para que
     * la app instalada tenga barra de estado, splash y accesos directos decentes.
     */
    public function __invoke(): JsonResponse
    {
        return response()->json($this->manifest(), 200, [], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
            ->header('Content-Type', 'application/manifest+json');
    }

    /**
     * @return array<string, mixed>
     */
    public function manifest(): array
    {
        $name = (string) (config('platform.brand_name') ?: config('app.name'));

        return [
            'id' => '/',
            'name' => $name,
            'short_name' => $name,
            // El nombre visible es el de la instalación; la descripción es del producto.
            'description' => __('Crop log and tracking'),
            'lang' => 'es-AR',
            'dir' => 'ltr',
            'start_url' => '/',
            'scope' => '/',
            'display' => 'standalone',
            'orientation' => 'portrait',
            'theme_color' => self::THEME_COLOR,
            'background_color' => self::BACKGROUND_COLOR,
            'icons' => [
                ['src' => '/android-icon-36x36.png', 'sizes' => '36x36', 'type' => 'image/png', 'density' => '0.75'],
                ['src' => '/android-icon-48x48.png', 'sizes' => '48x48', 'type' => 'image/png', 'density' => '1.0'],
                ['src' => '/android-icon-72x72.png', 'sizes' => '72x72', 'type' => 'image/png', 'density' => '1.5'],
                ['src' => '/android-icon-96x96.png', 'sizes' => '96x96', 'type' => 'image/png', 'density' => '2.0'],
                ['src' => '/android-icon-144x144.png', 'sizes' => '144x144', 'type' => 'image/png', 'density' => '3.0'],
                ['src' => '/android-icon-192x192.png', 'sizes' => '192x192', 'type' => 'image/png', 'density' => '4.0', 'purpose' => 'any'],
                [
                    'src' => '/android-icon-512x512.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => '/android-icon-512x512-maskable.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'maskable',
                ],
            ],
            // Accesos directos con pulsación larga sobre el icono instalado.
            'shortcuts' => [
                [
                    'name' => __('Log action'),
                    'short_name' => __('Log action'),
                    'url' => '/tenant/actions/create',
                    'icons' => [['src' => '/android-icon-96x96.png', 'sizes' => '96x96', 'type' => 'image/png']],
                ],
                [
                    'name' => __('Notifications'),
                    'short_name' => __('Notifications'),
                    'url' => '/tenant/notifications',
                    'icons' => [['src' => '/android-icon-96x96.png', 'sizes' => '96x96', 'type' => 'image/png']],
                ],
                [
                    'name' => __('My plants'),
                    'short_name' => __('My plants'),
                    'url' => '/tenant/plants',
                    'icons' => [['src' => '/android-icon-96x96.png', 'sizes' => '96x96', 'type' => 'image/png']],
                ],
            ],
        ];
    }
}
