import { t } from '../lib/i18n.js';
import BoundController from '../lib/bound_controller.js';
import { getLabels } from '../lib/device.js';

/**
 * The red notice in the footer while the device plays its test tone, with a button that switches it off. It shows on
 * every page and in every browser, also for a tone a measurement plays. The tone's value is bound as tone_mode, where
 * 0 is the analog input.
 */
export default class extends BoundController {
    static targets = ['text'];

    render(value) {
        const on = 0 < (value ?? 0);
        this.element.hidden = !on;
        if (on) {
            this.textTarget.textContent = t("Test tone on: %tone%", { tone: getLabels().TONE_MODES?.[value] ?? String(value) });
        }
    }

    off() {
        this.commit(0);
    }
}
