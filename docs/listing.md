Lalamove connects your Lalamove business account to Fleetbase as an on-demand courier, through Lalamove's API. Fleet-Ops can send orders to Lalamove and Pallet can ship sales orders with it: a price per vehicle, an order in one click, the driver on the way and proof of delivery, without leaving Fleetbase.

The account is connected once and every module that works with carriers uses it. There is no label: a Lalamove driver comes to the pickup.

## What it does

- **Quotes per vehicle.** One price for each Lalamove vehicle in the pickup's city that can take the goods by weight and size, from motorcycle to truck, in the market's currency.
- **Booking.** Places the order for the chosen vehicle, with the pickup and the drop-off, their contacts and the parcels in the remarks. The order gets Lalamove's order number, its tracking page and the price.
- **A pickup time.** Book for now, or in Pallet pick a time for a scheduled pickup.
- **Cancelling.** Cancel with Lalamove while it looks for a driver and shortly after one accepted.
- **Live tracking.** Lalamove's webhooks, signature checked, with a regular check as a safety net. The driver's name, phone and plate show on the order, and the driver's position is passed on.
- **Proof of delivery.** The photo or signature Lalamove collects is kept with the order.
- **Replaced orders.** When Lalamove's support replaces an order, Fleetbase follows the new order number.
- **Test mode.** Use Lalamove's sandbox with test keys before going live.

Lalamove works in Brazil, Hong Kong, Indonesia, Japan, Malaysia, Mexico, the Philippines, Saudi Arabia, Singapore, Taiwan, Thailand, the United Arab Emirates and Vietnam.

## What you need

- Fleetbase 0.10.0 or later.
- A Lalamove API key and secret from the Developers page of Lalamove's Partner Portal, for the market the keys were issued in, and credit in the Lalamove wallet.
- For live updates, the Fleetbase API must be reachable from the internet so Lalamove can deliver webhooks. Without it, orders are followed by asking Lalamove.
- The pickup needs a place on the map and a phone number; the drop-off needs a contact's phone number and an address on the map.

## What is not supported

- Several drop-offs in one order, route optimisation and priority fees.
- Changing an order after it was placed, return pickups, cash on delivery, and paying by anything but the Lalamove wallet.

Lalamove and the Lalamove logo are trademarks of their owner, used here only to name the service this extension connects to. This extension is made by Fleetbase, not by Lalamove.
