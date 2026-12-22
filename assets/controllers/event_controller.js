import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';
import { slug } from '../lib/event.js';
import { t } from '../lib/i18n.js';

/**
 * The Event page's first card: opens an event or creates one. It hands the answer of GET /api/event to the other cards
 * with the window event "event:changed", and reads it again on "event:logged", when another page logged something.
 */
export default class extends Controller {
    static targets = ['session', 'name', 'status', 'open'];

    connect() {
        this.load();
    }

    async load() {
        await this.run(() => api('event', undefined, 'GET'));
    }

    async open(event) {
        event.preventDefault();
        const chosen = this.sessionTarget.value || slug(this.nameTarget.value);
        if ('' === chosen) {
            this.statusTarget.textContent = t("Choose an event or enter a name.");
            return;
        }
        await this.run(() => api('event/open', { slug: chosen }));
    }

    async run(call) {
        this.openTarget.disabled = true;
        try {
            const data = await call();
            this.show(data);
            window.dispatchEvent(new CustomEvent('event:changed', { detail: data }));
        } catch (error) {
            this.statusTarget.textContent = error.message;
        } finally {
            this.openTarget.disabled = false;
        }
    }

    show({ current, sessions }) {
        const [created] = this.sessionTarget.options;
        this.sessionTarget.replaceChildren(created, ...sessions.map((name) => new Option(name, name)));
        this.sessionTarget.value = current ?? '';
        this.changed();
        this.statusTarget.textContent = null === current ? t("No event is open.") : t("Open: %name%", { name: current });
    }

    /** A chosen event needs no name. */
    changed() {
        this.nameTarget.disabled = '' !== this.sessionTarget.value;
    }
}
