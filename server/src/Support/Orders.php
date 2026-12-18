<?php

namespace Fleetbase\Lalamove\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The extension's own memory of the orders it placed (`lalamove_orders`), for the two things Lalamove's API cannot be
 * asked: "did this reference become an order already?" and "which order replaced this one?".
 *
 * Without the table (the migration has not run) everything answers "nothing known", and orders are still placed.
 */
class Orders
{
    public const PLACING = 'placing';
    public const PLACED  = 'placed';
    public const UNKNOWN = 'unknown';

    /** How long after Lalamove cancelled an order itself a replacement is still waited for. */
    public const REPLACEMENT_SECONDS = 120;

    private static ?bool $isReady = null;

    public static function ready(): bool
    {
        return self::$isReady ??= rescue(fn () => Schema::hasTable('lalamove_orders'), false, false);
    }

    public static function flush(): void
    {
        self::$isReady = null;
    }

    private static function table(): Builder
    {
        return DB::table('lalamove_orders');
    }

    public static function find(string $companyUuid, string $reference, string $product = 'pallet'): ?object
    {
        return self::ready() ? self::table()->where(['company_uuid' => $companyUuid, 'product' => $product, 'reference' => $reference])->first() : null;
    }

    /** Written before Lalamove is asked, so an answer that never comes leaves a trace. */
    public static function placing(string $companyUuid, string $reference, string $quotationId, string $market, bool $isSandbox, string $product = 'pallet'): void
    {
        if (!self::ready()) {
            return;
        }
        self::table()->updateOrInsert(
            ['company_uuid' => $companyUuid, 'product' => $product, 'reference' => $reference],
            ['quotation_id' => $quotationId, 'market' => $market, 'is_sandbox' => $isSandbox, 'state' => self::PLACING, 'order_id' => null, 'updated_at' => now(), 'created_at' => now()],
        );
    }

    public static function mark(string $companyUuid, string $reference, string $state, ?string $orderId = null, string $product = 'pallet'): void
    {
        if (self::ready()) {
            self::table()->where(['company_uuid' => $companyUuid, 'product' => $product, 'reference' => $reference])->update(array_filter(['state' => $state, 'order_id' => $orderId, 'updated_at' => now()]));
        }
    }

    /** Lalamove refused cleanly: there is no order, and the reference can be tried again. */
    public static function forget(string $companyUuid, string $reference, string $product = 'pallet'): void
    {
        if (self::ready()) {
            self::table()->where(['company_uuid' => $companyUuid, 'product' => $product, 'reference' => $reference])->delete();
        }
    }

    public static function ofOrder(string $companyUuid, string $orderId): ?object
    {
        return self::ready() ? self::table()->where(['company_uuid' => $companyUuid, 'order_id' => $orderId])->orderByDesc('id')->first() : null;
    }

    /** Lalamove cancelled the order itself: a replacement may be on its way. */
    public static function cancelledByLalamove(string $companyUuid, string $orderId): void
    {
        if (self::ready()) {
            self::table()->where(['company_uuid' => $companyUuid, 'order_id' => $orderId])->whereNull('cancelled_at')->update(['cancelled_at' => now(), 'updated_at' => now()]);
        }
    }

    /** The order goes on under another id. */
    public static function replaced(string $companyUuid, string $orderId, string $by): void
    {
        if (!self::ready() || !($row = self::ofOrder($companyUuid, $orderId)) || $row->replaced_by === $by) {
            return;
        }
        self::table()->where('id', $row->id)->update(['replaced_by' => $by, 'updated_at' => now()]);
        // the new order is remembered too, so it can be replaced in its turn
        self::table()->updateOrInsert(
            ['company_uuid' => $companyUuid, 'product' => $row->product, 'reference' => explode('#', (string) $row->reference)[0] . '#' . $by],
            ['order_id' => $by, 'market' => $row->market, 'is_sandbox' => $row->is_sandbox, 'state' => self::PLACED, 'updated_at' => now(), 'created_at' => now()],
        );
    }

    /** The id an order goes on under, following every replacement; null when it was never replaced. */
    public static function replacementOf(string $companyUuid, string $orderId): ?string
    {
        $now = null;
        for ($step = 0, $at = $orderId; $step < 10 && ($row = self::ofOrder($companyUuid, $at)) && $row->replaced_by; $step++) {
            $now = $at = (string) $row->replaced_by;
        }

        return $now;
    }

    /** Lalamove cancelled it a moment ago and has not said yet whether another order takes its place. */
    public static function awaitsReplacement(string $companyUuid, string $orderId): bool
    {
        $row = self::ofOrder($companyUuid, $orderId);

        return $row && !$row->replaced_by && $row->cancelled_at && Carbon::parse($row->cancelled_at)->diffInSeconds(now(), true) < self::REPLACEMENT_SECONDS;
    }

    /**
     * Whether an event is older than one already taken for the order. Lalamove's calls can come out of order, and a
     * late "driver accepted" must not undo "picked up". The newest time is kept.
     */
    public static function isStale(string $companyUuid, string $orderId, ?Carbon $at): bool
    {
        if (!$at || !($row = self::ofOrder($companyUuid, $orderId))) {
            return false;
        }
        if ($row->event_at && Carbon::parse($row->event_at)->gt($at)) {
            return true;
        }
        self::table()->where('id', $row->id)->update(['event_at' => $at->copy()->utc()->toDateTimeString()]);

        return false;
    }
}
