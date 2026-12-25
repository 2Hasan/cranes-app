<?php

namespace App\Providers\Filament;

use App\Enums\AdminNavigation;
use App\Filament\Auth\SetInitialPassword;
use App\Filament\Pages\HomeDashboard;
use App\Filament\Palette;
use App\Filament\PhoneNavigation;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->passwordReset(resetAction: SetInitialPassword::class)
            ->brandName('متابعة الرافعات')
            ->brandLogo(fn (): View => view('components.brand'))
            ->font('IBM Plex Sans Arabic')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->colors(Palette::colors())
            ->maxContentWidth(Width::Full)
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('17rem')
            ->navigationGroups(AdminNavigation::class)
            ->renderHook(
                PanelsRenderHook::STYLES_AFTER,
                fn () => view('components.admin-styles'),
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_END,
                fn () => view('components.open-active-group'),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn () => view('components.pwa-head'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('components.push-notifications'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('components.phone-nav', ['items' => PhoneNavigation::items()]),
            )
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                HomeDashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
