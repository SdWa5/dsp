import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';
import { clock } from '../lib/event.js';
import { t } from '../lib/i18n.js';
import { readPref, writePref } from '../lib/prefs.js';
import { duration, failures, inputs, takesBody } from '../lib/takes.js';

const DEVICE_PREF = 'takes-device';
/** Below this many takes a set needs a reason, as MeasureSet::REPEATS. */
const REPEATS = 3;

/**
 * The Event page's card "Take sets": takes a set, shows whether its takes agree and flags bad sets.
 */
export default class extends Controller {
    static targets = ['form', 'cal', 'device', 'reason', 'hint', 'result', 'rows', 'button'];

    connect() {
        this.event = null;
        this.running = false;
        this.files = [];
        this.shape();
    }

    /** The log changes with every row, the sets only with the event. */
    changed({ detail: { current } }) {
        if (current !== this.event) {
            this.event = current;
            this.load();
        }
        this.enable();
    }

    async load() {
        try {
            const { sets, devices, device, calibrations } = await api('event/takes', undefined, 'GET');
            this.devices(devices, device);
            if (calibrations.join() !== this.files.join()) {
                this.files = calibrations;
                this.shape();
            }
            this.rowsTarget.replaceChildren(...sets.map((set) => this.row(set)));
        } catch (error) {
            this.resultTarget.textContent = error.message;
        }
    }

    devices(devices, configured) {
        const chosen = this.deviceTarget.value || readPref(DEVICE_PREF, configured);
        this.deviceTarget.replaceChildren(...devices.map(({ id, name }) => new Option(`${name} (${id})`, id)));
        this.deviceTarget.value = devices.some(({ id }) => id === chosen) ? chosen : configured;
    }

    remember() {
        writePref(DEVICE_PREF, this.deviceTarget.value);
    }

    /** What follows from the fields: a calibration file per mic, the reason and the duration. */
    shape() {
        const { mics, repeats, seconds } = this.formTarget.elements;
        const chosen = this.calibrations();
        this.calTarget.replaceChildren(...inputs(mics.value).filter(Number.isInteger).map((input) => {
            const label = document.createElement('label');
            const select = document.createElement('select');
            select.dataset.input = input;
            select.append(new Option('–', ''), ...this.files.map((file) => new Option(file)));
            select.value = this.files.includes(chosen[input]) ? chosen[input] : '';
            label.append(t("Calibration IN%input%", { input }), ' ', select);

            return label;
        }));
        this.reasonTarget.required = Number(repeats.value) < REPEATS;
        this.hintTarget.textContent = t("%count% take(s) of %seconds% s take ca. %duration% plus the countdown.", { count: repeats.value, seconds: seconds.value, duration: this.duration(Number(repeats.value), Number(seconds.value)) });
    }

    calibrations() {
        return Object.fromEntries([...this.calTarget.querySelectorAll('select')].map((select) => [select.dataset.input, select.value]));
    }

    duration(repeats, seconds) {
        const total = duration(repeats, seconds);

        return `${Math.floor(total / 60)} min ${total % 60} s`;
    }

    async start(event) {
        event.preventDefault();
        const body = this.body();
        if (this.confirm(body)) {
            await this.run(t("Taking the set…"), () => api('event/takes', body));
        }
    }

    /** What the fields ask for; the card Mics uses it too. */
    body() {
        return takesBody(Object.fromEntries(new FormData(this.formTarget)), this.calibrations());
    }

    confirm(body) {
        const outputs = '' === body.outputs ? t("every output as set") : body.outputs;

        return window.confirm(t("Play %signal% on %outputs% at %trim% dB, %repeats% × %seconds% s, ca. %duration% plus the countdown?", { signal: body.signal, outputs, trim: body.trim, repeats: body.repeats, seconds: body.seconds, duration: this.duration(body.repeats, body.seconds) }));
    }

    async flag({ params: { set, flag } }) {
        const note = window.prompt('bad' === flag ? t("Why is %set% bad?", { set }) : t("Why does %set% count again?", { set }));
        if (null !== note) {
            await this.run('…', () => api('event/takes/flag', { set, flag: 'bad' === flag ? flag : null, note, time: clock() }));
        }
    }

    async run(text, call) {
        this.running = true;
        this.enable();
        this.resultTarget.textContent = text;
        try {
            const { set, log_error: logError } = await call();
            const lines = [`${set.set}: ${this.verdict(set)}`, ...set.warnings];
            if (undefined !== logError) {
                lines.push(t("The event log failed: %error%", { error: logError }));
            }
            this.resultTarget.textContent = lines.join('\n');
        } catch (error) {
            this.resultTarget.textContent = error.message;
        } finally {
            this.running = false;
            this.enable();
        }
        await this.load();
        window.dispatchEvent(new CustomEvent('event:logged'));
    }

    enable() {
        this.buttonTargets.forEach((button) => { button.disabled = this.running || null === this.event; });
    }

    verdict(set) {
        if (undefined !== set.error) {
            return t("ended early: %error%", { error: set.error });
        }
        if (null === set.agreement) {
            return t("not compared");
        }
        return set.agreement.accepted ? t("accepted") : t("not accepted: %mics%, repeat under a new name", { mics: failures(set).join(', ') });
    }

    row(set) {
        const tr = document.createElement('tr');
        const bad = 'bad' === set.flag;
        const verdict = this.verdict(set);
        for (const text of [set.set, `${set.takes.length} × ${set.seconds ?? '?'} s`, bad ? `${t("bad")}; ${verdict}` : verdict, set.note]) {
            const td = document.createElement('td');
            td.textContent = text;
            tr.append(td);
        }
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = bad ? t("Unflag") : t("Flag as bad");
        button.dataset.takesTarget = 'button';
        button.dataset.action = 'takes#flag';
        button.dataset.takesSetParam = set.set;
        button.dataset.takesFlagParam = bad ? 'none' : 'bad';
        button.disabled = this.running;
        const td = document.createElement('td');
        td.append(button);
        tr.append(td);

        return tr;
    }
}
