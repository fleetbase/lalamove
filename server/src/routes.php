<?php

use Fleetbase\Lalamove\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

/*
 * The extension's only route: the address Lalamove calls with what happened to an order. Nobody is signed in, the
 * signature is checked instead; it is throttled, and it answers 200 to the empty call Lalamove makes when the address
 * is set.
 */
Route::prefix(config('lalamove.api.routing.prefix', 'lalamove'))->group(function ($router) {
    $router->match(['get', 'post'], 'webhooks/{connection}', [WebhookController::class, 'receive'])->middleware('throttle:240,1')->where('connection', '[A-Za-z0-9_\-]+');
});
