<?php

namespace Fleetbase\Lalamove\Webhooks;

use Fleetbase\Lalamove\Api\WebhookEvent;
use Fleetbase\Lalamove\Support\Connection;

/**
 * The one address Lalamove calls, for every product this extension serves.
 *
 * Lalamove takes a single webhook address per API key and market, while Pallet and Fleet-Ops may both hold orders
 * placed with the same key. So neither product's own address is given to Lalamove: this one is
 * (`{api}/lalamove/webhooks/{connection id}`), the signature is checked here once, and the event is handed to every
 * product that registered, each of which looks whether the order is its own.
 *
 *     Hub::resolver(fn (string $id) => …Connection or null);              // who can find the keys of a connection id
 *     Hub::receiver(fn (Connection $connection, WebhookEvent $event) => …); // who wants the events
 */
class Hub
{
    /** @var array<string, callable(string): ?Connection> */
    protected static array $resolvers = [];
    /** @var array<string, callable(Connection, WebhookEvent): mixed> */
    protected static array $receivers = [];

    public static function resolver(string $product, callable $resolver): void
    {
        static::$resolvers[$product] = $resolver;
    }

    public static function receiver(string $product, callable $receiver): void
    {
        static::$receivers[$product] = $receiver;
    }

    public static function forget(): void
    {
        static::$resolvers = static::$receivers = [];
    }

    public static function path(string $connectionId): string
    {
        return '/' . trim(config('lalamove.api.routing.prefix', 'lalamove'), '/') . '/webhooks/' . $connectionId;
    }

    /** The address to give Lalamove for a connection. */
    public static function url(string $connectionId): string
    {
        return url(self::path($connectionId));
    }

    public static function connection(string $id): ?Connection
    {
        foreach (static::$resolvers as $resolver) {
            if (($found = $resolver($id)) instanceof Connection) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Lalamove called the address of a connection.
     *
     * @param string[] $paths the path it may have signed: the one it was given, and the one the call came in on
     *
     * @return array{0: int, 1: array} the status to answer with, and the body
     */
    public static function handle(string $connectionId, string $body, array $paths = []): array
    {
        $event = WebhookEvent::read($body);
        if (!$event) {
            // the empty call Lalamove makes when the address is set: it only wants a 200
            return [200, ['status' => 'ok']];
        }
        try {
            $connection = self::connection($connectionId);
        } catch (\Throwable $failed) {
            report($failed);

            return [500, ['error' => 'The update could not be taken.']];
        }
        if (!$connection) {
            return [404, ['error' => 'There is no such Lalamove connection.']];
        }
        $paths = [(string) parse_url(self::url($connectionId), PHP_URL_PATH), self::path($connectionId), ...$paths];
        if (!$event->isSignedBy($connection->key, $connection->secret, ...$paths)) {
            return [401, ['error' => 'The signature does not match.']];
        }
        $took = 0;
        foreach (static::$receivers as $receiver) {
            try {
                $took += $receiver($connection, $event) ? 1 : 0;
            } catch (\Throwable $failed) {
                // one product failing must not keep the event from the other, nor make Lalamove send it ten times
                report($failed);
            }
        }

        return [200, ['status' => 'ok', 'updated' => $took]];
    }
}
