<?php

namespace Fleetbase\Lalamove\Providers;

use Fleetbase\Lalamove\Pallet\Bridge;
use Illuminate\Support\ServiceProvider;

/**
 * Lalamove, for whichever Fleetbase products are installed. It serves Pallet today (a shipping carrier); the Fleet-Ops
 * half (an integrated vendor from the same client and the same keys) waits for Fleet-Ops to take vendors from
 * extensions, see docs/fleetops-proposal.md. Neither product is required.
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
        if (class_exists(\Fleetbase\Pallet\Carriers\Carriers::class)) {
            Bridge::register();
        }
        // Fleet-Ops: nothing yet. When it has IntegratedVendors::register(), FleetOps\Bridge::register() goes here.
    }
}
