<?php

namespace Fleetbase\Lalamove\Http\Controllers;

use Fleetbase\Lalamove\Webhooks\Hub;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Where Lalamove calls. Nobody is signed in: the signature in the body is what is checked (see {@see Hub}). */
class WebhookController extends Controller
{
    public function receive(Request $request, string $connection): JsonResponse
    {
        [$status, $body] = Hub::handle($connection, (string) $request->getContent(), ['/' . ltrim($request->path(), '/'), (string) parse_url($request->getRequestUri(), PHP_URL_PATH)]);

        return response()->json($body, $status);
    }
}
