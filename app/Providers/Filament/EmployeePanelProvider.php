<?php

namespace App\Providers\Filament;

use App\Filament\Employee\Pages\EmployeeLogin;
use App\Filament\Employee\Pages\MyDashboard;
use App\Filament\Palette;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The employee portal at /me: phone-first, shows only the signed-in employee's own data.
 */
class EmployeePanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('me')
            ->path('me')
            ->login(EmployeeLogin::class)
            ->brandName('متابعة الرافعات')
            ->brandLogo(fn (): View => view('components.brand'))
            ->font('IBM Plex Sans Arabic')
            ->viteTheme('resources/css/filament/employee/theme.css')
            ->colors(Palette::colors())
            ->maxContentWidth(Width::SixExtraLarge)
            ->navigation(false)
            ->discoverPages(in: app_path('Filament/Employee/Pages'), for: 'App\Filament\Employee\Pages')
            ->pages([
                MyDashboard::class,
            ])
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
