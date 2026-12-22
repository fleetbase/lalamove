> v0.2.0 ~ "Lalamove as a carrier of Fleetbase"

---
## New

- **Lalamove as a carrier.** The extension registers Lalamove (API v3) with Fleetbase's carrier framework as an on-demand courier. Connect the account once, under Fleet-Ops › Connectivity › Carriers or Pallet › Settings › Carriers, and every module that works with carriers uses it.
- **Quotes per vehicle and booking.** A price for each Lalamove vehicle in the city that can take the goods; booking places the order with Lalamove and keeps its order number, tracking page and price. In Pallet, a pickup time can be chosen for a scheduled order.
- **Cancelling.** Voiding cancels the order with Lalamove while Lalamove still allows it, and says what to do when it does not.
- **Live tracking.** Lalamove's signed webhooks at `/lalamove/webhooks/{account}`, with a regular check as a safety net: the driver's name, phone, plate and position, proof of delivery, and orders Lalamove's support replaces.
- **In the Extensions Registry.** Published to registry.fleetbase.io with ready-built console files, so installing it does not rebuild the console.

---
## Upgrading

Requires Fleetbase 0.10.0 (core-api 2.1.0, which carries the carrier framework). Install it from the Extensions page and run the migrations: they add the `lalamove_orders` table. Then connect a Lalamove account with the API key, secret and market from Lalamove's Partner Portal; turn on test mode for sandbox keys. For live updates the Fleetbase API must be reachable from the internet.

---
## Need help?

- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
