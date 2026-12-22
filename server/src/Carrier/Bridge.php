<?php

namespace Fleetbase\Lalamove\Carrier;

use Fleetbase\Carriers\Accounts;
use Fleetbase\Carriers\Carriers;
use Fleetbase\Carriers\Webhooks;
use Fleetbase\Lalamove\Api\WebhookEvent;
use Fleetbase\Lalamove\Support\Connection;
use Fleetbase\Lalamove\Webhooks\Hub;

/**
 * Everything that ties this extension to Fleetbase's carrier framework, in one place: the driver, how a webhook's
 * connection id is turned into a carrier account's keys, and how an event reaches whichever module booked the order
 * (Pallet, Fleet-Ops: the extension knows neither).
 */
class Bridge
{
    public static function register(): void
    {
        Carriers::register(LalamoveCarrier::class);
        Hub::resolver('carriers', [self::class, 'connection']);
        Hub::receiver('carriers', [self::class, 'receive']);
    }

    /** A carrier account as a connection, by its public id; null for another kind of id or an account that is off. */
    public static function connection(string $id): ?Connection
    {
        $context = str_starts_with($id, 'carrier_account_') ? Accounts::account(LalamoveCarrier::KEY, $id) : null;
        if (!$context) {
            return null;
        }

        return new Connection($context->id, $context->companyUuid, (string) $context->credential('api_key', ''), (string) $context->credential('api_secret', ''), strtoupper((string) $context->credential('market', '')), $context->isSandbox, $context->timeout);
    }

    /** Hands the modules what an event means for a booking. False when it is about nothing anybody here booked. */
    public static function receive(Connection $connection, WebhookEvent $event): bool
    {
        $driver = Carriers::get(LalamoveCarrier::KEY);
        $update = $driver instanceof LalamoveCarrier ? $driver->fromEvent($event, $connection->companyUuid) : null;

        return $update !== null && Webhooks::push(LalamoveCarrier::KEY, $connection->companyUuid, $update) > 0;
    }
}
