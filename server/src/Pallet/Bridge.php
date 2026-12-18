<?php

namespace Fleetbase\Lalamove\Pallet;

use Fleetbase\Lalamove\Api\WebhookEvent;
use Fleetbase\Lalamove\Support\Connection;
use Fleetbase\Lalamove\Webhooks\Hub;
use Fleetbase\Pallet\Carriers\Carriers;
use Fleetbase\Pallet\Models\CarrierAccount;
use Fleetbase\Pallet\Support\CarrierAccounts;
use Fleetbase\Pallet\Support\CarrierTracking;

/**
 * Everything that ties this extension to Pallet, in one place, and only called when Pallet is installed: the driver,
 * how a webhook's connection id is turned into a carrier account's keys, and how an event reaches a shipment.
 */
class Bridge
{
    public static function register(): void
    {
        Carriers::register(LalamoveCarrier::class);
        Hub::resolver('pallet', [self::class, 'connection']);
        Hub::receiver('pallet', [self::class, 'receive']);
    }

    /** A carrier account of Pallet as a connection, by its public id; null for another product's id or an account that is off. */
    public static function connection(string $id): ?Connection
    {
        if (!str_starts_with($id, 'carrier_account_') || !CarrierAccounts::ready()) {
            return null;
        }
        $account = CarrierAccount::where('carrier', LalamoveCarrier::KEY)->where('public_id', $id)->first();
        if (!$account || !$account->is_enabled) {
            return null;
        }
        $context = CarrierAccounts::context($account);

        return new Connection($context->id, $context->companyUuid, (string) $context->credential('api_key', ''), (string) $context->credential('api_secret', ''), strtoupper((string) $context->credential('market', '')), $context->isSandbox, $context->timeout);
    }

    /** Hands Pallet what an event means for one of its shipments. False when it is about nothing Pallet booked. */
    public static function receive(Connection $connection, WebhookEvent $event): bool
    {
        $driver = Carriers::get(LalamoveCarrier::KEY);
        $update = $driver instanceof LalamoveCarrier ? $driver->fromEvent($event, $connection->companyUuid) : null;

        return $update !== null && CarrierTracking::push(LalamoveCarrier::KEY, $connection->companyUuid, $update) !== null;
    }
}
