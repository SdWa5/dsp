import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';

/**
 * The DCX2496 page: reads the device once per click through GET /api/dcx and lists its six outputs. Read only.
 */
export default class extends Controller {
    static targets = ['read', 'status', 'table', 'rows'];

    async read() {
        this.readTarget.disabled = true;
        this.statusTarget.textContent = '…';
        try {
            const { port, sha256, state } = await api('dcx', undefined, 'GET');
            this.rowsTarget.replaceChildren(...Object.entries(state.outputs).map(([n, out]) => this.row(n, out)));
            this.tableTarget.hidden = false;
            this.statusTarget.textContent = `${port} · sha256 ${sha256.slice(0, 12)}`;
        } catch (error) {
            this.statusTarget.textContent = error.message;
        } finally {
            this.readTarget.disabled = false;
        }
    }

    row(n, out) {
        const sign = out.gain > 0 ? '+' : '';
        const cells = [
            `Out${n}`,
            out.source,
            `${sign}${out.gain.toFixed(1)} dB`,
            out.mute ? '✓' : '',
            out.polarity,
            `${out.delay_ms.toFixed(3)} ms`,
            `${out.highpass_filter} ${out.highpass_frequency} Hz`,
            `${out.lowpass_filter} ${out.lowpass_frequency} Hz`,
            `${out.eq_on ? 'on' : 'off'} × ${out.eq_number}`,
        ];
        const tr = document.createElement('tr');
        for (const text of cells) {
            const td = document.createElement('td');
            td.textContent = text;
            tr.append(td);
        }

        return tr;
    }
}
