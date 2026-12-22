import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';
import { clock } from '../lib/event.js';
import { t } from '../lib/i18n.js';
import { matchBody } from '../lib/takes.js';

/**
 * The Event page's card "Mics": the tap check of the inputs and the matching of the mics. Inputs, interface and length
 * come from the card "Take sets", so that both cards record the same way.
 */
export default class extends Controller {
    static targets = ['seconds', 'set', 'relative', 'checked', 'matched', 'result', 'files', 'button'];
    static outlets = ['takes'];

    initialize() {
        this.event = null;
        this.running = false;
    }

    changed({ detail: { current } }) {
        if (current !== this.event) {
            this.event = current;
            this.files();
        }
        this.enable();
    }

    async files() {
        try {
            const { files } = await api('event/mics', undefined, 'GET');
            this.filesTarget.textContent = 0 === files.length ? '' : t("Calibration files to use: %files%", { files: files.join(', ') });
        } catch (error) {
            this.resultTarget.textContent = error.message;
        }
    }

    async check() {
        const { mics, reference_input, device } = this.takesOutlet.body();
        this.checkedTarget.replaceChildren();
        await this.run(t("Recording: tap %mics% now, one after the other.", { mics: mics.map((mic) => `IN${mic}`).join(', ') }), async () => {
            const data = await api('event/mics/check', { mics, reference_input, device, seconds: Number(this.secondsTarget.value), time: clock() });
            this.checkedTarget.replaceChildren(...data.inputs.map(({ input, peak_db, peak_at, problem }) => this.row([null === problem ? '✓' : '✗', `IN${input}`, `${peak_db.toFixed(1)} dBFS`, `${peak_at.toFixed(1)} s`, problem ?? ''])));

            return [`${data.take}: ${data.ok ? t("The mics are on their inputs.") : t("The mic check failed.")}`, data.log_error];
        });
    }

    async take() {
        const body = matchBody(this.takesOutlet.body(), this.setTarget.value);
        if (this.takesOutlet.confirm(body)) {
            await this.run(t("Taking the set…"), async () => {
                const { set, log_error: logError } = await api('event/takes', body);

                return [[`${set.set}: ${this.takesOutlet.verdict(set)}`, ...set.warnings].join('\n'), logError];
            });
        }
    }

    async match() {
        this.matchedTarget.replaceChildren();
        await this.run('…', async () => {
            const { accepted, mics, files, log_error: logError } = await api('event/mics/match', { set: this.setTarget.value.trim(), relative: Number(this.relativeTarget.value), time: clock() });
            this.matchedTarget.replaceChildren(...Object.entries(mics).map(([input, mic]) => this.row([
                mic.accepted ? '✓' : '✗',
                `IN${input}`,
                mic.problem ?? `${mic.spread.toFixed(2)} dB @ ${mic.band}`,
                [mic.points.at(0), mic.points.at(-1)].filter((point) => undefined !== point).map(({ label, db }) => `${label} ${db.toFixed(2)} dB`).join(' … '),
                mic.left_out.join(', '),
            ])));
            await this.files();

            return [accepted ? t("Matched. Use %files%.", { files: Object.values(files).join(', ') }) : t("The takes do not agree. Place the capsules again and take a set under a new name."), logError];
        });
    }

    async run(text, call) {
        this.running = true;
        this.enable();
        this.resultTarget.textContent = text;
        try {
            const [result, logError] = await call();
            this.resultTarget.textContent = undefined === logError ? result : `${result}\n${t("The event log failed: %error%", { error: logError })}`;
        } catch (error) {
            this.resultTarget.textContent = error.message;
        } finally {
            this.running = false;
            this.enable();
        }
        await this.takesOutlet.load();
        window.dispatchEvent(new CustomEvent('event:logged'));
    }

    enable() {
        this.buttonTargets.forEach((button) => { button.disabled = this.running || null === this.event; });
    }

    row(values) {
        const tr = document.createElement('tr');
        for (const value of values) {
            const td = document.createElement('td');
            td.textContent = value;
            tr.append(td);
        }

        return tr;
    }
}
