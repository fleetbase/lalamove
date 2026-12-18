# Lalamove in Fleet-Ops from this extension: what Fleet-Ops would have to change

Status: a proposal. Nothing in Fleet-Ops was changed. Ron has not approved any of it.

## Where things stand

Fleet-Ops has Lalamove built in as an "integrated vendor":

- `Support/IntegratedVendors.php` keeps a fixed list (`$supported`) with one entry, Lalamove: its bridge class (`Integrations\Lalamove\Lalamove`), service types, markets, credential and option fields, and callbacks (`onCreated`/`onUpdated` → `setWebhook`, `onOrderDeleted` → `cancelFromFleetbaseOrder`).
- `Models/IntegratedVendor.php` keeps the keys in `credentials` (a JSON column, hidden, not encrypted) and builds a default `webhook_url` of `listeners/{provider}`. No route answers at that address, so Lalamove's calls never arrive and orders placed from Fleet-Ops are not followed.
- Lalamove is named in code outside the integration: `ServiceQuote::fromLalamoveQuotation()`, and the service-quote and order controllers call `$integratedVendor->api()->getQuoteFromPayload()`, `getQuoteFromPreliminaryPayload()`, `createOrderFromServiceQuote()` and `cancelFromFleetbaseOrder()`.
- The vendor's logo is read from Fleet-Ops' own assets (`integrated-vendors/{code}.png`).

This extension already has, independent of Pallet: the API client (`Api\LalamoveClient`), markets, the webhook event with signature check, the listener (`Webhooks\Hub`, `POST /lalamove/webhooks/{connection}`) and the order memory (`Support\Orders`, with a `product` column). The Fleet-Ops half is one more folder, `server/src/FleetOps`, beside `server/src/Pallet`.

## Changes in Fleet-Ops

Each is small and none changes what Fleet-Ops does while this extension is not installed.

1. **Let an extension add an integrated vendor.** `IntegratedVendors::register(array $definition): void` that adds to (or replaces by `code` in) the list `all()`, `find()` and `resolverFromCode()` read; `$supported` becomes the starting value. An extension calls it from its service provider.
2. **A contract for the bridge.** An interface, say `Contracts\IntegratedVendorBridge`, with what the controllers call today: `getQuoteFromPayload(Payload, $serviceType, $scheduledAt, $isRouteOptimized): ServiceQuote`, `getQuoteFromPreliminaryPayload(...)`, `createOrderFromServiceQuote(ServiceQuote, Request): array`, `cancelFromFleetbaseOrder(Order): void`, and new: `track(Order): ?array` (status, driver, share link). The controllers type against the interface instead of the Lalamove class.
3. **Move `ServiceQuote::fromLalamoveQuotation()` out of the model.** Replace it by a neutral `ServiceQuote::fromIntegratedVendorQuote(IntegratedVendor $vendor, array $quote)` that takes amount, currency, expiry and the vendor's own data (`meta`), or let the bridge build the `ServiceQuote` itself (point 2 already returns one). Then nothing in Fleet-Ops names Lalamove.
4. **Logo from the definition.** `IntegratedVendors` reads an optional `logo` URL from the definition and falls back to `integrated-vendors/{code}.png`. The extension ships its own logo.
5. **Webhook address from the definition.** `IntegratedVendor`'s default `webhook_url` becomes `($definition['webhookUrl'])($vendor)` when the definition has one, else today's value. This extension answers with `Hub::url($vendor->public_id)`.
6. **Encrypt `credentials`.** Cast `credentials` as encrypted JSON, with a migration that encrypts the rows there are. The keys of every Lalamove account are readable in the database today. (Pallet's carrier accounts are encrypted; sharing keys between the two does not need this, but it should not wait.)
7. **Status updates into the order.** A public way for a bridge to say "this order's vendor status is now X, driver Y": for example `IntegratedVendors::update(Order $order, array $update)` that writes `meta.integrated_vendor_order`, adds a tracking status / activity and fires the order's usual events. Today nothing does this, which is why Lalamove orders made in Fleet-Ops stay on "created".
8. **Take the built-in Lalamove out, in two steps.** First: when an extension registers `lalamove`, its definition wins (point 1), and the built-in classes stay as the fallback. Later, once the extension is what customers run: delete `Integrations\Lalamove\*` and the entry in `$supported`. Existing `integrated_vendors` rows keep working, because the extension reads the same `credentials` (`api_key`, `api_secret`), `options.market` and `sandbox`.

## What this extension then adds (no Fleet-Ops change needed for these)

- `server/src/FleetOps/Bridge.php`: `register()` calls `IntegratedVendors::register([...])` with code `lalamove`, the fields Fleet-Ops' form shows today (API key, API secret, market, sandbox), service types from `GET /v3/cities`, the logo, the webhook address, and the callbacks. It registers `Hub::resolver('fleetops', …)` for ids that start with `integrated_vendor_` (find the vendor, return a `Connection` from its keys) and `Hub::receiver('fleetops', …)` (find the order by `meta.integrated_vendor_order.orderId`, hand the update to point 7).
- `server/src/FleetOps/LalamoveVendor.php`: the bridge of point 2 on top of `Api\LalamoveClient`: stops from the payload's pickup, waypoints and drop-off; `Orders` with `product = 'fleetops'` so an order is never placed twice; the same handling of replaced orders as in Pallet.
- The provider's `boot()` calls `FleetOps\Bridge::register()` when `IntegratedVendors` has `register()` (the line is marked in `LalamoveServiceProvider`).

## One account, two products

Lalamove keeps one webhook address per key and market. With this extension both products use the same listener, so one address serves both: when a call arrives for a connection, every product's receiver is asked, and each takes only its own orders. A Pallet account that uses the Fleet-Ops vendor's keys (`sharedCredentials()`, built already) and the Fleet-Ops vendor itself would register two different addresses for the same key, and the last one saved wins. Two ways to end that:

- (smaller) When a Pallet account shares a Fleet-Ops vendor's keys, register the Fleet-Ops vendor's address and resolve that connection for both products. Needs point 5.
- (cleaner) `Hub` keys connections by API key and market instead of by one product's id: `/lalamove/webhooks/{hash of key+market}`. Every account with those keys, in either product, is found from it.

I recommend the second when the Fleet-Ops half is built.

## Order of work

1. Points 1, 4, 5 (register, logo, webhook address): the extension can show up in Fleet-Ops with the built-in bridge still doing the work.
2. Points 2, 3, 7 (contract, neutral quote, status updates): the extension's own bridge takes over, and orders are followed.
3. Point 6 (encryption) at any time; point 8 (removal) last.
