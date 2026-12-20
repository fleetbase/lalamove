<?php

namespace Fleetbase\Lalamove\Providers;

use Fleetbase\Lalamove\Carrier\Bridge;
use Illuminate\Support\ServiceProvider;

/**
 * Lalamove, as a carrier of Fleetbase. The driver is registered with Fleetbase's carrier framework (core-api), and
 * every module that books with carriers can use it: Pallet does today. No module is required.
 */
class LalamoveServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/lalamove.php', 'lalamove');
    }

    public function boot()
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes.php');
        $this->loadMigrationsFrom(__DIR__ . '/../../migrations');
        if (class_exists(\Fleetbase\Carriers\Carriers::class)) {
            Bridge::register();
        }
    }
}
