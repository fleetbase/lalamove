<?php

namespace Fleetbase\Lalamove\Pallet;

use Fleetbase\Lalamove\Api\LalamoveClient;
use Fleetbase\Lalamove\Api\LalamoveException;
use Fleetbase\Lalamove\Api\Markets;
use Fleetbase\Lalamove\Api\WebhookEvent;
use Fleetbase\Lalamove\Support\Orders;
use Fleetbase\Lalamove\Webhooks\Hub;
use Fleetbase\Pallet\Carriers\Account;
use Fleetbase\Pallet\Carriers\Address;
use Fleetbase\Pallet\Carriers\BaseCarrier;
use Fleetbase\Pallet\Carriers\Booking;
use Fleetbase\Pallet\Carriers\Capability;
use Fleetbase\Pallet\Carriers\CarrierException;
use Fleetbase\Pallet\Carriers\CarrierProfile;
use Fleetbase\Pallet\Carriers\Field;
use Fleetbase\Pallet\Carriers\Parcel;
use Fleetbase\Pallet\Carriers\Rate;
use Fleetbase\Pallet\Carriers\Requirement;
use Fleetbase\Pallet\Carriers\SharedCredentials;
use Fleetbase\Pallet\Carriers\ShipmentRequest;
use Fleetbase\Pallet\Carriers\Tracking;
use Fleetbase\Pallet\Carriers\TrackingEvent;
use Fleetbase\Pallet\Carriers\TrackingStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lalamove for Pallet: a courier. A quotation per vehicle that can take the cartons is a rate, placing the order is
 * the booking, and there is no label: the shipment shows the driver, where the order stands and Lalamove's own
 * tracking page.
 *
 * Stock leaves Pallet on the first `in_transit`, so a driver who accepted and is still on the way to the warehouse
 * (Lalamove's ON_GOING) is `pending`, and only PICKED_UP is `in_transit`.
 */
class LalamoveCarrier extends BaseCarrier
{
    public const KEY = 'lalamove';

    public const STATUSES = [
        'ASSIGNING_DRIVER' => TrackingStatus::PENDING,
        'ON_GOING'         => TrackingStatus::PENDING,
        'PICKED_UP'        => TrackingStatus::IN_TRANSIT,
        'COMPLETED'        => TrackingStatus::DELIVERED,
        'CANCELED'         => TrackingStatus::CANCELLED,
        'REJECTED'         => TrackingStatus::CANCELLED,
        'EXPIRED'          => TrackingStatus::CANCELLED,
    ];

    private const WORDS = [
        'ASSIGNING_DRIVER' => 'Looking for a driver',
        'ON_GOING'         => 'A driver accepted and is on the way to the pickup',
        'PICKED_UP'        => 'The driver has the goods',
        'COMPLETED'        => 'Delivered',
        'CANCELED'         => 'The order was cancelled',
        'REJECTED'         => 'Two drivers in a row gave the order back, so Lalamove ended it',
        'EXPIRED'          => 'No driver took the order',
    ];

    /** Lalamove's error ids, in words for the person at the ship sheet. */
    private const REFUSALS = [
        'ERR_OUT_OF_SERVICE_AREA'     => 'Lalamove does not go to one of the two addresses.',
        'ERR_REVERSE_GEOCODE_FAILURE' => 'Lalamove could not find one of the two addresses on its map. Choose the address from the search again.',
        'ERR_INVALID_PHONE_NUMBER'    => 'Lalamove did not accept one of the phone numbers. Write both with their country code, like +6591234567.',
        'ERR_INVALID_QUOTATION_ID'    => 'This price has run out. Get rates again.',
        'ERR_INSUFFICIENT_CREDIT'     => 'The Lalamove wallet does not hold enough for this order. Top it up with Lalamove, then try again.',
        'ERR_INVALID_SCHEDULE_TIME'   => 'Lalamove cannot come at that time. Choose a time from now up to 30 days ahead.',
        'ERR_INVALID_SERVICE_TYPE'    => 'Lalamove does not have this vehicle in this city.',
        'ERR_INVALID_SPECIAL_REQUEST' => 'Lalamove does not offer one of the extras that were asked for with this vehicle.',
        'ERR_INVALID_MARKET'          => 'These keys do not work for this market. Check the market of the account.',
        'ERR_CANCELLATION_FORBIDDEN'  => 'Lalamove no longer cancels this order from here: a driver accepted it more than five minutes ago. Call Lalamove to cancel it.',
        'ERR_ORDER_NOT_FOUND'         => 'Lalamove does not know this order.',
        'ERR_TOO_MANY_STOPS'          => 'Lalamove takes fewer stops than this in one order.',
    ];

    public function profile(): CarrierProfile
    {
        return new CarrierProfile(
            key: self::KEY,
            name: 'Lalamove',
            kind: CarrierProfile::COURIER,
            // one driver takes every carton of the shipment, so several parcels are one order
            capabilities: [Capability::RATES, Capability::BOOK, Capability::CANCEL, Capability::TRACK, Capability::PROOF, Capability::MULTI_PARCEL],
            fields: [
                Field::text('api_key', 'API key')->required()->placeholder('pk_prod_…')->help('Keys of the test system start with pk_test and sk_test: turn on test mode for those.'),
                Field::secret('api_secret', 'API secret')->required(),
                Field::select('market', 'Market', Markets::options())->required()->default('SG')->help('The country the keys were issued for. Lalamove issues keys per market.'),
                Field::toggle('proof', 'Always ask the driver for proof of delivery'),
            ],
            // what Lalamove calls its vehicles almost everywhere; each city has its own list, which the rates are read from
            services: [
                ['code' => 'MOTORCYCLE', 'name' => 'Motorcycle'], ['code' => 'SEDAN', 'name' => 'Sedan'], ['code' => 'CAR', 'name' => 'Car'], ['code' => 'MPV', 'name' => 'MPV'],
                ['code' => 'VAN', 'name' => 'Van'], ['code' => 'TRUCK175', 'name' => 'Pickup truck'], ['code' => 'TRUCK330', 'name' => 'Truck (10 ft)'], ['code' => 'TRUCK550', 'name' => 'Truck (14 ft)'],
            ],
            countries: Markets::codes(),
            requires: [Requirement::FROM_POINT, Requirement::TO_POINT, Requirement::FROM_PHONE, Requirement::TO_PHONE],
            hasSandbox: true,
            description: 'A driver collects at the warehouse and delivers the same day.',
            help: 'The keys are in Lalamove’s Partner Portal, under Developers. The wallet of the account has to hold credit before orders can be placed.',
            helpUrl: 'https://partnerportal.lalamove.com',
            timeout: 15,
        );
    }

    /* ── Talking to Lalamove ──────────────────────────────────────────── */

    public function client(Account $account): LalamoveClient
    {
        $market = strtoupper((string) $account->credential('market', ''));
        if (!Markets::has($market)) {
            throw CarrierException::credentials('Choose the market this Lalamove account is for.');
        }

        return new LalamoveClient((string) $account->credential('api_key', ''), (string) $account->credential('api_secret', ''), $market, $account->isSandbox, $account->timeout);
    }

    /** Lalamove's failures in the words and kinds Pallet shows. */
    public static function refusal(LalamoveException $failed): CarrierException
    {
        $context = ['status' => $failed->status, 'id' => $failed->id, 'detail' => $failed->detail];
        if ($failed->isCredentials()) {
            return CarrierException::credentials('Lalamove did not accept the API key and secret. Check them, the market, and whether test mode fits the keys.', $context);
        }
        if ($failed->isTemporary()) {
            return CarrierException::unavailable($failed->status === 429 ? 'Lalamove is asked too often right now. Try again in a minute.' : 'Lalamove did not answer. Try again in a moment.', $context, $failed);
        }
        if ($failed->status === 402) {
            return CarrierException::refused(self::REFUSALS['ERR_INSUFFICIENT_CREDIT'], $context);
        }
        if ($failed->status === 403) {
            return CarrierException::refused('Lalamove refused the request for this account. Ask Lalamove whether the account is active for the API.', $context);
        }
        $words = self::REFUSALS[$failed->id] ?? null;
        if (!$words) {
            $said  = trim($failed->id && $failed->getMessage() === $failed->id ? Str::of($failed->id)->after('ERR_')->lower()->replace('_', ' ')->ucfirst() : $failed->getMessage());
            $words = 'Lalamove refused: ' . rtrim($said, '.') . ($failed->detail ? " ({$failed->detail})" : '') . '.';
        }

        return CarrierException::refused($words, $context);
    }

    /** @template T @param callable(): T $call @return T */
    private function ask(callable $call): mixed
    {
        try {
            return $call();
        } catch (LalamoveException $failed) {
            throw self::refusal($failed);
        }
    }

    /* ── The account ──────────────────────────────────────────────────── */

    public function test(Account $account): ?string
    {
        $client = $this->client($account);
        $cities = $this->ask(fn () => $client->cities());
        $names  = array_filter(array_map(fn (array $city) => $city['name'] ?? null, $cities));
        Cache::put(self::citiesKey($client), $cities, now()->addHours(6));

        return 'Lalamove ' . Markets::name($client->market) . ($names ? ' · ' . implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? ' and ' . (count($names) - 3) . ' more' : '') : '') . ($account->isSandbox ? ' · test mode' : '');
    }

    /**
     * Gives Lalamove the address it calls when an order moves: the extension's own (see {@see Hub}), not one of
     * Pallet's, because Lalamove keeps one address per key and other products may use the same key.
     *
     * Lalamove tries the address at once and refuses one it cannot reach (a development machine). That is not a
     * reason to refuse the account: orders are then followed by asking, which Pallet does every ten minutes.
     */
    public function connected(Account $account): void
    {
        $client = $this->client($account);
        try {
            $client->setWebhook(Hub::url($account->id));
        } catch (LalamoveException $failed) {
            if ($failed->isCredentials()) {
                throw self::refusal($failed);
            }

            // connected, but: the keys work and Lalamove will not be telling
            throw CarrierException::notice('Lalamove could not reach this server at ' . Hub::url($account->id) . ', so it will not send updates. Orders are still followed: Pallet asks Lalamove for each one every few minutes.');
        }
    }

    /**
     * The keys of a Lalamove connection the organization already made in Fleet-Ops (an integrated vendor), so they are
     * typed once. Fleet-Ops is optional: without it there is nothing to share.
     */
    public function sharedCredentials(string $companyUuid): array
    {
        $model = '\Fleetbase\FleetOps\Models\IntegratedVendor';
        if (!class_exists($model)) {
            return [];
        }
        try {
            if (!Schema::connection((new $model())->getConnectionName())->hasTable('integrated_vendors')) {
                return [];
            }

            return $model::where('company_uuid', $companyUuid)->where('provider', 'lalamove')->get()
                ->filter(fn ($vendor) => data_get($vendor->credentials, 'api_key') && data_get($vendor->credentials, 'api_secret'))
                ->map(function ($vendor) {
                    $market = strtoupper((string) (data_get($vendor->options, 'market') ?: 'SG'));

                    return new SharedCredentials('fleetops:' . $vendor->public_id, 'Fleet-Ops · Lalamove ' . Markets::name($market) . ((bool) $vendor->sandbox ? ' (test)' : ''), ['api_key' => data_get($vendor->credentials, 'api_key'), 'api_secret' => data_get($vendor->credentials, 'api_secret'), 'market' => $market], (bool) $vendor->sandbox);
                })->values()->all();
        } catch (\Throwable $failed) {
            report($failed);

            return [];
        }
    }

    /* ── Rates ────────────────────────────────────────────────────────── */

    private static function citiesKey(LalamoveClient $client): string
    {
        return 'lalamove:cities:' . $client->market . ':' . ($client->isSandbox ? 'test' : 'live');
    }

    /** The market's cities and their vehicles. They change rarely, so they are kept for six hours. */
    private function cities(LalamoveClient $client): array
    {
        $kept = Cache::get(self::citiesKey($client));
        if (is_array($kept) && $kept) {
            return $kept;
        }
        $cities = $this->ask(fn () => $client->cities());
        Cache::put(self::citiesKey($client), $cities, now()->addHours(6));

        return $cities;
    }

    private static function metres(mixed $size): ?float
    {
        $value = is_array($size) && is_numeric($size['value'] ?? null) ? (float) $size['value'] : null;

        return $value === null ? null : match (strtolower((string) ($size['unit'] ?? 'm'))) {
            'cm'    => $value / 100,
            'mm'    => $value / 1000,
            'ft'    => $value * 0.3048,
            'in'    => $value * 0.0254,
            default => $value,
        };
    }

    /** Whether every carton goes into a vehicle, as far as weights and sizes are known. */
    private static function takes(array $service, ShipmentRequest $request): bool
    {
        $load = is_numeric(data_get($service, 'load.value')) ? (float) data_get($service, 'load.value') * (strtolower((string) data_get($service, 'load.unit', 'kg')) === 'lb' ? 0.4536 : 1) : null;
        if ($load && $request->weight() !== null && $request->weight() > $load) {
            return false;
        }
        $space = array_filter([self::metres(data_get($service, 'dimensions.length')), self::metres(data_get($service, 'dimensions.width')), self::metres(data_get($service, 'dimensions.height'))]);
        if (count($space) < 3) {
            return true;
        }
        rsort($space);
        $volume = 0.0;
        foreach ($request->parcels as $parcel) {
            if (!$parcel instanceof Parcel || !$parcel->hasDimensions()) {
                continue;
            }
            $sides = [$parcel->length / 100, $parcel->width / 100, $parcel->height / 100];
            rsort($sides);
            if ($sides[0] > $space[0] || $sides[1] > $space[1] || $sides[2] > $space[2]) {
                return false;
            }
            $volume += $sides[0] * $sides[1] * $sides[2];
        }

        return $volume <= $space[0] * $space[1] * $space[2];
    }

    /**
     * The vehicles to ask a price for: those of the warehouse's city that can take the cartons, the smallest first,
     * the account's usual one always among them. Five at most, as each is a call to Lalamove.
     *
     * @return array<int, array{key: string, description?: string, specialRequests?: array}>
     */
    private function vehicles(LalamoveClient $client, ShipmentRequest $request): array
    {
        $cities = $this->cities($client);
        $named  = Str::lower((string) $request->from->city);
        $mine   = array_values(array_filter($cities, fn (array $city) => $named !== '' && (str_contains(Str::lower((string) ($city['name'] ?? '')), $named) || str_contains($named, Str::lower((string) ($city['name'] ?? '~'))))));
        // a city Lalamove names differently than the warehouse does: every vehicle of the market is tried, and
        // Lalamove says which it does not have there
        $found = [];
        foreach ((count($mine) === 1 || count($cities) === 1 ? [($mine ?: $cities)[0]] : $cities) as $city) {
            foreach ((array) ($city['services'] ?? []) as $service) {
                if (is_array($service) && !empty($service['key'])) {
                    $found[$service['key']] ??= $service;
                }
            }
        }
        $fits = array_filter($found, fn (array $service) => self::takes($service, $request));
        uasort($fits, fn (array $one, array $other) => (float) data_get($one, 'load.value', 0) <=> (float) data_get($other, 'load.value', 0));
        $usual = $request->service && isset($fits[$request->service]) ? [$request->service => $fits[$request->service]] : [];

        return array_values(array_slice($usual + $fits, 0, 5, true));
    }

    private static function stop(Address $address): array
    {
        return ['lat' => rtrim(rtrim(sprintf('%.8F', $address->lat), '0'), '.'), 'lng' => rtrim(rtrim(sprintf('%.8F', $address->lng), '0'), '.'), 'address' => $address->line()];
    }

    /** When the driver should come, if somebody said: the carrier's own option, else the collection window. */
    private static function scheduleAt(ShipmentRequest $request): ?string
    {
        $asked = $request->options['schedule_at'] ?? null;
        try {
            $at = $asked ? Carbon::parse((string) $asked, $request->from->timezone) : $request->readyFrom;
        } catch (\Throwable) {
            throw CarrierException::refused('The pickup time is not a time Lalamove understands.');
        }

        // a time that is (nearly) now is an order for now, which Lalamove takes without a time
        return $at && $at->gt(now()->addMinutes(15)) ? $at->copy()->utc()->format('Y-m-d\TH:i:s.00\Z') : null;
    }

    public function rates(Account $account, ShipmentRequest $request): array
    {
        $client = $this->client($account);
        if ($request->from->country && strtoupper($request->from->country) !== $client->market) {
            throw CarrierException::refused('This account is for Lalamove ' . Markets::name($client->market) . ', and the pickup is in ' . strtoupper($request->from->country) . '.');
        }
        if ($request->isInternational()) {
            throw CarrierException::refused('Lalamove delivers within one country.');
        }
        $this->phones($request, $client->market);
        $vehicles = $this->vehicles($client, $request);
        if (!$vehicles) {
            throw CarrierException::refused('Lalamove has no vehicle here that takes these cartons' . ($request->weight() ? ' (' . rtrim(rtrim(number_format($request->weight(), 2, '.', ''), '0'), '.') . ' kg)' : '') . '.');
        }
        $stops    = [self::stop($request->from), self::stop($request->to)];
        $schedule = self::scheduleAt($request);
        $wanted   = array_values(array_filter(array_map('strval', (array) ($request->options['special_requests'] ?? []))));
        $rates    = [];
        $refused  = null;
        foreach ($vehicles as $vehicle) {
            $offered = array_filter(array_map(fn ($one) => is_array($one) ? ($one['name'] ?? null) : null, (array) ($vehicle['specialRequests'] ?? [])));
            $extras  = array_values(array_intersect($wanted, $offered));
            try {
                $quote = $client->quotation($vehicle['key'], $stops, ['scheduleAt' => $schedule, 'specialRequests' => $extras]);
            } catch (LalamoveException $failed) {
                // the address, the phone or the time is wrong for every vehicle; a vehicle the city lacks is only skipped
                if ($failed->isCredentials() || $failed->isTemporary() || !$failed->is('ERR_INVALID_SERVICE_TYPE', 'ERR_INVALID_SPECIAL_REQUEST')) {
                    throw self::refusal($failed);
                }
                $refused = $failed;
                continue;
            }
            $currency = (string) data_get($quote, 'priceBreakdown.currency', '');
            $total    = data_get($quote, 'priceBreakdown.total');
            if (empty($quote['quotationId']) || $currency === '' || !is_numeric($total)) {
                continue;
            }
            $metres = is_numeric(data_get($quote, 'distance.value')) ? (float) data_get($quote, 'distance.value') * (data_get($quote, 'distance.unit') === 'mi' ? 1609.34 : 1) : null;
            $rates[] = new Rate(
                service: (string) $vehicle['key'],
                serviceName: (string) ($vehicle['description'] ?? '') ?: $this->profile()->serviceName($vehicle['key']) ?? Str::of($vehicle['key'])->lower()->replace('_', ' ')->ucfirst()->toString(),
                amount: $this->minor($total, $currency),
                currency: $currency,
                id: (string) $quote['quotationId'],
                expiresAt: empty($quote['expiresAt']) ? now()->addMinutes(5) : Carbon::parse($quote['expiresAt']),
                note: implode(' · ', array_filter([$metres ? rtrim(rtrim(number_format($metres / 1000, 1, '.', ''), '0'), '.') . ' km' : null, $schedule ? 'Scheduled' : null, $extras ? implode(', ', $extras) : null])) ?: null,
                meta: ['stops' => array_values(array_filter(array_map(fn ($stop) => is_array($stop) ? ($stop['stopId'] ?? null) : null, (array) ($quote['stops'] ?? [])))), 'schedule_at' => $schedule, 'special_requests' => $extras],
            );
        }
        if (!$rates && $refused) {
            throw self::refusal($refused);
        }

        return $rates;
    }

    /* ── Booking ──────────────────────────────────────────────────────── */

    /**
     * Both phone numbers as Lalamove wants them, or a refusal that says which one is wrong.
     *
     * @return array{0: string, 1: string} the pickup's, the drop-off's
     */
    private function phones(ShipmentRequest $request, string $market): array
    {
        $from = Markets::phone($request->from->phone, $market);
        $to   = Markets::phone($request->to->phone, $market);
        if (!$from || !$to) {
            $whose = $request->isReturn ? [!$from ? 'the customer’s' : null, !$to ? 'the warehouse’s' : null] : [!$from ? 'the warehouse’s' : null, !$to ? 'the customer’s' : null];

            throw CarrierException::refused('Lalamove needs ' . implode(' and ', array_filter($whose)) . ' phone number with its country code, like +' . (Markets::ALL[$market]['dial'] ?? '65') . '…: the driver calls it.');
        }

        return [$from, $to];
    }

    private static function money(array $order, self $carrier): array
    {
        $currency = (string) data_get($order, 'priceBreakdown.currency', '');
        $total    = data_get($order, 'priceBreakdown.total');

        return $currency !== '' && is_numeric($total) ? [$carrier->minor($total, $currency), $currency] : [null, null];
    }

    private function booking(array $order, ?Rate $rate, bool $hasProof): Booking
    {
        [$amount, $currency] = self::money($order, $this);
        $status = (string) ($order['status'] ?? 'ASSIGNING_DRIVER');

        return new Booking(
            reference: (string) $order['orderId'],
            trackingUrl: ($order['shareLink'] ?? null) ?: null,
            amount: $amount,
            currency: $currency,
            service: $rate?->service ?? (($order['serviceType'] ?? null) ?: null),
            status: self::STATUSES[$status] ?? TrackingStatus::PENDING,
            meta: ['quotation_id' => $order['quotationId'] ?? $rate?->id, 'proof' => $hasProof, 'scheduled_at' => $rate?->meta['schedule_at'] ?? (($order['scheduleAt'] ?? null) ?: null)],
        );
    }

    /**
     * The order a reference became, when Lalamove answered and Pallet never heard of it. Lalamove cannot be asked by
     * a sender's reference: a try it never answered stays unknown, and `book()` says so.
     */
    public function find(Account $account, string $reference): ?Booking
    {
        $known = Orders::find($account->companyUuid, $reference);
        if (!$known || !$known->order_id) {
            return null;
        }
        $client = $this->client($account);

        return $this->booking($this->ask(fn () => $client->getOrder((string) $known->order_id)), null, (bool) $account->credential('proof', false));
    }

    public function book(Account $account, ShipmentRequest $request, Rate $rate): Booking
    {
        $client   = $this->client($account);
        $hasProof = $request->proof !== null || (bool) $account->credential('proof', false);
        // the same reference never becomes a second order
        $known = Orders::find($account->companyUuid, $request->reference);
        if ($known && $known->order_id) {
            return $this->booking($this->ask(fn () => $client->getOrder((string) $known->order_id)), $rate, $hasProof);
        }
        if ($known) {
            throw CarrierException::refused("An earlier try to place this order got no answer from Lalamove, so there may be an order already. Look for {$request->number} in Lalamove’s Partner Portal and cancel it there if it exists; then cancel this shipment and ship the order again.");
        }
        $stops = array_values((array) ($rate->meta['stops'] ?? []));
        if (!$rate->id || count($stops) < 2) {
            throw CarrierException::refused('This price cannot be booked any more. Get rates again.');
        }
        [$from, $to] = $this->phones($request, $client->market);
        $cartons     = array_map(fn (Parcel $parcel) => $parcel->reference, $request->parcels);
        $remarks     = implode("\r\n", array_filter([
            "Order {$request->number}: " . count($cartons) . (count($cartons) === 1 ? ' carton' : ' cartons') . ' (' . implode(', ', $cartons) . ')',
            $request->to->company && $request->to->company !== $request->to->name ? $request->to->company : null,
            $request->note,
        ]));
        Orders::placing($account->companyUuid, $request->reference, (string) $rate->id, $client->market, $account->isSandbox);
        try {
            $order = $client->order(
                (string) $rate->id,
                ['stopId' => (string) $stops[0], 'name' => Str::limit((string) ($request->from->company ?: $request->from->name ?: 'Warehouse'), 60, ''), 'phone' => $from],
                [['stopId' => (string) $stops[1], 'name' => Str::limit((string) ($request->to->name ?: $request->to->company ?: 'Customer'), 60, ''), 'phone' => $to, 'remarks' => Str::limit($remarks, 1500, '')]],
                $hasProof,
                ['reference' => $request->reference, 'number' => $request->number, 'platform' => 'fleetbase', 'product' => 'pallet'],
            );
        } catch (LalamoveException $failed) {
            if ($failed->isTemporary()) {
                // nobody knows whether Lalamove took it: saying "booked" or trying again blindly could both be wrong
                Orders::mark($account->companyUuid, $request->reference, Orders::UNKNOWN);

                throw CarrierException::unavailable("Lalamove did not answer, so it is not known whether the order was placed. Look for {$request->number} in Lalamove’s Partner Portal before shipping again.", ['status' => $failed->status], $failed);
            }
            Orders::forget($account->companyUuid, $request->reference);

            throw self::refusal($failed);
        }
        if (empty($order['orderId'])) {
            Orders::mark($account->companyUuid, $request->reference, Orders::UNKNOWN);

            throw CarrierException::unavailable("Lalamove answered without an order number. Look for {$request->number} in Lalamove’s Partner Portal before shipping again.");
        }
        Orders::mark($account->companyUuid, $request->reference, Orders::PLACED, (string) $order['orderId']);

        return $this->booking($order, $rate, $hasProof);
    }

    public function cancel(Account $account, Booking $booking): void
    {
        $client = $this->client($account);
        try {
            $client->cancelOrder($booking->reference);
        } catch (LalamoveException $failed) {
            if (!$failed->isCredentials() && !$failed->isTemporary()) {
                // an order that is over already needs no cancelling
                $status = rescue(fn () => $client->getOrder($booking->reference)['status'] ?? null, null, false);
                if (in_array($status, ['CANCELED', 'REJECTED', 'EXPIRED'], true)) {
                    return;
                }
                if ($status === 'COMPLETED') {
                    throw CarrierException::refused('Lalamove has delivered this order already.');
                }
                if ($status === 'PICKED_UP') {
                    throw CarrierException::refused('The driver has the goods already, so Lalamove does not cancel the order from here. Call Lalamove.');
                }
            }

            throw self::refusal($failed);
        }
    }

    /* ── Tracking ─────────────────────────────────────────────────────── */

    private static function when(?string $at, ?string $seconds = null): Carbon
    {
        try {
            return $at ? Carbon::parse($at) : ($seconds && ctype_digit($seconds) ? Carbon::createFromTimestamp((int) $seconds) : now());
        } catch (\Throwable) {
            return $seconds && ctype_digit($seconds) ? Carbon::createFromTimestamp((int) $seconds) : now();
        }
    }

    /** What the last drop-off's proof of delivery says: [what Pallet keeps, whether the delivery failed]. */
    private static function proof(array $order): array
    {
        $stops = array_values(array_filter((array) ($order['stops'] ?? []), 'is_array'));
        $pod   = (array) (($stops ? end($stops) : [])['POD'] ?? []);
        $state = strtoupper((string) ($pod['status'] ?? ''));
        if (!in_array($state, ['DELIVERED', 'SIGNED'], true)) {
            return [null, $state === 'FAILED'];
        }

        return [array_filter(['photo_url' => $state === 'DELIVERED' ? ($pod['image'] ?? null) : null, 'signature_url' => $state === 'SIGNED' ? ($pod['image'] ?? null) : null, 'note' => empty($pod['deliveredAt']) ? null : 'Handed over at ' . self::when($pod['deliveredAt'])->toIso8601String()]) ?: null, false];
    }

    private static function driver(?array $driver): ?array
    {
        if (!$driver || !array_filter([$driver['name'] ?? null, $driver['phone'] ?? null, $driver['plateNumber'] ?? null])) {
            return null;
        }
        return ['name' => ($driver['name'] ?? null) ?: null, 'phone' => ($driver['phone'] ?? null) ?: null, 'vehicle' => null, 'plate' => ($driver['plateNumber'] ?? null) ?: null, 'photo_url' => ($driver['photo'] ?? null) ?: null];
    }

    /**
     * Where an order stands, from the order as Lalamove describes it (its API's answer, or the whole order in a
     * webhook). Lalamove keeps no history, so the one event is what it is now; its id is the same every time it is
     * seen, which keeps it from being counted twice.
     */
    public function tracking(array $order, ?array $driver = null, ?Carbon $at = null, ?string $reference = null, ?string $newReference = null): Tracking
    {
        $state           = (string) ($order['status'] ?? 'ASSIGNING_DRIVER');
        $status          = self::STATUSES[$state] ?? TrackingStatus::PENDING;
        [$proof, $failed] = self::proof($order);
        $orderId         = (string) ($order['orderId'] ?? $reference ?? '');
        $events          = [new TrackingEvent($status, self::WORDS[$state] ?? Str::of($state)->lower()->replace('_', ' ')->ucfirst()->toString(), $at ?? now(), $state, null, null, "{$orderId}:{$state}:" . ($order['driverId'] ?? ''))];
        if ($failed && !TrackingStatus::isFinal($status)) {
            // the driver could not hand the goods over: somebody has to look
            $status   = TrackingStatus::EXCEPTION;
            $events[] = new TrackingEvent($status, 'The driver could not deliver', $at ?? now(), 'POD_FAILED', null, null, "{$orderId}:POD_FAILED");
        }
        [$amount, $currency] = self::money($order, $this);

        return new Tracking(
            status: $status,
            events: $events,
            driver: self::driver($driver),
            proof: $proof,
            trackingUrl: ($order['shareLink'] ?? null) ?: null,
            reference: $reference ?? $orderId,
            amount: $amount,
            currency: $currency,
            newReference: $newReference,
        );
    }

    public function track(Account $account, Booking $booking): Tracking
    {
        $client = $this->client($account);
        $order  = $this->ask(fn () => $client->getOrder($booking->reference));
        $new    = null;
        if (in_array($order['status'] ?? null, ['CANCELED', 'REJECTED', 'EXPIRED'], true)) {
            // Lalamove cancels an order and makes another in its place when it has to change one a driver accepted
            if ($new = Orders::replacementOf($account->companyUuid, $booking->reference)) {
                $order = $this->ask(fn () => $client->getOrder($new));
            }
        }
        $driver = null;
        if (!empty($order['driverId']) && in_array($order['status'] ?? null, ['ON_GOING', 'PICKED_UP'], true)) {
            // Lalamove only says who the driver is close to the pickup; not knowing yet is no failure
            $driver = rescue(fn () => $client->driver((string) $order['orderId'], (string) $order['driverId']), null, false);
        }

        return $this->tracking($order, is_array($driver) ? $driver : null, null, $booking->reference, $new);
    }

    /**
     * What a call of Lalamove means for the booking it is about, or null when it changes nothing in Pallet (the
     * wallet, an order that is not waited for). The signature was checked before this is called.
     */
    public function fromEvent(WebhookEvent $event, string $companyUuid): ?Tracking
    {
        $order = (array) ($event->data['order'] ?? []);
        $at    = self::when($event->at(), $event->timestamp);
        if ($event->type === WebhookEvent::REPLACED) {
            $old = (string) ($event->data['prevOrderId'] ?? '');
            $new = (string) ($order['orderId'] ?? '');
            if ($old === '' || $new === '') {
                return null;
            }
            Orders::replaced($companyUuid, $old, $new);

            return new Tracking(TrackingStatus::PENDING, [new TrackingEvent(TrackingStatus::PENDING, "Lalamove replaced the order by {$new}", $at, 'ORDER_REPLACED', null, null, $event->id ?? "{$old}:REPLACED:{$new}")], reference: $old, newReference: $new);
        }
        $orderId = $event->orderId();
        if ($orderId === null || $event->type === WebhookEvent::WALLET_CHANGED) {
            return null;
        }
        $state = (string) ($order['status'] ?? '');
        switch ($event->type) {
            case WebhookEvent::DRIVER_ASSIGNED:
                $driver = (array) ($event->data['driver'] ?? []);

                return new Tracking(TrackingStatus::PENDING, [new TrackingEvent(TrackingStatus::PENDING, trim('Driver ' . ($driver['name'] ?? '') . ' is on the way to the pickup'), $at, 'DRIVER_ASSIGNED', null, null, "{$orderId}:DRIVER:" . ($driver['driverId'] ?? ''))], driver: self::driver($driver), reference: $orderId);
            case WebhookEvent::AMOUNT_CHANGED:
                $currency = (string) data_get($order, 'price.currency', '');
                $total    = data_get($order, 'price.totalPrice');
                if (!isset(self::STATUSES[$state]) || $currency === '' || !is_numeric($total)) {
                    return null;
                }

                return new Tracking(self::STATUSES[$state], reference: $orderId, amount: $this->minor($total, $currency), currency: $currency);
            case WebhookEvent::STATUS_CHANGED:
                if (!isset(self::STATUSES[$state])) {
                    return null;
                }
                // a cancel by Lalamove itself may be the first half of a replacement: Pallet brings the booking back
                // when ORDER_REPLACED follows, so it is passed on as it is
                $reason = trim((string) ($order['cancelReason'] ?? ''));
                $words  = self::WORDS[$state] . ($state === 'CANCELED' && $reason !== '' && strtolower($reason) !== 'other' ? ": {$reason}" : '');

                return new Tracking(self::STATUSES[$state], [new TrackingEvent(self::STATUSES[$state], $words, $at, $state, null, null, "{$orderId}:{$state}:" . ($order['driverId'] ?? ''))], trackingUrl: ($order['shareLink'] ?? null) ?: null, reference: $orderId);
            default:
                // proof of delivery or pickup, a delivery code, an edit, a new order: the whole order comes with it
                return isset(self::STATUSES[$state]) ? $this->tracking($order, null, $at, $orderId) : null;
        }
    }

    public function trackingUrl(string $trackingNumber, ?Account $account = null): ?string
    {
        // Lalamove's tracking page is the order's own share link, which the booking brings
        return null;
    }
}
