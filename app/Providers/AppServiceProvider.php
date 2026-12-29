<?php

namespace App\Providers;

use App\Support\ProxyScheme;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Filament\Facades\Filament;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;
use Filament\Support\Facades\FilamentView;
use App\Filament\Tenant\Widgets\ProductNotificationsWidget;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // TLS detrás de proxy: Cloudflare (túnel o proxy con origen http) manda
        // `X-Forwarded-Proto: http` y `CF-Visitor: {"scheme":"https"}`; el TLS propio de Caddy
        // (prod) ya llega como `HTTPS=on`. Si no detectamos https acá, Filament arma en http:// la
        // URL de sus componentes Alpine (`x-load-src`, p. ej. el Choices.js del Select) y el
        // navegador los bloquea por mixed content: el Select searchable queda vacío y chiquito.
        // Va en register() y no en boot() porque `TenantPanelProvider::panel()` ya llama a
        // `asset()` al registrarse. La remedida con TrustProxies en middleware llega tarde.
        if (ProxyScheme::isHttps(request())) {
            URL::forceScheme('https');
        }

        // Contexto de tenant de la request (lo lee `TenantScope`). `scoped` = una instancia por
        // request/job: se descarta entre requests (Octane) y entre jobs de un worker, así que el
        // tenant de un webhook no se filtra al siguiente. Ver App\Support\TenantContext.
        $this->app->scoped(TenantContext::class);

        // Clima por código postal: una instancia por request para que el memo interno evite
        // geocodificar/consultar dos veces el mismo CP cuando la pantalla pide varios datos.
        $this->app->scoped(\App\Services\Weather\WeatherService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // El worker de cola NO es "consola" para el contexto de tenant: cada job arranca CERRADO y el
        // job que necesite datos fija su grupo (`TenantContext::use`). Laravel descarta los `scoped`
        // al terminar cada job, así que el contexto no pasa de un job al siguiente (y estos listeners
        // dejan el estado limpio incluso si el job falla).
        Queue::before(fn () => app(TenantContext::class)->markJob());
        Queue::after(fn () => app(TenantContext::class)->unmarkJob());
        Queue::failing(fn () => app(TenantContext::class)->unmarkJob());

        Livewire::component('product-notifications-widget', ProductNotificationsWidget::class);
        
        FilamentView::registerRenderHook(
            PanelsRenderHook::SIDEBAR_NAV_START,
            fn (): string => Blade::render('<livewire:ActionShortcuts />'),
        );
        FilamentView::registerrenderhook(
            PanelsRenderHook::HEAD_END,
            fn () => view('analyticsTag'),        
        );

        // WS4 · T4.6 / hallazgo H1 (resuelto en T9.5): el manifest dinámico de la PWA
        // se declara en el head de los paneles Filament, que son las páginas que SÍ se
        // renderizan. Antes el único `rel="manifest"` vivía en resources/views/
        // welcome.blade.php, una vista muerta (0 referencias; `/` redirige a
        // /tenant/login), así que ningún navegador descubría el manifest.
        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            fn () => view('filament.manifest-link'),
        );

        // PWA (Fase 2): registro del service worker + barra de «sin conexión».
        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            fn () => view('filament.pwa-runtime'),
        );

        // PWA (Fase 3 · acciones sin conexión): cola de acciones cargadas sin señal. Va en
        // todas las páginas del panel tenant: refresca el catálogo (lugares, plantas vivas,
        // tipos) y el token CSRF, y manda la cola apenas vuelve la red. Ver
        // resources/views/pwa/offline-queue.blade.php y OfflineActionsController.
        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            function () {
                $user = auth()->user();

                if ($user === null || $user->tenant_id === null) {
                    return '';
                }

                return view('pwa.offline-queue');
            },
        );

        // PWA (Fase 3): borrador offline de la acción. Se muestra sólo en la pantalla de
        // crear acción: en la carga inicial por la ruta y, cuando Livewire re-renderiza la
        // página tras un commit, porque el POST va a livewire.update y la ruta ya no es la
        // de Filament (si se filtrara por ruta, el morph de Livewire sacaría el aviso).
        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_START,
            function () {
                $route = request()->route()?->getName() ?? '';

                if ($route === 'filament.tenant.resources.actions.create') {
                    return view('filament.tenant.pages.partials.borrador-accion');
                }

                // Ojo: la ruta de Livewire se llama 'default.livewire.update' (el prefijo
                // sale de la config; ends_with cubre cualquier prefijo).
                if (str_ends_with($route, 'livewire.update')) {
                    foreach ((array) request()->input('components', []) as $componente) {
                        // En el POST de Livewire el snapshot viaja como string JSON.
                        $snapshot = $componente['snapshot'] ?? null;
                        $snapshot = is_string($snapshot) ? json_decode($snapshot, true) : $snapshot;
                        $nombre = $snapshot['memo']['name'] ?? '';
                        if (is_string($nombre) && str_contains($nombre, 'create-actions')) {
                            return view('filament.tenant.pages.partials.borrador-accion');
                        }
                    }
                }

                return '';
            },
        );

    }
}
