<?php

return [
    'api' => [
        'routing' => [
            // the webhook address is {api}/{prefix}/webhooks/{connection id}; changing it means connecting every account again
            'prefix' => env('LALAMOVE_ROUTE_PREFIX', 'lalamove'),
        ],
    ],
];
