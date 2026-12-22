<?php

namespace Fleetbase\Lalamove\Api;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Lalamove's API v3 and nothing else: signing, quotations, orders, drivers, cancelling, the webhook address. It knows
 * neither Pallet nor Fleet-Ops; each product has an adapter that translates its own order into these calls.
 *
 * Every request is signed with the secret: HMAC-SHA256 over "{ms}\r\n{METHOD}\r\n{/v3/path}\r\n\r\n{body}", sent as
 * `Authorization: hmac {key}:{ms}:{signature}` with the market and a request id.
 *
 * Verified against developers.lalamove.com on 2026-12-18, not against the sandbox.
 */
class LalamoveClient
{
    public const HOST         = 'https://rest.lalamove.com';
    public const SANDBOX_HOST = 'https://rest.sandbox.lalamove.com';
    public const VERSION      = '/v3';

    /** Every request id of the last calls, newest last: what Lalamove's support asks for. */
    public array $requestIds = [];

    public function __construct(
        private readonly string $key,
        private readonly string $secret,
        public readonly string $market,
        public readonly bool $isSandbox = false,
        private readonly int $timeout = 15,
    ) {
    }

    public function host(): string
    {
        return $this->isSandbox ? self::SANDBOX_HOST : self::HOST;
    }

    public static function sign(string $secret, string|int $timestamp, string $method, string $path, string $body = ''): string
    {
        return hash_hmac('sha256', "{$timestamp}\r\n" . strtoupper($method) . "\r\n{$path}\r\n\r\n{$body}", $secret);
    }

    /**
     * @param ?array $data what goes under `data` in the body
     *
     * @return array what came under `data`, or the whole answer
     *
     * @throws LalamoveException
     */
    public function call(string $method, string $path, ?array $data = null): array
    {
        $method             = strtoupper($method);
        $path               = self::VERSION . '/' . ltrim($path, '/');
        $body               = $data === null ? '' : json_encode(['data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp          = (string) (int) floor(microtime(true) * 1000);
        $requestId          = (string) Str::uuid();
        $this->requestIds[] = $requestId;
        $request            = Http::timeout($this->timeout)->connectTimeout(min(5, $this->timeout))->acceptJson()->withHeaders([
            'Authorization' => 'hmac ' . $this->key . ':' . $timestamp . ':' . self::sign($this->secret, $timestamp, $method, $path, $body),
            'Market'        => strtoupper($this->market),
            'Request-ID'    => $requestId,
        ]);
        if ($body !== '') {
            // the body that is sent has to be the body that was signed, byte for byte
            $request = $request->withBody($body, 'application/json');
        }
        try {
            $response = $request->send($method, $this->host() . $path);
        } catch (ConnectionException $failed) {
            throw new LalamoveException('Lalamove did not answer.', 0, null, null, $failed);
        }
        if ($response->failed()) {
            throw self::failure($response);
        }
        $answer = $response->json();

        return is_array($answer) ? (array) ($answer['data'] ?? $answer) : [];
    }

    /** Lalamove answers errors in two shapes: `{"errors":[{id,message,detail}]}` (or one object) and `{"message":"ERR_…"}`. */
    private static function failure(Response $response): LalamoveException
    {
        $answer = (array) ($response->json() ?? []);
        $errors = $answer['errors'] ?? null;
        $first  = is_array($errors) ? (array_is_list($errors) ? ($errors[0] ?? []) : $errors) : [];
        $id     = $first['id'] ?? null;
        $text   = $first['message'] ?? null;
        if ($id === null && is_string($answer['message'] ?? null)) {
            [$id, $text] = str_starts_with($answer['message'], 'ERR_') ? [$answer['message'], null] : [null, $answer['message']];
        }

        return new LalamoveException((string) ($text ?? $id ?? "HTTP {$response->status()}"), $response->status(), is_string($id) ? $id : null, isset($first['detail']) ? (string) $first['detail'] : null);
    }

    /** The market's cities with the vehicles (service types) each has, their sizes, loads and special requests. */
    public function cities(): array
    {
        return array_values(array_filter($this->call('GET', 'cities'), 'is_array'));
    }

    /**
     * @param array<int, array{lat: float|string, lng: float|string, address: string}>                       $stops the pickup first
     * @param array{scheduleAt?: ?string, specialRequests?: string[], isRouteOptimized?: bool, item?: array} $more
     */
    public function quotation(string $serviceType, array $stops, array $more = []): array
    {
        return $this->call('POST', 'quotations', array_filter([
            'serviceType'      => $serviceType,
            'language'         => Markets::language($this->market),
            'stops'            => array_map(fn (array $stop) => ['coordinates' => ['lat' => (string) $stop['lat'], 'lng' => (string) $stop['lng']], 'address' => (string) $stop['address']], array_values($stops)),
            'scheduleAt'       => $more['scheduleAt'] ?? null,
            'specialRequests'  => array_values($more['specialRequests'] ?? []) ?: null,
            'isRouteOptimized' => $more['isRouteOptimized'] ?? null,
            'item'             => $more['item'] ?? null,
        ], fn ($value) => $value !== null));
    }

    public function getQuotation(string $quotationId): array
    {
        return $this->call('GET', 'quotations/' . rawurlencode($quotationId));
    }

    /**
     * @param array{stopId: string, name: string, phone: string}                                $sender
     * @param array<int, array{stopId: string, name: string, phone: string, remarks?: ?string}> $recipients
     * @param array<string, scalar>                                                             $metadata   comes back on the order
     */
    public function order(string $quotationId, array $sender, array $recipients, bool $isPodEnabled = false, array $metadata = []): array
    {
        return $this->call('POST', 'orders', array_filter([
            'quotationId'  => $quotationId,
            'sender'       => $sender,
            'recipients'   => array_map(fn (array $one) => array_filter($one, fn ($value) => $value !== null && $value !== ''), array_values($recipients)),
            'isPODEnabled' => $isPodEnabled,
            'metadata'     => $metadata ?: null,
        ], fn ($value) => $value !== null));
    }

    public function getOrder(string $orderId): array
    {
        return $this->call('GET', 'orders/' . rawurlencode($orderId));
    }

    /** Only answers from shortly before the pickup until the order is done; 403 outside of that. */
    public function driver(string $orderId, string $driverId): array
    {
        return $this->call('GET', 'orders/' . rawurlencode($orderId) . '/drivers/' . rawurlencode($driverId));
    }

    /** Allowed while a driver is looked for and for five minutes after one accepted; 409 afterwards. */
    public function cancelOrder(string $orderId): void
    {
        $this->call('DELETE', 'orders/' . rawurlencode($orderId));
    }

    /** A tip that makes the order more attractive; only before a driver accepted, and each one higher than the last. */
    public function priorityFee(string $orderId, string $amount): array
    {
        return $this->call('POST', 'orders/' . rawurlencode($orderId) . '/priority-fee', ['priorityFee' => $amount]);
    }

    /** One address per key and market. Lalamove calls it at once and takes it only when it answers 200. */
    public function setWebhook(string $url): array
    {
        return $this->call('PATCH', 'webhook', ['url' => $url]);
    }
}
