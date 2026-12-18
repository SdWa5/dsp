import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';
import { describeMeasuring } from '../lib/measuring.js';

/**
 * The measurement state light in the editor head: red while a test signal plays or a take records (take, noise
 * capture, Auto EQ shot, tuning shot, measure), amber while only the realtime analyzer's live capture holds the
 * interface (describeMeasuring()), green when idle, grey while the board does not answer. Polls /api/measuring once
 * a second and passes on what a cut-off measurement left behind (restore_controller.js) and the countdown before a
 * take with the take itself (countdownoverlay_controller.js), so the overlay needs no poller of its own.
 */
export default class extends Controller {
    connect() {
        this.poll();
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    async poll() {
        try {
            const status = await api('measuring', undefined, 'GET');
            const { state, text } = describeMeasuring(status);
            this.show(state, text);
            this.dispatch('restore', { detail: { time: status.restore } });
            this.dispatch('countdown', { detail: { countdown: status.countdown ?? null } });
        } catch (error) {
            this.show('unknown', error.message);
        }
        this.timer = setTimeout(() => this.poll(), 1000);
    }

    show(state, text) {
        this.element.dataset.state = state;
        this.element.title = text;
        this.element.setAttribute('aria-label', text);
    }
}
