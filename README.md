# Lalamove for Fleetbase

<p align="center">
    <img src="assets/lalamove-logo.png" alt="Lalamove" width="300" />
</p>

<p align="center">
    <strong>Lalamove for Fleetbase: on-demand courier quotes, orders, live driver tracking and proof of delivery in Pallet</strong>
</p>

<p align="center">
    On-demand courier · Lalamove API v3 · Extension of <a href="https://github.com/fleetbase/pallet">Pallet</a>
</p>

---

Adds Lalamove (on-demand courier, API v3) to Pallet as a shipping carrier. A person shipping a sales order sees a price per Lalamove vehicle, books one, and follows the driver from the shipment. There is no label: a driver comes to the warehouse.

## What it does

- **Rates.** One quotation per vehicle of the warehouse's city that can take the cartons by weight and size (five at most, smallest first). Prices are Lalamove's, in the market's currency, and run out after five minutes.
- **Booking.** Places the order for the chosen quotation, with the warehouse as sender and the customer as recipient, the cartons listed in the remarks. The shipment gets Lalamove's order number, its tracking page (share link) and the price. Stock leaves Pallet when the driver has the goods, not when the order is placed.
- **Cancelling.** Voiding the shipment cancels the order with Lalamove. Lalamove allows this while it looks for a driver and for five minutes after one accepted; afterwards the person is told to call Lalamove.
- **Tracking.** By Lalamove's webhook (signature checked) and by asking every ten minutes as a net. Driver name, phone and plate show on the shipment; proof of delivery (photo or signature) is kept when Lalamove has it.
- **Replaced orders.** When Lalamove's customer service cancels an order and makes another in its place, the shipment follows the new order number. Between the two calls the booking shows as cancelled by Lalamove; it comes back when Lalamove names the new order.
- **A pickup time.** Above the rates, "Lalamove pickup time" asks for a scheduled order instead of one for now.
- **Keys from Fleet-Ops.** If the organization already connected Lalamove in Fleet-Ops (an integrated vendor), the account form offers those keys, so they are typed once.

## Requirements

- Fleetbase (`fleetbase/core-api`)
- PHP 8.1 or above
- Node.js 22 and pnpm for the console half

No other extension is required. The carrier shows up in each Fleetbase module that is installed and takes carriers from extensions:

| Module | Status |
|---|---|
| Pallet | Supported: the carrier ships sales orders through Pallet's carrier framework. |
| Fleet-Ops | Not yet. Fleet-Ops takes third-party carriers only from its built-in list of integrated vendors; plugging extensions in is being designed. |

Without Pallet the extension installs and does nothing.

## Install

This repository holds both halves of the extension: the PHP package `fleetbase/lalamove-api` (`server/`) and the Ember engine `@fleetbase/lalamove-engine` (`addon/`).

In a Fleetbase development checkout, clone it beside the other extensions and link it:

```bash
git clone git@github.com:fleetbase/lalamove.git packages/lalamove
```

```bash
node scripts/package-linker.mjs enable lalamove
```

```bash
docker compose exec application composer update fleetbase/lalamove-api
```

```bash
docker compose exec application php artisan migrate
```

```bash
cd console && pnpm install
```

The migration adds one table, `lalamove_orders`. Restart the console's dev server afterwards so it picks up the new engine. Pallet then lists the carrier under Settings → Carriers as `lalamove`.

## Connect an account

1. In Lalamove's Partner Portal open Developers and copy the API key and secret. Test keys start with `pk_test` / `sk_test`, live keys with `pk_prod` / `sk_prod`.
2. In Pallet: Settings → Carriers → Lalamove → Connect. Enter the key, the secret and the market (the country the keys were issued for). Turn on test mode for test keys.
3. Saving checks the keys with Lalamove and names the market's cities. It also gives Lalamove this server's address for its calls: `https://<your API host>/lalamove/webhooks/<account id>`. Lalamove only takes an address it can reach from the internet, so on a development machine the calls do not arrive and orders are followed by asking.
4. The warehouse needs a place on the map and a phone number; each order needs the customer's phone number and an address chosen from the map. The Lalamove wallet has to hold credit.

Lalamove keeps one webhook address per key and market. If the same keys are used by another system (Fleet-Ops' own Lalamove integration sets its own address), the last one saved wins: save the Pallet account again to get the calls back.

## What is not supported

- Several drop-offs in one order, route optimisation, and adding a priority fee (tip) from Pallet.
- Special requests (door-to-door help, thermal bag and so on) have no control in the console yet. The driver accepts them as the `special_requests` option; only the pickup time has a field.
- Return pickups from the customer, labels, customs: Lalamove delivers within one country, without paper.
- Changing an order after it was placed (Lalamove's edit-order call).
- Cash on delivery and payment by anything but the Lalamove wallet.
- Fleet-Ops: this extension does not replace Fleet-Ops' built-in Lalamove integration. What Fleet-Ops would have to change for that is in `docs/fleetops-proposal.md`.

## How it is built

| | |
|---|---|
| `server/src/Api` | The API client (HMAC signing, both error shapes), markets, webhook event with signature check. Knows nothing of Pallet. |
| `server/src/Support/Orders.php` | Table `lalamove_orders`: which order a reference became (so one order is never placed twice) and which order replaced which. No keys are kept in it. |
| `server/src/Webhooks/Hub.php` | The extension's own listener, `POST /lalamove/webhooks/{connection}`. Products register how to find a connection and what to do with an event. |
| `server/src/Pallet` | The carrier driver and its registration with Pallet. Loaded only when Pallet is installed. |
| `addon/` | The pickup-time field above the rates. Everything else is drawn by Pallet from the driver's profile. |

## Tests

```bash
server/tests/lab.sh
```

Runs the tests inside a copy of Pallet's test setup (SQLite, no network): 41 tests against a fake of Lalamove's API that checks every signature. The script needs Pallet beside this folder (`packages/pallet`) and, the first time, `VENDOR=` pointing at a copy of Pallet with its dev dependencies installed; see its header.

## Not checked against Lalamove

Everything was built from Lalamove's public documentation and its webhook guide (v1.5, April 2026). Nothing has been run against Lalamove's sandbox: no keys were used. Before going live, run one order through the sandbox and compare, above all, the webhook signature (it is computed over the body exactly as Lalamove sends it) and the list of vehicles per city.

## License and trademarks

Licensed under the GNU Affero General Public License v3.0 or later. See [LICENSE.md](LICENSE.md).

Lalamove and the Lalamove logo are trademarks of their owner. They are used here only to name the service this extension connects to. This extension is not made, endorsed or supported by Lalamove.
