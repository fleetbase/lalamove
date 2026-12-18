import Component from '@glimmer/component';
import { action } from '@ember/object';

/**
 * Lalamove's own choice above the rates when an order ships: when the driver should come. Empty means now.
 * `@with.set('schedule_at', …)` reaches the driver as `ShipmentRequest::$options['schedule_at']`, and Pallet asks for
 * the rates again, because Lalamove prices a scheduled order differently.
 */
export default class LalamoveShipOptionsComponent extends Component {
    get scheduleAt() {
        return this.args.with?.options?.schedule_at ?? '';
    }

    /** The earliest time the field takes: Lalamove needs a little notice for a scheduled order. */
    get earliest() {
        const soon = new Date(Date.now() + 30 * 60 * 1000);
        const pad = (number) => String(number).padStart(2, '0');
        return `${soon.getFullYear()}-${pad(soon.getMonth() + 1)}-${pad(soon.getDate())}T${pad(soon.getHours())}:${pad(soon.getMinutes())}`;
    }

    @action setScheduleAt(event) {
        // the warehouse's own clock time, as typed: the server reads it in the warehouse's timezone
        this.args.with?.set?.('schedule_at', event.target.value ? event.target.value.replace('T', ' ') : null);
    }

    @action clear() {
        this.args.with?.set?.('schedule_at', null);
    }
}
