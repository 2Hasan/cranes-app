<?php

namespace App\Providers;

use App\Models\TireReturn;
use App\Observers\TireReturnObserver;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Table;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Tire returns earn points through an observer, so the tire module's own code stays unchanged.
        TireReturn::observe(TireReturnObserver::class);

        // Tables read as cards on phones: every column and row action stays visible without sideways scrolling.
        // Numbers keep Western digits, whatever digits the server's own Arabic locale would use.
        Table::configureUsing(fn (Table $table): Table => $table->stackedOnMobile()->defaultNumberLocale('en'));

        // A chosen date reads as the tables and the rosters write it. The value itself is not changed.
        DatePicker::configureUsing(fn (DatePicker $picker): DatePicker => $picker->displayFormat('j/n/Y'));
    }
}
