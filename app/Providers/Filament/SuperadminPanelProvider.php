<?php

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Filament\View\PanelsRenderHook;
use App\Http\Middleware\LogUsageMiddleware;
use App\Http\Middleware\EnsurePasskeyVerified;
use App\Filament\Pages\UsageAnalytics;


class SuperadminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('superadmin')
            ->path('superadmin')
            ->login()
            // C4e (WS9/T9.5): mismo criterio que el panel tenant (el SuperAdmin no setea
            // logo propio y usa el default de Filament, pero si comparte el nombre).
            ->brandName(fn() => config('platform.brand_name') ?: config('app.name'))
            ->colors([
                'primary' => Color::hex('#006400'),
            ])
            ->font(family: 'Inter')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Pages\Dashboard::class,
                UsageAnalytics::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                Widgets\AccountWidget::class,
                Widgets\FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                LogUsageMiddleware::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                // Segundo factor obligatorio con passkey (WebAuthn) para el superadmin:
                // sin passkey registrada → "Seguridad" a enrolar; con passkey y sesión sin
                // verificar (login por contraseña) → "Verificar identidad". Ver el middleware.
                EnsurePasskeyVerified::class,
            ])
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn (): \Illuminate\Contracts\View\View => view('filament.components.passkey-login-button', [
                    'redirect' => url($panel->getPath()),
                ]),
            )
            ->authGuard('web');
            
    }
}
