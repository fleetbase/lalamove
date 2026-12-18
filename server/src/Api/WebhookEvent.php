<?php

namespace Fleetbase\Lalamove\Api;

/**
 * One call of Lalamove to a webhook address, version 3:
 *
 *     {"apiKey": "pk_…", "timestamp": 1775027436, "signature": "…", "eventId": "…", "eventType": "ORDER_STATUS_CHANGED",
 *      "eventVersion": "v3", "data": {"order": {…}, "updatedAt": "2026-04-01T15:10.00Z"}}
 *
 * Its signature is HMAC-SHA256 with the API secret over "{timestamp}\r\nPOST\r\n{path of the address}\r\n\r\n{data as JSON}",
 * so whoever checks it has to know the path Lalamove was given (Lalamove's webhook tutorial, April 2026).
 */
final class WebhookEvent
{
    public const STATUS_CHANGED        = 'ORDER_STATUS_CHANGED';
    public const DRIVER_ASSIGNED       = 'DRIVER_ASSIGNED';
    public const AMOUNT_CHANGED        = 'ORDER_AMOUNT_CHANGED';
    public const REPLACED              = 'ORDER_REPLACED';
    public const WALLET_CHANGED        = 'WALLET_BALANCE_CHANGED';
    public const EDITED                = 'ORDER_EDITED';
    public const POD_CHANGED           = 'POD_STATUS_CHANGED';
    public const POP_CHANGED           = 'POP_STATUS_CHANGED';
    public const DELIVERY_CODE_CHANGED = 'DELIVERY_CODE_STATUS_CHANGED';
    public const CREATED               = 'ORDER_CREATED';

    /** @param array<string, mixed> $data */
    private function __construct(
        public readonly string $type,
        public readonly array $data,
        public readonly ?string $id,
        public readonly ?string $apiKey,
        public readonly string $timestamp,
        public readonly string $signature,
        private readonly string $body,
    ) {
    }

    /** Null for what is no event at all: the empty call Lalamove makes when an address is set, or anything else. */
    public static function read(string $body): ?self
    {
        $all = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($all) || !is_string($all['eventType'] ?? null) || !is_array($all['data'] ?? null)) {
            return null;
        }

        return new self($all['eventType'], $all['data'], isset($all['eventId']) ? (string) $all['eventId'] : null, isset($all['apiKey']) ? (string) $all['apiKey'] : null, (string) ($all['timestamp'] ?? ''), (string) ($all['signature'] ?? ''), $body);
    }

    /**
     * Whether Lalamove made this call for the account with this key and secret, at an address with one of these paths.
     * Lalamove signs `data` as it wrote it, so the piece of the body is tried as it came, then as JSON written again.
     */
    public function isSignedBy(string $key, string $secret, string ...$paths): bool
    {
        if ($this->signature === '' || $this->timestamp === '' || $secret === '' || !hash_equals($key, (string) $this->apiKey)) {
            return false;
        }
        foreach (array_unique(array_filter($paths)) as $path) {
            foreach (array_unique(array_filter([self::piece($this->body, 'data'), self::rewritten($this->body)])) as $data) {
                if (hash_equals(LalamoveClient::sign($secret, $this->timestamp, 'POST', $path, $data), strtolower($this->signature))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** `data` written the way JavaScript's JSON.stringify would: compact, nothing escaped that need not be. */
    private static function rewritten(string $body): ?string
    {
        $data = json_decode($body, false, 512, JSON_BIGINT_AS_STRING)?->data ?? null;
        if ($data === null) {
            return null;
        }
        $before = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        try {
            return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null;
        } finally {
            ini_set('serialize_precision', (string) $before);
        }
    }

    /** The text of one top-level value of a JSON object, exactly as it stands in the body. */
    private static function piece(string $body, string $wanted): ?string
    {
        $length = strlen($body);
        $depth  = 0;
        $key    = null;
        $start  = null;
        for ($at = 0; $at < $length; $at++) {
            $char = $body[$at];
            if ($char === '"') {
                $from = $at;
                for ($at++; $at < $length && $body[$at] !== '"'; $at++) {
                    $at += $body[$at] === '\\' ? 1 : 0;
                }
                if ($depth === 1 && $start === null && $key === null) {
                    $key = json_decode(substr($body, $from, $at - $from + 1));
                }
                continue;
            }
            if ($char === ':' && $depth === 1 && $key === $wanted && $start === null) {
                $start = $at + 1;
                continue;
            }
            if ($char === '{' || $char === '[') {
                $depth++;
            } elseif ($char === '}' || $char === ']') {
                $depth--;
            }
            if (($char === ',' && $depth === 1) || ($char === '}' && $depth === 0)) {
                if ($start !== null) {
                    return trim(substr($body, $start, $at - $start));
                }
                $key = null;
            }
        }

        return null;
    }

    public function orderId(): ?string
    {
        $id = $this->data['order']['orderId'] ?? null;

        return $id === null || $id === '' ? null : (string) $id;
    }

    public function at(): ?string
    {
        return isset($this->data['updatedAt']) ? (string) $this->data['updatedAt'] : null;
    }
}
