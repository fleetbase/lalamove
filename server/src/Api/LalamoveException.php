<?php

namespace Fleetbase\Lalamove\Api;

/**
 * Lalamove said no, or could not be reached. `id` is Lalamove's own error id (`ERR_OUT_OF_SERVICE_AREA`) when it gave
 * one, `status` the HTTP status (0: no answer at all). Each product's adapter turns this into its own kind of failure.
 */
class LalamoveException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly ?string $id = null, public readonly ?string $detail = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $status, $previous);
    }

    /** Nobody answered, Lalamove is down, or it is asked too often: trying again later may work. */
    public function isTemporary(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }

    public function isCredentials(): bool
    {
        return $this->status === 401;
    }

    public function is(string ...$ids): bool
    {
        return in_array($this->id, $ids, true);
    }
}
