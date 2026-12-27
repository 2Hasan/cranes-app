<?php

namespace App\Providers;

use App\Models\TireReturn;
use App\Models\TireTransfer;
use App\Observers\TirePointsObserver;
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
        // Whatever deletes a tire transfer or return, the points it earned go with it.
        TireTransfer::observe(TirePointsObserver::class);
        TireReturn::observe(TirePointsObserver::class);

        // Tables read as cards on phones: every column and row action stays visible without sideways scrolling.
        // Numbers keep Western digits, whatever digits the server's own Arabic locale would use.
        Table::configureUsing(fn (Table $table): Table => $table->stackedOnMobile()->defaultNumberLocale('en'));

        // A chosen date reads as the tables and the rosters write it. The value itself is not changed.
        DatePicker::configureUsing(fn (DatePicker $picker): DatePicker => $picker->displayFormat('j/n/Y'));
    }
}
