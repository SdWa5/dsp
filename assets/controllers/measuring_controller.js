import { t } from '../lib/i18n.js';
import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';

/**
 * The measurement state light in the editor head: red while anything records (take, noise capture, Auto EQ shot,
 * analyzer), green when idle, grey while the board does not answer. Polls /api/measuring once a second.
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
            const { measuring, captures } = await api('measuring', undefined, 'GET');
            this.show(measuring ? 'on' : 'off', measuring ? t("Measuring: keep quiet (%n% capture)", { n: captures.length }) : t("No measurement running"));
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
