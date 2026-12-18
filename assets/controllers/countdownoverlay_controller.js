import { Controller } from '@hotwired/stimulus';
import { api, reportError } from '../lib/device.js';
import { overlayView, vibration } from '../lib/countdown.js';

const TICK_MS = 200;

/**
 * The full-width overlay of every editor page while a countdown before a take runs, while the take records and for a
 * few seconds after it (overlayView()). It gets the run from the state light's poll of /api/measuring
 * (measuring_controller.js) and counts on locally between two polls. Cancel stops the run through
 * POST /api/countdown/cancel: the countdown before the take plays, or the take the way Ctrl+C stops it.
 */
export default class extends Controller {
    static targets = ['phase', 'seconds', 'name', 'cancel'];

    connect() {
        this.countdown = null;
        this.received = 0;
        this.vibrated = null;
    }

    disconnect() {
        clearInterval(this.ticker);
    }

    update({ detail: { countdown } }) {
        this.countdown = countdown;
        this.received = performance.now();
        if (countdown?.id !== this.id) {
            this.id = countdown?.id;
            this.vibrated = null;
        }
        this.render();
        clearInterval(this.ticker);
        this.ticker = countdown ? setInterval(() => this.render(), TICK_MS) : undefined;
    }

    render() {
        const view = overlayView(this.countdown, (performance.now() - this.received) / 1000);
        this.element.hidden = null === view;
        if (null === view) {
            return;
        }
        this.element.dataset.phase = view.phase;
        this.element.dataset.size = view.size;
        this.phaseTarget.textContent = view.text;
        this.secondsTarget.textContent = null === view.seconds ? '' : String(view.seconds);
        this.secondsTarget.hidden = null === view.seconds;
        this.nameTarget.textContent = view.name;
        this.cancelTarget.hidden = !view.cancellable;
        const pulse = vibration(view, this.vibrated);
        if (null !== pulse) {
            this.vibrated = view.seconds;
            navigator.vibrate?.(pulse);
        }
    }

    async cancel() {
        const id = this.countdown?.id;
        if (!id) {
            return;
        }
        this.cancelTarget.disabled = true;
        try {
            await api('countdown/cancel', { id });
            this.countdown = { ...this.countdown, cancelling: true };
            this.render();
        } catch (error) {
            reportError(error.message);
        } finally {
            this.cancelTarget.disabled = false;
        }
    }
}
