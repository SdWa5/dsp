import { t } from '../lib/i18n.js';
import { Controller } from '@hotwired/stimulus';
import { api, reportError } from '../lib/device.js';

/**
 * The red notice in the footer, on every page, after a measurement that was cut off (closed terminal, kill, power cut): its test tone and the mutes of
 * its solo may still be on. The button puts the device back.
 */
export default class extends Controller {
    static targets = ['text', 'button'];

    show({ detail: { time } }) {
        this.time = time;
        this.element.hidden = null == time;
        if (null != time) {
            const started = new Date(time);
            this.textTarget.textContent = t("The measurement of %time% was cut off. Its test tone and mutes may still be on.", {
                time: Number.isNaN(started.getTime()) ? '?' : started.toLocaleString(),
            });
        }
    }

    async restore() {
        this.buttonTarget.disabled = true;
        try {
            await api('measuring/restore', { time: this.time });
            this.element.hidden = true;
        } catch (error) {
            reportError(error.message);
        } finally {
            this.buttonTarget.disabled = false;
        }
    }
}
