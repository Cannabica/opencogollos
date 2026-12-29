<?php

namespace Tests\Feature;

use App\Support\Pwa\ServiceWorker;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Service worker, pantalla offline y runtime PWA del panel (Fase 2 de la entrega Mobile/PWA).
 *
 * Lo que se vigila acá es lo que Chrome Android necesita para que la app instalada
 * funcione sin red y no quede con la UI congelada: el worker en la raíz con su scope,
 * el precache de los assets reales del build, y la pantalla offline autónoma.
 */
class PwaOfflineTest extends TestCase
{
    public function test_el_service_worker_se_sirve_en_la_raiz_como_javascript(): void
    {
        $response = $this->get('/sw.js')->assertOk();

        $this->assertStringContainsString('application/javascript', (string) $response->headers->get('Content-Type'));
        $this->assertSame('/', $response->headers->get('Service-Worker-Allowed'));
        $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));

        $js = (string) $response->getContent();
        $this->assertStringContainsString('SKIP_WAITING', $js);
        $this->assertStringContainsString('self.skipWaiting()', $js);

        // Al activar una versión nueva no se tiran las pantallas ya guardadas (migran al
        // caché nuevo) y, si una copia guardada es anterior al botón de cerrar el menú en
        // el celular, el worker le agrega el ajuste para que el menú no quede abierto.
        $this->assertStringContainsString('nuevo.match(req)', $js);
        $this->assertStringContainsString('data-oi-ajuste', $js);
    }

    public function test_el_service_worker_precachea_offline_iconos_y_assets_del_build(): void
    {
        $precache = ServiceWorker::precache();

        $this->assertContains('/offline', $precache);
        $this->assertContains('/manifest.json', $precache);
        $this->assertContains('/android-icon-192x192.png', $precache);
        $this->assertContains('/android-icon-512x512.png', $precache);
        $this->assertContains('/android-icon-512x512-maskable.png', $precache);

        // Los assets reales del build: si el manifest no está, no hay build que precachear.
        $manifestPath = public_path('build/manifest.json');
        $this->assertFileExists($manifestPath, 'Correr `npm run build` antes de la suite (lo hace CI)');

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $this->assertIsArray($manifest);
        $this->assertNotEmpty($manifest);

        foreach ($manifest as $entry) {
            if (is_array($entry) && isset($entry['file'])) {
                $this->assertContains('/build/' . ltrim($entry['file'], '/'), $precache);
            }
        }

        // Y la lista que precachea el worker es la misma que expone PHP.
        $js = (string) $this->get('/sw.js')->assertOk()->getContent();
        foreach ($precache as $url) {
            $this->assertStringContainsString('"' . $url . '"', $js, "El worker no precachea {$url}");
        }
    }

    public function test_el_service_worker_no_intercepta_post_ni_livewire(): void
    {
        $js = (string) $this->get('/sw.js')->assertOk()->getContent();

        $this->assertStringContainsString("req.method !== 'GET'", $js);
        $this->assertStringContainsString("'/livewire'", $js);
        $this->assertStringContainsString("url.pathname === '/sw.js'", $js);
    }

    public function test_la_version_del_caché_sale_del_build(): void
    {
        $version = ServiceWorker::version();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $version);
        $this->assertStringContainsString("const VERSION = '{$version}'", (string) $this->get('/sw.js')->getContent());
    }

    public function test_la_pantalla_offline_es_autonoma_y_ofrece_reintentar(): void
    {
        $this->get('/offline')->assertOk();

        // El HTML de la vista (sin el pipeline de Livewire, que en la suite puede colgar
        // su script del request anterior): esta página tiene que dibujarse sin red.
        $html = view('pwa.offline')->render();

        // La ilustración procedural va inline con su rol accesible.
        $this->assertStringContainsString('role="img"', $html);
        $this->assertStringContainsString('aria-label="Sin conexión"', $html);

        // Texto y botón: «Sin conexión» + «Reintentar» (que recarga).
        $this->assertStringContainsString('Sin conexión', $html);
        $this->assertStringContainsString('Reintentar', $html);
        $this->assertStringContainsString('location.reload()', $html);

        // Sin assets externos: sin red tiene que dibujarse entera.
        $this->assertStringNotContainsString('<script src', $html);
        $this->assertStringNotContainsString('<link rel="stylesheet"', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    public function test_el_runtime_del_panel_registra_el_sw_y_avisa_sin_conexion(): void
    {
        $html = view('filament.pwa-runtime')->render();

        $this->assertStringContainsString("navigator.serviceWorker.register('/sw.js'", $html);
        $this->assertStringContainsString("addEventListener('offline'", $html);
        $this->assertStringContainsString("addEventListener('online'", $html);
        $this->assertStringContainsString("aria-live", $html);
        $this->assertStringContainsString('Sin conexión — los cambios no se envían hasta que vuelva la señal', $html);
        // El fallo de un request de Livewire sin red también avisa.
        $this->assertStringContainsString("indexOf('/livewire') !== -1", $html);
    }

    public function test_el_tutorial_sin_imagen_usa_la_portada_procedural_y_no_el_placeholder(): void
    {
        $source = File::get(base_path('app/Filament/Tenant/Pages/TutorialViewer.php'));

        $this->assertStringContainsString('TutorialCover::svg(', $source);
        $this->assertStringNotContainsString('placeholder.png', $source);
        $this->assertFileDoesNotExist(public_path('images/tutorials/placeholder.png'));
    }

    public function test_el_dashboard_pone_el_tutorial_de_instalar_como_tarjeta_con_su_ilustracion(): void
    {
        $blade = File::get(resource_path('views/filament/tenant/pages/custom-dashboard.blade.php'));
        $css = File::get(resource_path('css/filament/tenant/dashboard.css'));

        $this->assertStringContainsString("TutorialCover::icon('instalar-app')", $blade);
        $this->assertStringContainsString('class="paso-ilustracion"', $blade);
        $this->assertStringNotContainsString('primeros-pasos-pie', $blade);
        $this->assertStringContainsString('.paso .paso-ilustracion', $css);
    }
}
