<?php

namespace UserDiscounts;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Config;

class UserDiscountsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/user_discounts.php', 'user_discounts');

        $this->app->singleton(DiscountManager::class, function ($app) {
            return new DiscountManager(config('user_discounts'));
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/user_discounts.php' => config_path('user_discounts.php'),
        ], 'config');

        $this->publishes([
            __DIR__.'/../database/migrations/' => database_path('migrations'),
        ], 'migrations');

        // Load migrations when running tests via Testbench
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}