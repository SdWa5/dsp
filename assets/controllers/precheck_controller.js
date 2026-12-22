import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';
import { clock } from '../lib/event.js';
import { t } from '../lib/i18n.js';

const MARKS = new Map([[true, '✓'], [false, '✗'], [null, '–']]);

/**
 * The Event page's card "Pre-event check": runs the read-only checks and shows one row per line.
 */
export default class extends Controller {
    static targets = ['matrix', 'dcx', 'version', 'rows', 'result', 'button'];

    connect() {
        this.presets();
    }

    async presets() {
        try {
            const { matrix, dcx } = await api('presets', undefined, 'GET');
            this.matrixTarget.replaceChildren(...matrix.map((name) => new Option(name)));
            this.dcxTarget.replaceChildren(...dcx.map((name) => new Option(name)));
        } catch (error) {
            this.resultTarget.textContent = error.message;
        }
    }

    async run(event) {
        event.preventDefault();
        this.buttonTarget.disabled = true;
        this.rowsTarget.replaceChildren();
        this.resultTarget.textContent = '…';
        try {
            const { lines, log_error: logError } = await api('event/check', {
                matrix: this.matrixTarget.value,
                dcx: this.dcxTarget.value,
                version: this.versionTarget.value.trim(),
                time: Math.floor(Date.now() / 1000),
                clock: clock(),
            });
            this.rowsTarget.replaceChildren(...lines.map((line) => this.row(line)));
            const failed = lines.filter(({ ok }) => false === ok).length;
            const summary = 0 === failed ? t("The check passed.") : t("%count% line(s) failed.", { count: failed });
            this.resultTarget.textContent = undefined === logError ? summary : `${summary} ${t("The event log failed: %error%", { error: logError })}`;
            window.dispatchEvent(new CustomEvent('event:logged'));
        } catch (error) {
            this.resultTarget.textContent = error.message;
        } finally {
            this.buttonTarget.disabled = false;
        }
    }

    row({ key, ok, text }) {
        const tr = document.createElement('tr');
        const hint = 'restore' === key && false === ok ? ` ${t("The red notice at the bottom of the page puts it back.")}` : '';
        for (const value of [MARKS.get(ok), text + hint]) {
            const td = document.createElement('td');
            td.textContent = value;
            tr.append(td);
        }

        return tr;
    }
}
