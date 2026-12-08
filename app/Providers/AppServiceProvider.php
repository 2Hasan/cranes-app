<?php

namespace App\Providers;

use App\Models\TireReturn;
use App\Observers\TireReturnObserver;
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
    }
}
