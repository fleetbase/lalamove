<?php

namespace Fleetbase\Lalamove\Tests\Fakes;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Lalamove's API v3 as its documentation describes it, for tests: nothing leaves the machine. It checks the signature
 * of every call the way Lalamove does (written here from the documentation, not shared with the client), keeps the
 * orders it was given, and can be told to fail a call.
 */
class FakeLalamove
{
    public const HOSTS = ['rest.sandbox.lalamove.com', 'rest.lalamove.com'];

    /** @var array<int, array{0: string, 1: string, 2: array, 3: string}> method, path, body's data, host */
    public array $calls = [];
    /** @var array<string, array> */
    public array $orders = [];
    /** @var array<string, array> */
    public array $drivers = [];
    /** @var array<string, array{0: int, 1: array}|string> "METHOD /v3/path" (a * ends a prefix) → [status, body] or 'timeout' */
    public array $fails  = [];
    public array $prices = ['MOTORCYCLE' => '8.60', 'CAR' => '15.20', 'VAN' => '28.00'];
    public int $next     = 0;

    public function __construct(public string $key = 'pk_test_abc', public string $secret = 'sk_test_secret', public string $market = 'SG')
    {
    }

    public function install(): static
    {
        Http::fake(fn (Request $request) => $this->answer($request));

        return $this;
    }

    public static function error(int $status, string $id, string $message = '', ?string $detail = null): array
    {
        return [$status, ['errors' => [array_filter(['id' => $id, 'message' => $message ?: $id, 'detail' => $detail])]]];
    }

    /** @return array<int, array> the calls of one kind, e.g. 'POST /v3/orders' */
    public function called(string $what): array
    {
        return array_values(array_filter($this->calls, fn (array $call) => str_starts_with("{$call[0]} {$call[1]}", $what)));
    }

    public function cities(): array
    {
        $size = fn (string $l, string $w, string $h) => ['length' => ['value' => $l, 'unit' => 'm'], 'width' => ['value' => $w, 'unit' => 'm'], 'height' => ['value' => $h, 'unit' => 'm']];

        return [['locode' => 'SG SIN', 'name' => 'Singapore', 'services' => [
            ['key' => 'VAN', 'description' => '1.7M Van', 'dimensions' => $size('1.7', '1.2', '1.2'), 'load' => ['value' => '500', 'unit' => 'kg'], 'specialRequests' => [['name' => 'DOOR_TO_DOOR_1DRIVER', 'description' => 'Door-to-door (driver helps)']]],
            ['key' => 'MOTORCYCLE', 'description' => 'Motorcycle', 'dimensions' => $size('0.4', '0.4', '0.4'), 'load' => ['value' => '8', 'unit' => 'kg'], 'specialRequests' => [['name' => 'THERMAL_BAG_1', 'description' => 'Thermal bag']]],
            ['key' => 'CAR', 'description' => 'Car', 'dimensions' => $size('0.7', '0.5', '0.5'), 'load' => ['value' => '20', 'unit' => 'kg'], 'specialRequests' => []],
        ]]];
    }

    private function answer(Request $request)
    {
        $host   = (string) parse_url($request->url(), PHP_URL_HOST);
        $path   = (string) parse_url($request->url(), PHP_URL_PATH);
        $method = strtoupper($request->method());
        $body   = (string) $request->body();
        $data   = (array) (json_decode($body, true)['data'] ?? []);
        if (!in_array($host, self::HOSTS, true)) {
            return Http::response(['message' => 'not Lalamove'], 599);
        }
        $this->calls[] = [$method, $path, $data, $host];
        // "hmac <key>:<milliseconds>:<signature>", the signature over time, method, path and body with CRLF between
        if (!preg_match('/^hmac ([^:]+):(\d{13}):([0-9a-f]{64})$/', (string) $request->header('Authorization')[0], $auth)
            || $auth[1] !== $this->key
            || !hash_equals(hash_hmac('sha256', "{$auth[2]}\r\n{$method}\r\n{$path}\r\n\r\n{$body}", $this->secret), $auth[3])) {
            return Http::response(['message' => 'Unauthorized'], 401);
        }
        if (($request->header('Market')[0] ?? '') !== $this->market) {
            return Http::response(['errors' => [['id' => 'ERR_INVALID_MARKET', 'message' => 'Invalid market']]], 422);
        }
        if (empty($request->header('Request-ID')[0])) {
            return Http::response(['errors' => [['id' => 'ERR_MISSING_HTTP_HEADER', 'message' => 'Request-ID']]], 422);
        }
        foreach ($this->fails as $what => $fail) {
            if ("{$method} {$path}" === $what || (str_ends_with($what, '*') && str_starts_with("{$method} {$path}", rtrim($what, '*')))) {
                if ($fail === 'timeout') {
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }

                return Http::response($fail[1], $fail[0]);
            }
        }
        $found = fn (?array $one) => $one === null ? Http::response(['errors' => [['id' => 'ERR_ORDER_NOT_FOUND', 'message' => 'Order not found']]], 404) : Http::response(['data' => $one], 200);

        return match (true) {
            $method === 'GET' && $path === '/v3/cities'                                                => Http::response(['data' => $this->cities()], 200),
            $method === 'PATCH' && $path === '/v3/webhook'                                             => Http::response(['data' => ['url' => $data['url'] ?? null]], 200),
            $method === 'POST' && $path === '/v3/quotations'                                           => $this->quote($data),
            $method === 'POST' && $path === '/v3/orders'                                               => $this->place($data),
            $method === 'GET' && preg_match('#^/v3/orders/([^/]+)/drivers/([^/]+)$#', $path, $m) === 1 => isset($this->drivers[$m[2]]) ? Http::response(['data' => $this->drivers[$m[2]]], 200) : Http::response(['errors' => [['id' => 'ERR_DRIVER_NOT_FOUND', 'message' => 'Driver not found']]], 403),
            $method === 'GET' && preg_match('#^/v3/orders/([^/]+)$#', $path, $m) === 1                 => $found($this->orders[$m[1]] ?? null),
            $method === 'DELETE' && preg_match('#^/v3/orders/([^/]+)$#', $path, $m) === 1              => $this->cancel($m[1]),
            default                                                                                    => Http::response(['message' => 'Not found'], 404),
        };
    }

    private function quote(array $data)
    {
        $service = (string) ($data['serviceType'] ?? '');
        if (!isset($this->prices[$service])) {
            return Http::response(['errors' => [['id' => 'ERR_INVALID_SERVICE_TYPE', 'message' => 'Invalid service type']]], 422);
        }
        if (count($data['stops'] ?? []) < 2 || !is_string($data['stops'][0]['coordinates']['lat'] ?? null) || empty($data['language'])) {
            return Http::response(['errors' => [['id' => 'ERR_INVALID_FIELD', 'message' => 'Invalid field', 'detail' => 'stops']]], 422);
        }
        $n = ++$this->next;

        return Http::response(['data' => [
            'quotationId'    => "30{$n}", 'scheduleAt' => $data['scheduleAt'] ?? now()->utc()->format('Y-m-d\TH:i:s.00\Z'), 'expiresAt' => now()->addMinutes(5)->utc()->format('Y-m-d\TH:i:s.00\Z'),
            'serviceType'    => $service, 'specialRequests' => $data['specialRequests'] ?? [], 'language' => $data['language'], 'isRouteOptimized' => false,
            'stops'          => array_map(fn (array $stop, int $at) => ['stopId' => "30{$n}-{$at}"] + $stop, $data['stops'], array_keys($data['stops'])),
            'priceBreakdown' => ['base' => $this->prices[$service], 'totalBeforeOptimization' => $this->prices[$service], 'totalExcludePriorityFee' => $this->prices[$service], 'total' => $this->prices[$service], 'currency' => 'SGD'],
            'distance'       => ['value' => '12300', 'unit' => 'm'],
        ]], 201);
    }

    private function place(array $data)
    {
        if (empty($data['quotationId']) || empty($data['sender']['stopId']) || empty($data['recipients'][0]['stopId']) || !preg_match('/^\+\d{8,15}$/', (string) ($data['sender']['phone'] ?? '')) || !preg_match('/^\+\d{8,15}$/', (string) ($data['recipients'][0]['phone'] ?? ''))) {
            return Http::response(['errors' => [['id' => 'ERR_INVALID_FIELD', 'message' => 'Invalid field']]], 422);
        }
        $id                = '1070000000' . (++$this->next);
        $this->orders[$id] = [
            'orderId'        => $id, 'quotationId' => $data['quotationId'], 'driverId' => '', 'shareLink' => "https://share.sandbox.lalamove.com/?SG{$id}", 'status' => 'ASSIGNING_DRIVER',
            'priceBreakdown' => ['base' => '15.20', 'total' => '15.20', 'currency' => 'SGD', 'priorityFee' => '0'], 'distance' => ['value' => '12300', 'unit' => 'm'],
            'stops'          => [['coordinates' => ['lat' => '1.3', 'lng' => '103.7'], 'address' => 'from', 'name' => $data['sender']['name'], 'phone' => $data['sender']['phone']], ['coordinates' => ['lat' => '1.28', 'lng' => '103.86'], 'address' => 'to', 'name' => $data['recipients'][0]['name'], 'phone' => $data['recipients'][0]['phone']] + (!empty($data['isPODEnabled']) ? ['POD' => ['status' => 'PENDING']] : [])],
            'metadata'       => $data['metadata'] ?? [],
        ];

        return Http::response(['data' => $this->orders[$id]], 201);
    }

    private function cancel(string $id)
    {
        if (!isset($this->orders[$id])) {
            return Http::response(['errors' => [['id' => 'ERR_ORDER_NOT_FOUND', 'message' => 'Order not found']]], 404);
        }
        if ($this->orders[$id]['status'] !== 'ASSIGNING_DRIVER') {
            return Http::response(['errors' => [['id' => 'ERR_CANCELLATION_FORBIDDEN', 'message' => 'Cancellation is not allowed']]], 409);
        }
        $this->orders[$id]['status'] = 'CANCELED';

        return Http::response('', 204);
    }

    /** A call as Lalamove makes it to a webhook address: `data` signed with the secret, the address's path in it. */
    public function event(string $type, array $data, string $path, ?string $secret = null, ?string $key = null, ?int $at = null): string
    {
        $at ??= now()->timestamp;
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $sign = hash_hmac('sha256', "{$at}\r\nPOST\r\n{$path}\r\n\r\n{$json}", $secret ?? $this->secret);

        return '{"apiKey":"' . ($key ?? $this->key) . '","timestamp":' . $at . ',"signature":"' . $sign . '","eventId":"' . strtoupper(bin2hex(random_bytes(8))) . '","eventType":"' . $type . '","eventVersion":"v3","data":' . $json . '}';
    }
}
