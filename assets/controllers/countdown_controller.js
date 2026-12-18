import { t } from '../lib/i18n.js';
import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';
import { formValues, settingsBody } from '../lib/countdown.js';

/**
 * The countdown card: the countdown before every take or run, its chimes, the end chimes and the overlay, stored on
 * the board (/api/countdown, the same settings as sdwa5-dsp:countdown set). Test plays it once, overlay included.
 * Speech stays disabled while the board has neither espeak-ng nor spd-say.
 */
export default class extends Controller {
    static targets = ['form', 'status', 'speech', 'speechNote', 'test'];

    connect() {
        this.load();
    }

    async load() {
        await this.run(null, async () => this.fill(await api('countdown', undefined, 'GET')));
    }

    async save(event) {
        event.preventDefault();
        await this.run(t("Saving…"), async () => {
            this.fill(await api('countdown', settingsBody(this.fields())));
            this.say(t("Saved."));
        });
    }

    async test() {
        this.testTarget.disabled = true;
        try {
            await this.run(t("Playing the countdown…"), async () => {
                await api('countdown', settingsBody(this.fields()));
                const data = await api('countdown/test');
                this.say((data.log ?? []).join(' '));
            });
        } finally {
            this.testTarget.disabled = false;
        }
    }

    fill(data) {
        const form = this.formTarget.elements;
        for (const [name, value] of Object.entries(formValues(data.settings))) {
            const field = form.namedItem(name);
            if (!field) {
                continue;
            }
            if ('checkbox' === field.type) {
                field.checked = value;
            } else {
                field.value = value;
            }
        }
        this.speechTarget.disabled = !data.speech;
        this.speechNoteTarget.hidden = Boolean(data.speech);
    }

    fields() {
        const fields = {};
        for (const field of this.formTarget.elements) {
            if (field.name) {
                fields[field.name] = 'checkbox' === field.type ? field.checked : field.value;
            }
        }

        return fields;
    }

    async run(text, action) {
        this.say(text);
        try {
            await action();
        } catch (error) {
            this.say(error.message, true);
        }
    }

    say(text, error = false) {
        this.statusTarget.hidden = !text;
        this.statusTarget.textContent = text ?? '';
        this.statusTarget.classList.toggle('is-error', error);
    }
}
