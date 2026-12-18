<?php

use Fleetbase\Lalamove\Api\LalamoveClient;
use Fleetbase\Lalamove\Api\LalamoveException;
use Fleetbase\Lalamove\Api\Markets;
use Fleetbase\Lalamove\Api\WebhookEvent;
use Fleetbase\Lalamove\Pallet\Bridge;
use Fleetbase\Lalamove\Pallet\LalamoveCarrier;
use Fleetbase\Lalamove\Support\Orders;
use Fleetbase\Lalamove\Tests\Fakes\FakeLalamove;
use Fleetbase\Lalamove\Webhooks\Hub;
use Fleetbase\Pallet\Carriers\Account;
use Fleetbase\Pallet\Carriers\Address;
use Fleetbase\Pallet\Carriers\Booking;
use Fleetbase\Pallet\Carriers\CarrierException;
use Fleetbase\Pallet\Carriers\Carriers;
use Fleetbase\Pallet\Carriers\Parcel;
use Fleetbase\Pallet\Carriers\Rate;
use Fleetbase\Pallet\Carriers\ShipmentRequest;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CarrierEvent;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Package;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\CarrierAccounts;
use Fleetbase\Pallet\Support\CarrierShipping;
use Fleetbase\Pallet\Support\CarrierTracking;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\Packing;
use Fleetbase\Pallet\Support\Picking;
use Fleetbase\Pallet\Support\Shipping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/Fakes/FakeLalamove.php';

/*
 * The Lalamove carrier inside Pallet, end to end: Pallet's own ship sheet, booking, tracking and void run against a
 * fake of Lalamove's API (see Fakes/FakeLalamove.php). Nothing is sent anywhere.
 */
beforeEach(function () {
    Mail::fake();
    Notification::fake();
    peopleTables();
    config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32)), 'lalamove.api.routing.prefix' => 'lalamove']);
    Cache::flush();
    Carriers::forget();
    Extensions::forget();
    CarrierAccounts::flush();
    Hub::forget();
    Orders::flush();
    Schema::dropIfExists('lalamove_orders');
    $server = dirname((new ReflectionClass(LalamoveCarrier::class))->getFileName(), 3);
    (require $server . '/migrations/2026_12_18_000001_create_lalamove_orders_table.php')->up();
    if (!Schema::hasColumn('places', 'phone')) {
        Schema::table('places', fn ($table) => $table->string('phone')->nullable());
    }
    Bridge::register();
    if (!collect(app('router')->getRoutes())->contains(fn ($route) => str_contains($route->uri(), 'lalamove/webhooks'))) {
        require $server . '/src/routes.php';
    }
    $this->api     = (new FakeLalamove())->install();
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    // a warehouse on the map with a phone number: MySQL's point as it is stored (no SRID, little endian, x = longitude)
    $place = (string) Str::uuid();
    DB::table('places')->insert(['uuid' => $place, 'company_uuid' => $this->company, 'name' => 'Ship DC', 'street1' => '1 Dock Road', 'city' => 'Singapore', 'postal_code' => '608838', 'country' => 'SG', 'phone' => '6561234567',
        'location' => pack('V', 0) . pack('cVdd', 1, 1, 103.7431, 1.3329), 'created_at' => now()]);
    $this->place     = $place;
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Ship DC', 'code' => 'C' . Str::random(6), 'status' => 'active']);
    DB::table('pallet_warehouses')->where('uuid', $this->warehouse->uuid)->update(['place_uuid' => $place]);
    $this->warehouse->refresh();
    $this->packed = function (array $shipTo = [], int $units = 5) {
        $product = Product::create(['company_uuid' => $this->company, 'name' => 'Part ' . Str::random(4), 'sku' => 'LA-' . Str::random(8), 'weight' => 2, 'weight_unit' => 'kg', 'unit_cost' => 300]);
        $bin     = BinLocation::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'bin_number' => 'B-' . Str::random(4), 'barcode' => 'BIN-' . Str::random(6)]);
        $row     = Inventory::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'bin_location_uuid' => $bin->uuid, 'quantity' => 8, 'reserved_quantity' => 0, 'available_quantity' => 8, 'status' => 'active', 'unit_cost' => 300]);
        $order   = SalesOrder::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'currency' => 'SGD', 'status' => 'confirmed', 'allow_partial' => true, 'order_number' => 'SO-' . Str::upper(Str::random(8)),
            'ship_to'      => $shipTo + ['name' => 'Ada Tan', 'line' => '10 Bayfront Avenue', 'city' => 'Singapore', 'postcode' => '018956', 'country' => 'SG', 'lat' => 1.2834, 'lng' => 103.8607, 'phone' => '9123 4567']]);
        SalesOrderItem::create(['company_uuid' => $this->company, 'sales_order_uuid' => $order->uuid, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => $units, 'quantity_fulfilled' => 0, 'unit_price' => 1000, 'status' => 'pending']);
        $list = PickList::where('uuid', Picking::make([$order->uuid])['lists'][0]['uuid'])->first();
        Picking::start($list);
        foreach ($list->fresh()->items as $item) {
            $item->update(['located_at' => now(), 'scanned_at' => now()]);
            Picking::pick($list->fresh(), $item->uuid, (int) $item->quantity_requested);
        }
        Picking::complete($list->fresh());
        Packing::start($order->fresh());
        $show = Packing::show($order->fresh());
        foreach ($show['lines'] as $line) {
            Packing::set($order, $show['cartons'][0]['uuid'], $line['key'], $line['picked']);
        }
        $carton = Packing::show($order->fresh())['cartons'][0];
        Packing::edit($order, $carton['uuid'], ['weight' => $carton['expected'], 'status' => 'closed']);
        Packing::finish($order);

        return [$order->fresh(), $row, $product];
    };
    $this->connect = fn (array $more = [], array $values = []) => CarrierAccounts::save($more + ['carrier' => 'lalamove', 'is_sandbox' => true, 'values' => $values + ['api_key' => 'pk_test_abc', 'api_secret' => 'sk_test_secret', 'market' => 'SG']]);
    $this->rates   = fn (SalesOrder $order, array $data = []) => CarrierShipping::rates($order, Shipping::ready($order), $data);
    $this->ship    = function (SalesOrder $order, string $service = 'CAR') {
        $rate = collect(($this->rates)($order)['rates'])->firstWhere('service', $service);

        return Shipping::ship($order, ['method' => 'carrier', 'rate' => $rate['id']]);
    };
    // Lalamove calling the extension's own address, through the application's router
    $this->hook = function (string $accountId, string $type, array $data, array $with = []) {
        $path = $with['path'] ?? Hub::path($accountId);
        $body = $with['body'] ?? $this->api->event($type, $data, $with['signed_path'] ?? $path, $with['secret'] ?? null, $with['key'] ?? null, $with['at'] ?? null);

        return $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
    };
    // a driver's own view of things, for calls that do not go through a shipment
    $this->account = fn (array $credentials = [], bool $isSandbox = true) => new Account('carrier_account_x', 'lalamove', $this->company, 'Lalamove', $credentials + ['api_key' => 'pk_test_abc', 'api_secret' => 'sk_test_secret', 'market' => 'SG'], $isSandbox);
    $this->request = fn (array $more = []) => new ShipmentRequest(...$more + [
        'reference' => (string) Str::uuid(), 'number' => 'SHP-1',
        'from'      => Address::fromArray(['name' => 'Ship DC', 'line1' => '1 Dock Road', 'city' => 'Singapore', 'country' => 'SG', 'phone' => '+6561234567', 'lat' => 1.3329, 'lng' => 103.7431, 'timezone' => 'Asia/Singapore']),
        'to'        => Address::fromArray(['name' => 'Ada Tan', 'line1' => '10 Bayfront Avenue', 'city' => 'Singapore', 'country' => 'SG', 'phone' => '+6591234567', 'lat' => 1.2834, 'lng' => 103.8607]),
        'parcels'   => [new Parcel('CTN-1', 6.0)], 'currency' => 'SGD',
    ]);
});

afterEach(function () {
    Carriers::forget();
    Hub::forget();
});

/* ── The carrier and its account ─────────────────────────────────────── */

test('lalamove: it is a courier Pallet can ask for rates, book, cancel and follow, with no label', function () {
    $profile = Carriers::get('lalamove')->profile();
    $page    = CarrierAccounts::page()['carriers'][0];
    expect($profile->isCourier())->toBeTrue()->and($profile->name)->toBe('Lalamove')
        ->and(array_map(fn (string $can) => $profile->can($can), ['rates', 'book', 'cancel', 'track', 'proof_of_delivery', 'multi_parcel']))->toBe(array_fill(0, 6, true))
        ->and(array_map(fn (string $can) => $profile->can($can), ['labels', 'webhooks', 'pickup', 'returns', 'customs', 'address_validation']))->toBe(array_fill(0, 6, false))
        ->and($profile->serves('SG'))->toBeTrue()->and($profile->serves('th'))->toBeTrue()->and($profile->serves('DE'))->toBeFalse()->and(Markets::codes())->toHaveCount(13)
        ->and($page)->key->toBe('lalamove')->kind->toBe('courier')->has_sandbox->toBeTrue()
        ->and(array_column($page['fields'], 'type', 'key'))->toBe(['api_key' => 'text', 'api_secret' => 'secret', 'market' => 'select', 'proof' => 'toggle'])
        ->and(array_column($profile->services, 'code'))->toContain('MOTORCYCLE', 'VAN');
});

test('lalamove: connecting an account checks the keys with Lalamove and says which market and cities they are for', function () {
    $account = ($this->connect)();
    $shape   = CarrierAccounts::shape($account);
    expect($account->status)->toBe('connected')->and($account->status_message)->toBe('Lalamove Singapore · Singapore · test mode')
        ->and(json_encode($shape))->not->toContain('sk_test_secret')->and(DB::table('pallet_carrier_accounts')->where('uuid', $account->uuid)->value('credentials'))->not->toContain('sk_test_secret')
        ->and($this->api->called('GET /v3/cities'))->toHaveCount(1)->and($this->api->calls[0][3])->toBe('rest.sandbox.lalamove.com');

    // Lalamove is told to call the extension's own address for this account, not Pallet's
    $hook = $this->api->called('PATCH /v3/webhook');
    expect($hook)->toHaveCount(1)->and($hook[0][2]['url'])->toEndWith("/lalamove/webhooks/{$account->public_id}")->and(Hub::path($account->public_id))->toBe("/lalamove/webhooks/{$account->public_id}");

    // a wrong secret fails the signature, and the account says so in words; nothing is registered
    $wrong = CarrierAccounts::save(['values' => ['api_secret' => 'sk_test_other']], $account->public_id);
    expect($wrong->status)->toBe('failed')->and($wrong->status_message)->toContain('did not accept the API key and secret')->and($this->api->called('PATCH /v3/webhook'))->toHaveCount(1);
    // keys of another market
    $market = CarrierAccounts::save(['values' => ['api_secret' => 'sk_test_secret', 'market' => 'TH']], $account->public_id);
    expect($market->status)->toBe('failed')->and($market->status_message)->toContain('do not work for this market')
        ->and(fn () => ($this->connect)(['name' => 'Other'], ['market' => 'DE']))->toThrow(RuntimeException::class, 'Market');
});

test('lalamove: live keys go to the live system, and an address Lalamove cannot reach does not refuse the account', function () {
    // a development machine: Lalamove tries the address at once and refuses it
    $this->api->fails['PATCH /v3/webhook'] = FakeLalamove::error(422, 'ERR_INVALID_FIELD', 'Invalid field', 'url');
    $account = ($this->connect)(['is_sandbox' => false]);
    expect($account->status)->toBe('connected')->and($account->status_message)->toBe('Lalamove Singapore · Singapore')
        // and the account says that Lalamove will be asked instead of telling
        ->and(data_get($account->fresh()->meta, 'note'))->toContain('could not reach this server')->toContain('/lalamove/webhooks/' . $account->public_id)
        ->and(array_unique(array_column($this->api->calls, 3)))->toBe(['rest.lalamove.com']);
});

test('lalamove: every call is signed the way Lalamove documents it', function () {
    // HMAC-SHA256 over "<ms>\r\n<METHOD>\r\n<path>\r\n\r\n<body>", in lower-case hex
    expect(LalamoveClient::sign('secret', '1545880607433', 'post', '/v3/quotations', '{"data":{}}'))
        ->toBe(hash_hmac('sha256', "1545880607433\r\nPOST\r\n/v3/quotations\r\n\r\n{\"data\":{}}", 'secret'))
        ->and(LalamoveClient::sign('secret', 1545880607433, 'GET', '/v3/cities'))->toBe(hash_hmac('sha256', "1545880607433\r\nGET\r\n/v3/cities\r\n\r\n", 'secret'));
    // the fake checks each signature against the body that really arrived, non-ASCII text included
    $client = new LalamoveClient('pk_test_abc', 'sk_test_secret', 'SG', true);
    $quote  = $client->quotation('CAR', [['lat' => '1.3329', 'lng' => '103.7431', 'address' => '1 Dock Road / 码头路 “A”'], ['lat' => '1.2834', 'lng' => '103.8607', 'address' => 'Bayfront']]);
    expect($quote['quotationId'])->not->toBeEmpty()->and($client->requestIds)->toHaveCount(1);
    Http::assertSent(fn ($request) => $request->hasHeader('Market', 'SG') && Str::isUuid($request->header('Request-ID')[0]) && str_contains($request->body(), '码头路') && str_starts_with($request->header('Authorization')[0], 'hmac pk_test_abc:'));
});

test('lalamove: phone numbers are sent with their country code, or refused when they cannot be', function () {
    expect(Markets::phone('+65 9123-4567', 'SG'))->toBe('+6591234567')->and(Markets::phone('91234567', 'SG'))->toBe('+6591234567')->and(Markets::phone('6591234567', 'SG'))->toBe('+6591234567')
        ->and(Markets::phone('081 234 5678', 'TH'))->toBe('+66812345678')->and(Markets::phone('0065 91234567', 'SG'))->toBe('+6591234567')
        ->and(Markets::phone('123', 'SG'))->toBeNull()->and(Markets::phone(null, 'SG'))->toBeNull()->and(Markets::phone('call me', 'SG'))->toBeNull();
});

/* ── Rates ───────────────────────────────────────────────────────────── */

test('lalamove: a rate is a quotation for each vehicle of the city that can take the cartons', function () {
    $account = ($this->connect)();
    [$heavy] = ($this->packed)();          // 10 kg: too much for a motorcycle (8 kg)
    [$light] = ($this->packed)([], 3);     // 6 kg
    $found   = ($this->rates)($heavy);
    expect($found['failures'])->toBe([])->and(array_column($found['rates'], 'service'))->toBe(['CAR', 'VAN'])->and(array_column($found['rates'], 'service_name'))->toBe(['Car', '1.7M Van'])
        ->and(array_column($found['rates'], 'price'))->toBe([1520, 2800])->and(array_column($found['rates'], 'currency'))->toBe(['SGD', 'SGD'])->and($found['rates'][0])->kind->toBe('courier')->note->toBe('12.3 km')->has_labels->toBeFalse()
        ->and($found['rates'][0]['expires_at'])->not->toBeNull()->and($found['rates'][0]['account']['id'])->toBe($account->public_id);
    $asked = $this->api->called('POST /v3/quotations');
    expect($asked)->toHaveCount(2)->and($asked[0][2])->serviceType->toBe('CAR')->language->toBe('en_SG')
        ->and($asked[0][2]['stops'])->toBe([['coordinates' => ['lat' => '1.3329', 'lng' => '103.7431'], 'address' => '1 Dock Road, Singapore, 608838, SG'], ['coordinates' => ['lat' => '1.2834', 'lng' => '103.8607'], 'address' => '10 Bayfront Avenue, Singapore, 018956, SG']])
        ->and($asked[0][2])->not->toHaveKey('scheduleAt')->not->toHaveKey('specialRequests');
    expect(array_column(($this->rates)($light)['rates'], 'service'))->toBe(['MOTORCYCLE', 'CAR', 'VAN'])
        // the cities are asked once and kept
        ->and($this->api->called('GET /v3/cities'))->toHaveCount(1);

    // a vehicle the city turns out not to have is left out; when none is left, Lalamove's reason is given
    unset($this->api->prices['CAR']);
    expect(array_column(($this->rates)($heavy)['rates'], 'service'))->toBe(['VAN']);
    $this->api->prices = [];
    expect(($this->rates)($heavy))->rates->toBe([])->and(($this->rates)($heavy)['failures'][0])->kind->toBe('refused')->message->toBe('Lalamove does not have this vehicle in this city.');
});

test('lalamove: cartons no vehicle takes, a carton too long for the car, a time and extras', function () {
    $driver = Carriers::get('lalamove');
    $rates  = fn (array $more = []) => array_map(fn (Rate $rate) => $rate->service, $driver->rates(($this->account)(), ($this->request)($more)));
    expect($rates())->toBe(['MOTORCYCLE', 'CAR', 'VAN'])
        ->and($rates(['parcels' => [new Parcel('CTN-1', 4.0, 120, 30, 30)]]))->toBe(['VAN'])
        ->and($rates(['parcels' => [new Parcel('CTN-1', 4.0, 60, 40, 40), new Parcel('CTN-2', 4.0, 60, 40, 40)]]))->toBe(['VAN'])   // each fits a car, both together do not
        ->and($rates(['service' => 'VAN']))->toBe(['VAN', 'MOTORCYCLE', 'CAR'])                                                    // the account's usual vehicle first
        ->and(fn () => $rates(['parcels' => [new Parcel('PLT-1', 900.0)]]))->toThrow(CarrierException::class, 'no vehicle here that takes these cartons (900 kg)');

    // a time to come and extras the vehicle offers; an extra it does not offer is not asked for
    $this->api->calls = [];
    $found = $driver->rates(($this->account)(), ($this->request)(['service' => 'VAN', 'options' => ['schedule_at' => now('Asia/Singapore')->addDay()->format('Y-m-d 14:30'), 'special_requests' => ['DOOR_TO_DOOR_1DRIVER', 'THERMAL_BAG_1']]]));
    $asked = $this->api->called('POST /v3/quotations');
    expect($asked[0][2])->serviceType->toBe('VAN')->specialRequests->toBe(['DOOR_TO_DOOR_1DRIVER'])
        ->and($asked[0][2]['scheduleAt'])->toBe(now('Asia/Singapore')->addDay()->setTime(14, 30)->utc()->format('Y-m-d\TH:i:s.00\Z'))
        ->and($asked[1][2])->serviceType->toBe('MOTORCYCLE')->specialRequests->toBe(['THERMAL_BAG_1'])
        ->and($found[0]->note)->toBe('12.3 km · Scheduled · DOOR_TO_DOOR_1DRIVER')->and($found[0]->meta)->toMatchArray(['stops' => [$found[0]->id . '-0', $found[0]->id . '-1'], 'special_requests' => ['DOOR_TO_DOOR_1DRIVER']])
        ->and(fn () => $driver->rates(($this->account)(), ($this->request)(['options' => ['schedule_at' => 'the day after never']])))->toThrow(CarrierException::class, 'not a time Lalamove understands');
});

test('lalamove: rates are refused in plain words when something Lalamove needs is missing', function () {
    ($this->connect)();
    // the customer is not on the map and has no phone: Pallet refuses before Lalamove is asked
    [$order] = ($this->packed)(['lat' => null, 'lng' => null, 'phone' => null]);
    $this->api->calls = [];
    $said = ($this->rates)($order)['failures'][0];
    expect($said)->kind->toBe('missing')->and($said['message'])->toContain('is not on the map')->toContain('has no phone number')->and($this->api->calls)->toBe([]);
    // the warehouse has no phone number
    [$fine] = ($this->packed)();
    DB::table('places')->where('uuid', $this->place)->update(['phone' => null]);
    expect(($this->rates)($fine->fresh())['failures'][0])->kind->toBe('missing')->message->toContain('phone number');
    // a number that cannot be a phone number
    DB::table('places')->where('uuid', $this->place)->update(['phone' => '123']);
    expect(($this->rates)($fine->fresh())['failures'][0])->kind->toBe('refused')->message->toBe('Lalamove needs the warehouse’s phone number with its country code, like +65…: the driver calls it.')
        ->and($this->api->called('POST'))->toBe([]);
    // a warehouse in a country Lalamove does not work in, and one in another market than the account's
    DB::table('places')->where('uuid', $this->place)->update(['phone' => '+6561234567', 'country' => 'DE']);
    expect(($this->rates)($fine->fresh())['failures'][0]['message'])->toContain('Lalamove does not collect in DE.');
    // across a border
    $driver = Carriers::get('lalamove');
    expect(fn () => $driver->rates(($this->account)(), ($this->request)(['to' => Address::fromArray(['name' => 'A', 'line1' => '1 Jalan', 'country' => 'MY', 'phone' => '+60123456789', 'lat' => 1.5, 'lng' => 103.7])])))->toThrow(CarrierException::class, 'within one country')
        // an account of one market, a warehouse in another
        ->and(fn () => $driver->rates(($this->account)(['market' => 'MY']), ($this->request)()))->toThrow(CarrierException::class, 'This account is for Lalamove Malaysia, and the pickup is in SG.');
});

/* ── Booking ─────────────────────────────────────────────────────────── */

test('lalamove: booking a rate places one order, with no label, the share link and the price', function () {
    ($this->connect)();
    [$order, $row] = ($this->packed)();
    $shipment = ($this->ship)($order);
    $shown    = Shipping::show($shipment)['booking'];
    $placed   = $this->api->called('POST /v3/orders');
    expect($shipment)->status->toBe('waiting')->carrier->toBe('Lalamove')->service->toBe('Car')->currency->toBe('SGD')->carrier_kind->toBe('courier')->carrier_state->toBe('booked')->carrier_status->toBe('pending')->tracking_number->toBeNull()
        ->and((int) $shipment->price)->toBe(1520)->and($shipment->carrier_reference)->toBe((string) array_key_first($this->api->orders))->and($shipment->tracking_url)->toBe("https://share.sandbox.lalamove.com/?SG{$shipment->carrier_reference}")
        ->and($shown)->documents->toBe([])->can_void->toBeTrue()->can_track->toBeTrue()->driver->toBeNull()
        // stock stays until the driver has the goods
        ->and((int) $row->fresh()->quantity)->toBe(8)
        ->and($placed)->toHaveCount(1)->and($placed[0][2]['sender'])->toMatchArray(['name' => 'Ship DC', 'phone' => '+6561234567'])
        ->and($placed[0][2]['recipients'][0])->toMatchArray(['name' => 'Ada Tan', 'phone' => '+6591234567'])->and($placed[0][2]['recipients'][0]['remarks'])->toContain($order->order_number)->toContain('1 carton')
        ->and($placed[0][2])->isPODEnabled->toBeFalse()->and($placed[0][2]['metadata'])->toMatchArray(['reference' => $shipment->uuid, 'platform' => 'fleetbase', 'product' => 'pallet'])
        ->and($placed[0][2]['sender']['stopId'])->toBe($placed[0][2]['quotationId'] . '-0')->and($placed[0][2]['recipients'][0]['stopId'])->toBe($placed[0][2]['quotationId'] . '-1');

    // asking Pallet again asks nobody; asking the driver again with the same reference reads the order it placed
    CarrierShipping::book($shipment->fresh());
    $driver  = Carriers::get('lalamove');
    $request = ($this->request)(['reference' => $shipment->uuid]);
    $again   = $driver->book(($this->account)(), $request, new Rate('CAR', 'Car', 1520, 'SGD', '999', meta: ['stops' => ['a', 'b']]));
    expect($again->reference)->toBe($shipment->carrier_reference)->and($this->api->called('POST /v3/orders'))->toHaveCount(1)->and($again->labels)->toBe([])->and($again->amount)->toBe(1520);
});

test('lalamove: an account that always wants proof of delivery asks the driver for it', function () {
    ($this->connect)([], ['proof' => true]);
    [$order] = ($this->packed)();
    ($this->ship)($order);
    expect($this->api->called('POST /v3/orders')[0][2]['isPODEnabled'])->toBeTrue();
});

test('lalamove: an order Lalamove refuses is not booked, says why, and can be tried again', function () {
    ($this->connect)();
    [$order, $row] = ($this->packed)();
    $this->api->fails['POST /v3/orders'] = [402, ['message' => 'ERR_INSUFFICIENT_CREDIT']];
    expect(fn () => ($this->ship)($order))->toThrow(RuntimeException::class, 'Lalamove: The Lalamove wallet does not hold enough for this order.');
    expect(Shipment::first())->status->toBe('cancelled')->carrier_state->toBe('failed')->and(DB::table('lalamove_orders')->count())->toBe(0)->and((int) $row->fresh()->quantity)->toBe(8);
    $this->api->fails['POST /v3/orders'] = FakeLalamove::error(422, 'ERR_INVALID_QUOTATION_ID', 'Invalid quotation id');
    expect(fn () => ($this->ship)($order->fresh()))->toThrow(RuntimeException::class, 'This price has run out. Get rates again.');
    $this->api->fails = [];
    expect(($this->ship)($order->fresh()))->carrier_state->toBe('booked')->and($this->api->orders)->toHaveCount(1);
});

test('lalamove: when Lalamove does not answer a booking, nobody says "booked" and the same order is not placed blindly again', function () {
    $driver  = Carriers::get('lalamove');
    $request = ($this->request)();
    $rate    = $driver->rates(($this->account)(), $request)[0];
    $this->api->fails['POST /v3/orders'] = 'timeout';
    $failed = null;
    try {
        $driver->book(($this->account)(), $request, $rate);
    } catch (CarrierException $said) {
        $failed = $said;
    }
    expect($failed)->kind->toBe('unavailable')->and($failed->getMessage())->toContain('not known whether the order was placed')
        ->and(DB::table('lalamove_orders')->value('state'))->toBe('unknown');
    $this->api->fails = [];
    expect(fn () => $driver->book(($this->account)(), $request, $rate))->toThrow(CarrierException::class, 'An earlier try to place this order got no answer')
        ->and($this->api->orders)->toBe([])
        // Pallet asks for the booking of that reference before it books again: there is none to give
        ->and($driver->find(($this->account)(), $request->reference))->toBeNull()
        // another shipment has a reference of its own, and an order Lalamove did answer is found by its reference
        ->and($driver->book(($this->account)(), $other = ($this->request)(), $rate)->reference)->not->toBeEmpty()
        ->and($driver->find(($this->account)(), $other->reference)?->reference)->toBe((string) DB::table('lalamove_orders')->where('reference', $other->reference)->value('order_id'));
    // through Pallet the person sees that it could not be reached and nothing ships
    ($this->connect)();
    [$order] = ($this->packed)();
    $this->api->fails['POST /v3/orders'] = [503, ['message' => 'Service unavailable']];
    expect(fn () => ($this->ship)($order))->toThrow(RuntimeException::class, 'not known whether it took');
});

/* ── Cancelling ──────────────────────────────────────────────────────── */

test('lalamove: voiding cancels the order with Lalamove, or says why Lalamove does not', function () {
    ($this->connect)();
    [$order, $row] = ($this->packed)();
    $shipment = ($this->ship)($order);
    $id       = $shipment->carrier_reference;
    // a driver accepted more than five minutes ago
    $this->api->orders[$id]['status'] = 'ON_GOING';
    expect(fn () => CarrierShipping::void($shipment->fresh()))->toThrow(RuntimeException::class, 'Lalamove no longer cancels this order from here')->and($shipment->fresh()->carrier_state)->toBe('booked');
    $this->api->orders[$id]['status'] = 'PICKED_UP';
    expect(fn () => CarrierShipping::void($shipment->fresh()))->toThrow(RuntimeException::class, 'The driver has the goods already');
    $this->api->orders[$id]['status'] = 'COMPLETED';
    expect(fn () => CarrierShipping::void($shipment->fresh()))->toThrow(RuntimeException::class, 'has delivered this order already');
    // while a driver is looked for it is cancelled
    $this->api->orders[$id]['status'] = 'ASSIGNING_DRIVER';
    $did = CarrierShipping::void($shipment->fresh());
    expect($this->api->orders[$id]['status'])->toBe('CANCELED')->and($did['shipment']->fresh())->carrier_state->toBe('voided')->status->toBe('cancelled')->and((int) $row->fresh()->quantity)->toBe(8);

    // an order that ended at Lalamove already is voided here without a quarrel
    $next = ($this->ship)($order->fresh());
    $this->api->orders[$next->carrier_reference]['status'] = 'EXPIRED';
    expect(CarrierShipping::void($next->fresh())['shipment']->fresh()->carrier_state)->toBe('voided');
});

/* ── Following an order by asking ────────────────────────────────────── */

test('lalamove: each of Lalamove’s states has one meaning in Pallet', function (string $state, string $status) {
    $driver = Carriers::get('lalamove');
    $this->api->orders['900'] = ['orderId' => '900', 'status' => $state, 'driverId' => '', 'shareLink' => 'https://share.sandbox.lalamove.com/?SG900', 'priceBreakdown' => ['total' => '15.20', 'currency' => 'SGD'], 'stops' => []];
    $tracking = $driver->track(($this->account)(), new Booking('900'));
    expect($tracking->status)->toBe($status)->and($tracking->events)->toHaveCount(1)->and($tracking->events[0]->code)->toBe($state)->and($tracking->events[0]->id)->toBe("900:{$state}:")
        ->and($tracking->trackingUrl)->toBe('https://share.sandbox.lalamove.com/?SG900')->and($tracking->amount)->toBe(1520)->and($tracking->reference)->toBe('900');
})->with([['ASSIGNING_DRIVER', 'pending'], ['ON_GOING', 'pending'], ['PICKED_UP', 'in_transit'], ['COMPLETED', 'delivered'], ['CANCELED', 'cancelled'], ['REJECTED', 'cancelled'], ['EXPIRED', 'cancelled']]);

test('lalamove: asking follows the order from the driver’s acceptance to the proof of delivery', function () {
    ($this->connect)([], ['proof' => true]);
    [$order, $row] = ($this->packed)();
    $shipment = ($this->ship)($order);
    $id       = $shipment->carrier_reference;
    // nothing new
    expect(CarrierTracking::poll($shipment->fresh(), false))->carrier_status->toBe('pending')->status->toBe('waiting');

    // a driver accepted: still pending for Pallet, and the stock has not left
    $this->api->orders[$id] = ['status' => 'ON_GOING', 'driverId' => '80557'] + $this->api->orders[$id];
    $this->api->drivers['80557'] = ['driverId' => '80557', 'name' => 'David Tan', 'phone' => '+6598765432', 'plateNumber' => 'SGX1234A', 'photo' => 'https://img.example/d.jpg', 'coordinates' => ['lat' => '1.30', 'lng' => '103.80', 'updatedAt' => '2026-12-18T07:00:00.00Z']];
    $going = CarrierTracking::poll($shipment->fresh(), false);
    expect($going)->carrier_status->toBe('pending')->status->toBe('waiting')->and(data_get($going->carrier_data, 'driver'))->toMatchArray(['name' => 'David Tan', 'phone' => '+6598765432', 'plate' => 'SGX1234A', 'photo_url' => 'https://img.example/d.jpg'])
        ->and((int) $row->fresh()->quantity)->toBe(8)->and(CarrierEvent::where('shipment_uuid', $shipment->uuid)->pluck('description')->all())->toContain('A driver accepted and is on the way to the pickup');

    // the driver has the goods: the shipment ships and the stock leaves
    $this->api->orders[$id]['status'] = 'PICKED_UP';
    $moving = CarrierTracking::poll($shipment->fresh(), false);
    expect($moving)->carrier_status->toBe('in_transit')->status->toBe('shipped')->and($moving->posted_at)->not->toBeNull()->and((int) $row->fresh()->quantity)->toBe(3);
    // asked twice, counted once
    CarrierTracking::poll($shipment->fresh(), false);
    expect(CarrierEvent::where('shipment_uuid', $shipment->uuid)->where('code', 'PICKED_UP')->count())->toBe(1);

    // the tip the customer added changes the price; then it is delivered with a photo
    $this->api->orders[$id]['priceBreakdown'] = ['total' => '17.20', 'currency' => 'SGD'];
    $this->api->orders[$id]['status'] = 'COMPLETED';
    $this->api->orders[$id]['stops'][1]['POD'] = ['status' => 'DELIVERED', 'image' => 'https://img.example/pod.jpg', 'deliveredAt' => '2026-12-18T08:10:00.00Z'];
    $done = CarrierTracking::poll($shipment->fresh(), false);
    expect($done)->carrier_status->toBe('delivered')->status->toBe('delivered')->and((int) $done->price)->toBe(1720)->and(data_get($done->carrier_data, 'proof.photo_url'))->toBe('https://img.example/pod.jpg');
});

test('lalamove: an order no driver took, and a delivery that failed at the door', function () {
    ($this->connect)();
    [$order] = ($this->packed)();
    $shipment = ($this->ship)($order);
    $id       = $shipment->carrier_reference;
    $this->api->orders[$id]['status'] = 'PICKED_UP';
    $this->api->orders[$id]['stops'][1]['POD'] = ['status' => 'FAILED'];
    expect(CarrierTracking::poll($shipment->fresh(), false))->carrier_status->toBe('exception')
        ->and(CarrierEvent::where('shipment_uuid', $shipment->uuid)->pluck('description')->all())->toContain('The driver could not deliver');

    [$other] = ($this->packed)();
    $second  = ($this->ship)($other);
    $this->api->orders[$second->carrier_reference]['status'] = 'EXPIRED';
    $ended = CarrierTracking::poll($second->fresh(), false);
    expect($ended)->carrier_status->toBe('cancelled')->carrier_state->toBe('voided')->and(CarrierEvent::where('shipment_uuid', $second->uuid)->pluck('description')->all())->toContain('No driver took the order');

    // Lalamove down while asking: said in words, nothing changes
    [$third] = ($this->packed)();
    $last    = ($this->ship)($third);
    $this->api->fails['GET /v3/orders/*'] = [500, ['message' => 'Internal error']];
    expect(fn () => CarrierTracking::poll($last->fresh(), false))->toThrow(RuntimeException::class, 'Lalamove: Lalamove did not answer. Try again in a moment.')->and($last->fresh()->carrier_status)->toBe('pending');
});

/* ── Lalamove calling ────────────────────────────────────────────────── */

test('lalamove: a signed call from Lalamove moves the shipment, and a forged one is refused', function () {
    $account = ($this->connect)();
    [$order, $row] = ($this->packed)();
    $shipment = ($this->ship)($order);
    $id       = $shipment->carrier_reference;
    $picked   = ['order' => ['orderId' => $id, 'scheduleAt' => '2026-12-18T07:00:00.00Z', 'shareLink' => "https://share.sandbox.lalamove.com/?SG{$id}", 'market' => 'SG_SIN', 'driverId' => '80557', 'previousStatus' => 'ON_GOING', 'status' => 'PICKED_UP'], 'updatedAt' => now()->utc()->format('Y-m-d\TH:i:s.00\Z')];

    // signed with another secret, signed for another address, sent with another key, or changed on the way
    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', $picked, ['secret' => 'sk_test_forged'])->assertStatus(401)->assertJson(['error' => 'The signature does not match.']);
    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', $picked, ['signed_path' => '/lalamove/webhooks/carrier_account_other'])->assertStatus(401);
    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', $picked, ['key' => 'pk_test_other'])->assertStatus(401);
    $body = $this->api->event('ORDER_STATUS_CHANGED', $picked, Hub::path($account->public_id));
    ($this->hook)($account->public_id, '', [], ['body' => str_replace('"PICKED_UP"', '"COMPLETED"', $body)])->assertStatus(401);
    ($this->hook)($account->public_id, '', [], ['body' => preg_replace('/"signature":"[0-9a-f]+",/', '', $body)])->assertStatus(401);
    expect($shipment->fresh())->carrier_status->toBe('pending')->status->toBe('waiting')->and((int) $row->fresh()->quantity)->toBe(8);

    // the real one
    ($this->hook)($account->public_id, '', [], ['body' => $body])->assertStatus(200)->assertJson(['status' => 'ok', 'updated' => 1]);
    expect($shipment->fresh())->carrier_status->toBe('in_transit')->status->toBe('shipped')->and((int) $row->fresh()->quantity)->toBe(3)
        ->and(CarrierEvent::where('shipment_uuid', $shipment->uuid)->where('source', 'webhook')->value('description'))->toBe('The driver has the goods');
    // Lalamove sends a call again when it got no answer: taken, counted once
    ($this->hook)($account->public_id, '', [], ['body' => $body])->assertStatus(200);
    expect(CarrierEvent::where('shipment_uuid', $shipment->uuid)->where('code', 'PICKED_UP')->count())->toBe(1);
});

test('lalamove: the empty call that tries an address, calls for nobody and calls about other orders are answered 200', function () {
    $account = ($this->connect)();
    // Lalamove tries the address with an empty call when it is set, and takes it only on a 200
    $this->call('POST', Hub::path($account->public_id), [], [], [], ['CONTENT_TYPE' => 'application/json'], '')->assertStatus(200)->assertJson(['status' => 'ok']);
    $this->call('POST', Hub::path($account->public_id), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(200);
    $this->call('GET', Hub::path($account->public_id))->assertStatus(200);
    $this->call('POST', Hub::path('carrier_account_nobody'), [], [], [], [], '')->assertStatus(200);
    // an account that does not exist, or is turned off, takes no events
    $event = ['order' => ['orderId' => '555', 'status' => 'PICKED_UP'], 'updatedAt' => '2026-12-18T07:00:00.00Z'];
    ($this->hook)('carrier_account_nobody', 'ORDER_STATUS_CHANGED', $event)->assertStatus(404);
    ($this->hook)('integrated_vendor_abc', 'ORDER_STATUS_CHANGED', $event)->assertStatus(404);
    // an order of the same keys that is not Pallet's (Fleet-Ops', say), and the wallet: taken, nothing changes
    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', $event)->assertStatus(200)->assertJson(['updated' => 0]);
    ($this->hook)($account->public_id, 'WALLET_BALANCE_CHANGED', ['balance' => ['currency' => 'SGD', 'amount' => '100.00'], 'updatedAt' => '2026-12-18T07:00:00.00Z'])->assertStatus(200)->assertJson(['updated' => 0]);
    CarrierAccounts::save(['is_enabled' => false], $account->public_id);
    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', $event)->assertStatus(404);
});

test('lalamove: the signature is checked over `data` exactly as Lalamove wrote it', function () {
    // Lalamove writes JSON as JavaScript does; a body written another way (escaped slashes, \u escapes, spaces,
    // numbers with a fraction) still has to verify, because the bytes that were signed are the bytes that came
    $data = '{ "order" : {"orderId":"777","shareLink":"https:\/\/share.lalamove.com\/?SG777","status":"PICKED_UP","note":"caf\u00e9 {x}, \"quoted\"","price":{"totalPrice":12.50}}, "updatedAt":"2026-12-18T07:00:00.00Z"}';
    $path = '/lalamove/webhooks/carrier_account_x';
    $sign = hash_hmac('sha256', "1766041200\r\nPOST\r\n{$path}\r\n\r\n{$data}", 'sk_test_secret');
    $body = '{"apiKey":"pk_test_abc","timestamp":1766041200,"signature":"' . $sign . '","eventId":"E1","eventType":"ORDER_STATUS_CHANGED","eventVersion":"v3","data":' . $data . '}';
    $event = WebhookEvent::read($body);
    expect($event)->type->toBe('ORDER_STATUS_CHANGED')->id->toBe('E1')->timestamp->toBe('1766041200')->and($event->orderId())->toBe('777')->and($event->at())->toBe('2026-12-18T07:00:00.00Z')
        ->and($event->isSignedBy('pk_test_abc', 'sk_test_secret', $path))->toBeTrue()
        ->and($event->isSignedBy('pk_test_abc', 'sk_test_secret', '/elsewhere', $path))->toBeTrue()
        ->and($event->isSignedBy('pk_test_abc', 'sk_test_wrong', $path))->toBeFalse()
        ->and($event->isSignedBy('pk_test_abc', 'sk_test_secret', '/elsewhere'))->toBeFalse()
        ->and($event->isSignedBy('pk_test_abc', '', $path))->toBeFalse()
        ->and(WebhookEvent::read(''))->toBeNull()->and(WebhookEvent::read('[]'))->toBeNull()->and(WebhookEvent::read('{"eventType":"X"}'))->toBeNull();
    // and with `data` first or last in the envelope, or signed over the compact form of a spaced body
    $moved = '{"data":' . $data . ',"apiKey":"pk_test_abc","timestamp":1766041200,"signature":"' . $sign . '","eventType":"ORDER_STATUS_CHANGED"}';
    $tidy  = json_encode(json_decode($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $loose = '{"apiKey":"pk_test_abc","timestamp":1766041200,"signature":"' . hash_hmac('sha256', "1766041200\r\nPOST\r\n{$path}\r\n\r\n{$tidy}", 'sk_test_secret') . '","eventType":"ORDER_STATUS_CHANGED","data":' . json_encode(json_decode($data), JSON_PRETTY_PRINT) . '}';
    expect(WebhookEvent::read($moved)->isSignedBy('pk_test_abc', 'sk_test_secret', $path))->toBeTrue()->and(WebhookEvent::read($loose)->isSignedBy('pk_test_abc', 'sk_test_secret', $path))->toBeTrue();
});

test('lalamove: calls bring the driver, a new price and the proof, and one that comes late changes nothing', function () {
    $account = ($this->connect)();
    [$order] = ($this->packed)();
    $shipment = ($this->ship)($order);
    $id       = $shipment->carrier_reference;
    $at       = fn (int $minutes) => now()->addMinutes($minutes)->utc()->format('Y-m-d\TH:i:s.00\Z');
    $about    = fn (string $status, array $more = []) => ['order' => $more + ['orderId' => $id, 'shareLink' => "https://share.sandbox.lalamove.com/?SG{$id}", 'driverId' => '80557', 'status' => $status]];

    ($this->hook)($account->public_id, 'DRIVER_ASSIGNED', ['driver' => ['driverId' => '80557', 'name' => 'David Tan', 'phone' => '+6598765432', 'plateNumber' => 'SGX1234A', 'photo' => ''], 'location' => ['lat' => 1.3, 'lng' => 103.8], 'order' => ['orderId' => $id], 'updatedAt' => $at(1)])->assertJson(['updated' => 1]);
    expect($shipment->fresh())->carrier_status->toBe('pending')->and(data_get($shipment->fresh()->carrier_data, 'driver'))->toMatchArray(['name' => 'David Tan', 'plate' => 'SGX1234A'])
        ->and(CarrierEvent::where('shipment_uuid', $shipment->uuid)->pluck('description')->all())->toContain('Driver David Tan is on the way to the pickup');

    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', $about('PICKED_UP') + ['updatedAt' => $at(10)])->assertJson(['updated' => 1]);
    // "accepted" arriving after "picked up": Lalamove does not promise the order of its calls
    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', $about('ON_GOING') + ['updatedAt' => $at(2)])->assertStatus(200);
    expect($shipment->fresh())->carrier_status->toBe('in_transit')->status->toBe('shipped');

    ($this->hook)($account->public_id, 'ORDER_AMOUNT_CHANGED', $about('PICKED_UP', ['price' => ['totalPrice' => '18.70', 'currency' => 'SGD', 'subtotal' => '15.20', 'priorityFee' => '3.50']]) + ['updatedAt' => $at(11)])->assertJson(['updated' => 1]);
    expect((int) $shipment->fresh()->price)->toBe(1870)->and($shipment->fresh()->carrier_status)->toBe('in_transit');

    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', $about('COMPLETED') + ['updatedAt' => $at(30)])->assertJson(['updated' => 1]);
    ($this->hook)($account->public_id, 'POD_STATUS_CHANGED', $about('COMPLETED', ['stops' => [['name' => 'Ship DC'], ['name' => 'Ada Tan', 'POD' => ['status' => 'SIGNED', 'image' => 'https://img.example/sign.png', 'deliveredAt' => $at(29)]]]]) + ['updatedAt' => $at(31)])->assertJson(['updated' => 1]);
    expect($shipment->fresh())->carrier_status->toBe('delivered')->status->toBe('delivered')->and(data_get($shipment->fresh()->carrier_data, 'proof.signature_url'))->toBe('https://img.example/sign.png');
});

test('lalamove: an order the customer service cancels and replaces goes on under its new number', function () {
    $account = ($this->connect)();
    [$order] = ($this->packed)();
    $shipment = ($this->ship)($order);
    $old      = $shipment->carrier_reference;
    $new      = '20900000001';
    $at       = fn (int $seconds) => now()->addSeconds($seconds)->utc()->format('Y-m-d\TH:i:s.00\Z');

    // Lalamove cancels the old order itself, makes the new one, and only then says that one replaced the other
    $this->api->orders[$new] = ['orderId' => $new, 'status' => 'ASSIGNING_DRIVER', 'driverId' => '', 'shareLink' => "https://share.sandbox.lalamove.com/?SG{$new}"] + $this->api->orders[$old];
    $this->api->orders[$old]['status'] = 'CANCELED';
    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', ['order' => ['orderId' => $old, 'status' => 'CANCELED', 'previousStatus' => 'ON_GOING', 'cancelParty' => 'LALAMOVE_CUSTOMER_SUPPORT', 'cancelReason' => 'Other'], 'updatedAt' => $at(1)])->assertStatus(200)->assertJson(['updated' => 1]);
    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', ['order' => ['orderId' => $new, 'status' => 'ASSIGNING_DRIVER'], 'updatedAt' => $at(1)])->assertStatus(200);
    // in between the booking is called off, as Lalamove said; the shipment itself is not cancelled, so it can come back
    expect($shipment->fresh())->carrier_state->toBe('voided')->carrier_status->toBe('cancelled')->status->not->toBe('cancelled');
    ($this->hook)($account->public_id, 'ORDER_REPLACED', ['order' => ['orderId' => $new], 'prevOrderId' => $old, 'updatedAt' => $at(2)])->assertJson(['updated' => 1]);
    $moved = $shipment->fresh();
    expect($moved)->carrier_reference->toBe($new)->carrier_state->toBe('booked')->and(CarrierEvent::where('shipment_uuid', $shipment->uuid)->pluck('description')->all())->toContain("Lalamove replaced the order by {$new}");

    // what happens to the new order reaches the shipment, by a call and by asking; voiding cancels the new order
    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', ['order' => ['orderId' => $new, 'status' => 'ON_GOING', 'driverId' => '7'], 'updatedAt' => $at(60)])->assertJson(['updated' => 1]);
    $this->api->orders[$new]['status'] = 'PICKED_UP';
    // Pallet takes a status only from an event that is not older than the last one: the asking happens after the call
    $this->travel(2)->minutes();
    expect(CarrierTracking::poll($moved->fresh(), false))->carrier_status->toBe('in_transit')->tracking_url->toBe("https://share.sandbox.lalamove.com/?SG{$new}");

    // an order that was replaced while Pallet only asks (no call reached it) is followed by the extension's own memory
    [$other] = ($this->packed)();
    $second  = ($this->ship)($other);
    $was     = $second->carrier_reference;
    $this->api->orders[$was]['status'] = 'CANCELED';
    $this->api->orders['20900000002']  = ['orderId' => '20900000002', 'status' => 'ON_GOING', 'driverId' => ''] + $this->api->orders[$was];
    Orders::replaced($this->company, $was, '20900000002');
    expect(CarrierTracking::poll($second->fresh(), false))->carrier_reference->toBe('20900000002')->carrier_status->toBe('pending')->carrier_state->toBe('booked');
});

test('lalamove: an order the user cancels at Lalamove, or one Lalamove cancels without replacing, ends the booking', function () {
    $account = ($this->connect)();
    [$order] = ($this->packed)();
    $shipment = ($this->ship)($order);
    $id       = $shipment->carrier_reference;
    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', ['order' => ['orderId' => $id, 'status' => 'CANCELED', 'cancelParty' => 'USER', 'cancelReason' => 'Changed my mind'], 'updatedAt' => now()->utc()->format('Y-m-d\TH:i:s.00\Z')])->assertJson(['updated' => 1]);
    expect($shipment->fresh())->carrier_status->toBe('cancelled')->carrier_state->toBe('voided')->and(CarrierEvent::where('shipment_uuid', $shipment->uuid)->pluck('description')->all())->toContain('The order was cancelled: Changed my mind');

    [$other] = ($this->packed)();
    $next    = ($this->ship)($other);
    $this->api->orders[$next->carrier_reference]['status'] = 'CANCELED';
    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', ['order' => ['orderId' => $next->carrier_reference, 'status' => 'CANCELED', 'cancelParty' => 'LALAMOVE_CUSTOMER_SUPPORT'], 'updatedAt' => now()->utc()->format('Y-m-d\TH:i:s.00\Z')])->assertJson(['updated' => 1]);
    expect($next->fresh())->carrier_status->toBe('cancelled')->carrier_state->toBe('voided');
});

/* ── What Lalamove's refusals become ─────────────────────────────────── */

test('lalamove: Lalamove’s errors become Pallet’s kinds, in words a person can act on', function (int $status, array|string $body, string $kind, string $words) {
    $driver = Carriers::get('lalamove');
    $this->api->fails['POST /v3/quotations'] = is_string($body) ? $body : [$status, $body];
    Cache::put('lalamove:cities:SG:test', $this->api->cities());
    $said = null;
    try {
        $driver->rates(($this->account)(), ($this->request)());
    } catch (CarrierException $failed) {
        $said = $failed;
    }
    expect($said)->not->toBeNull()->and($said->kind)->toBe($kind)->and($said->getMessage())->toContain($words)->and($said->getMessage())->not->toContain('sk_test');
})->with([
    'wrong keys'                 => [401, ['message' => 'Unauthorized'], 'credentials', 'did not accept the API key and secret'],
    'no credit'                  => [402, ['message' => 'ERR_INSUFFICIENT_CREDIT'], 'refused', 'wallet does not hold enough'],
    'account not allowed'        => [403, ['message' => 'Forbidden'], 'refused', 'Ask Lalamove whether the account is active'],
    'out of service area'        => [422, ['errors' => [['id' => 'ERR_OUT_OF_SERVICE_AREA', 'message' => 'Out of service area']]], 'refused', 'does not go to one of the two addresses'],
    'bad phone'                  => [422, ['errors' => [['id' => 'ERR_INVALID_PHONE_NUMBER', 'message' => 'Invalid phone number']]], 'refused', 'Write both with their country code'],
    'an error it has no words for' => [422, ['errors' => [['id' => 'ERR_INVALID_FIELD', 'message' => 'Invalid field', 'detail' => 'stops[1].address']]], 'refused', 'Lalamove refused: Invalid field (stops[1].address).'],
    'the bare id shape'          => [422, ['message' => 'ERR_SOMETHING_NEW'], 'refused', 'Lalamove refused: Something new.'],
    'one error as an object'     => [422, ['errors' => ['id' => 'ERR_TOO_MANY_STOPS', 'message' => 'Too many stops']], 'refused', 'takes fewer stops'],
    'asked too often'            => [429, ['message' => 'Too many requests'], 'unavailable', 'asked too often'],
    'down'                       => [502, [], 'unavailable', 'did not answer'],
    'no answer'                  => [0, 'timeout', 'unavailable', 'did not answer'],
]);

test('lalamove: the client reads both shapes of error and tells temporary from final', function () {
    $client = new LalamoveClient('pk_test_abc', 'sk_test_secret', 'SG', true);
    $this->api->fails['GET /v3/orders/1'] = FakeLalamove::error(404, 'ERR_ORDER_NOT_FOUND', 'Order not found');
    $this->api->fails['GET /v3/orders/2'] = [409, ['message' => 'ERR_CANCELLATION_FORBIDDEN']];
    $this->api->fails['GET /v3/orders/3'] = 'timeout';
    $caught = function (string $id) use ($client) {
        try {
            $client->getOrder($id);
        } catch (LalamoveException $failed) {
            return $failed;
        }
    };
    expect($caught('1'))->status->toBe(404)->id->toBe('ERR_ORDER_NOT_FOUND')->and($caught('1')->getMessage())->toBe('Order not found')->and($caught('1')->isTemporary())->toBeFalse()
        ->and($caught('2'))->status->toBe(409)->id->toBe('ERR_CANCELLATION_FORBIDDEN')->and($caught('2')->is('ERR_CANCELLATION_FORBIDDEN'))->toBeTrue()
        ->and($caught('3'))->status->toBe(0)->and($caught('3')->isTemporary())->toBeTrue()->and($caught('3')->isCredentials())->toBeFalse();
});

/* ── Keys kept by Fleet-Ops ──────────────────────────────────────────── */

test('lalamove: an account can use the Lalamove keys Fleet-Ops already has, without a copy of them', function () {
    Schema::dropIfExists('integrated_vendors');
    Schema::create('integrated_vendors', function ($table) {
        $table->increments('id');
        $table->string('uuid', 191)->nullable();
        $table->string('public_id', 191)->nullable();
        $table->string('company_uuid', 191)->nullable();
        $table->string('created_by_uuid', 191)->nullable();
        $table->string('provider')->nullable();
        $table->string('host')->nullable();
        $table->string('namespace')->nullable();
        $table->string('webhook_url')->nullable();
        $table->json('credentials')->nullable();
        $table->json('options')->nullable();
        $table->boolean('sandbox')->default(false);
        $table->timestamps();
        $table->softDeletes();
    });
    $row = fn (string $company, string $provider, array $credentials, bool $sandbox = true) => DB::table('integrated_vendors')->insert(['uuid' => (string) Str::uuid(), 'public_id' => 'integrated_vendor_' . Str::random(6), 'company_uuid' => $company, 'provider' => $provider, 'credentials' => json_encode($credentials), 'options' => json_encode(['market' => 'SG']), 'sandbox' => $sandbox, 'created_at' => now()]);
    $row($this->company, 'lalamove', ['api_key' => 'pk_test_abc', 'api_secret' => 'sk_test_secret']);
    $row($this->company, 'lalamove', ['api_key' => 'pk_half']);                                    // not finished
    $row($this->company, 'other', ['api_key' => 'x', 'api_secret' => 'y']);
    $row((string) Str::uuid(), 'lalamove', ['api_key' => 'pk_theirs', 'api_secret' => 'sk_theirs']);   // another organization's
    $offered = CarrierAccounts::page()['carriers'][0]['shared'];
    expect($offered)->toHaveCount(1)->and($offered[0])->label->toBe('Fleet-Ops · Lalamove Singapore (test)')->is_sandbox->toBeTrue()->and($offered[0]['id'])->toStartWith('fleetops:integrated_vendor_')->and(json_encode($offered))->not->toContain('sk_test_secret');

    $account = CarrierAccounts::save(['carrier' => 'lalamove', 'credentials_source' => $offered[0]['id'], 'values' => []]);
    expect($account->status)->toBe('connected')->and($account->status_message)->toBe('Lalamove Singapore · Singapore · test mode')->and($account->secrets()['api_secret'] ?? '')->toBe('')
        ->and(Bridge::connection($account->public_id))->key->toBe('pk_test_abc')->market->toBe('SG')->isSandbox->toBeTrue();
    // and it works with them: rates, and a call from Lalamove signed with the shared secret
    [$order] = ($this->packed)();
    $shipment = ($this->ship)($order);
    ($this->hook)($account->public_id, 'ORDER_STATUS_CHANGED', ['order' => ['orderId' => $shipment->carrier_reference, 'status' => 'PICKED_UP'], 'updatedAt' => now()->utc()->format('Y-m-d\TH:i:s.00\Z')])->assertJson(['updated' => 1]);
    Schema::dropIfExists('integrated_vendors');
});
