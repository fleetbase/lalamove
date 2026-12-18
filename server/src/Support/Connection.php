<?php

namespace Fleetbase\Lalamove\Support;

use Fleetbase\Lalamove\Api\LalamoveClient;

/**
 * One organization's connection to Lalamove, whichever product keeps it: a carrier account of Pallet today, an
 * integrated vendor of Fleet-Ops later. `id` is that record's public id; it is the last part of the webhook address
 * Lalamove is given for the connection, so a call can be traced to the keys its signature has to match.
 */
final class Connection
{
    public function __construct(
        public readonly string $id,
        public readonly string $companyUuid,
        public readonly string $key,
        public readonly string $secret,
        public readonly string $market,
        public readonly bool $isSandbox = false,
        public readonly int $timeout = 15,
    ) {
    }

    public function client(): LalamoveClient
    {
        return new LalamoveClient($this->key, $this->secret, $this->market, $this->isSandbox, $this->timeout);
    }
}
