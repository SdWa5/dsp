import { Controller } from '@hotwired/stimulus';
import { api, store } from '../lib/device.js';
import { clock } from '../lib/event.js';
import { t } from '../lib/i18n.js';
import { pairFiles } from '../lib/pair.js';
import { presetSlotInfo } from '../lib/scale.js';

/**
 * The Event page's card "Show pair": saves both processors under the name of the event, offers the files for download and
 * names the slot the 8x8 boots.
 */
export default class extends Controller {
    static targets = ['name', 'suffix', 'files', 'result', 'slot', 'button'];

    initialize() {
        this.event = null;
        this.running = false;
    }

    connect() {
        this.off = store.subscribe(() => this.showSlot());
        this.showSlot();
    }

    disconnect() {
        this.off();
    }

    /** The slot a power cut brings back. */
    showSlot() {
        const number = store.state?.active_preset ?? null;
        this.slotTarget.textContent = null === number ? '–' : presetSlotInfo(store.state, number).text;
    }

    changed({ detail: { current } }) {
        this.event = current;
        this.nameTarget.textContent = current ?? '–';
        this.enable();
        this.files();
    }

    /** The pairs of this event that are on the server. */
    async files() {
        if (null === this.event) {
            this.filesTarget.replaceChildren();
            return;
        }
        try {
            const files = pairFiles(await api('presets', undefined, 'GET'), this.event);
            this.filesTarget.replaceChildren(...files.map((file) => {
                const item = document.createElement('li');
                item.append(Object.assign(document.createElement('a'), { href: `/api/presets/file/${encodeURIComponent(file)}`, download: file, textContent: file }));

                return item;
            }));
        } catch (error) {
            this.resultTarget.textContent = error.message;
        }
    }

    async save(event) {
        event.preventDefault();
        this.running = true;
        this.enable();
        this.resultTarget.textContent = '…';
        try {
            const { matrix, dcx, log_error: logError } = await api('event/pair', { suffix: this.suffixTarget.value.trim(), time: clock() });
            this.resultTarget.textContent = [
                ...[matrix, dcx].map(({ file, sha256 }) => `${file}: sha256 ${sha256}`),
                ...(undefined === logError ? [] : [t("The event log failed: %error%", { error: logError })]),
            ].join('\n');
            window.dispatchEvent(new CustomEvent('event:logged'));
        } catch (error) {
            this.resultTarget.textContent = error.message;
        } finally {
            this.running = false;
            this.enable();
        }
    }

    enable() {
        this.buttonTarget.disabled = this.running || null === this.event;
    }
}
