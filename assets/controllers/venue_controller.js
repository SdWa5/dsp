import { Controller } from '@hotwired/stimulus';
import { calibrationFields, chosenCalibrations } from '../lib/calibration.js';
import { api } from '../lib/device.js';
import { clock } from '../lib/event.js';
import { t } from '../lib/i18n.js';
import { HALL_PAIRS, pairs, preferred, referenceSession, SAME_PAIRS, venueBody, venueTable } from '../lib/venue.js';

/**
 * The Event page's card "Venue against reference": the band levels of a set of the open event beside those of a set in
 * the hall, or of the event itself before a change, and the reference as a target for the tuning.
 */
export default class extends Controller {
    static targets = ['form', 'cal', 'head', 'rows', 'result', 'button'];

    initialize() {
        this.event = null;
        this.files = [];
        this.running = false;
    }

    /** The open event with its sessions; also after every logged step, since a take set logs itself. */
    async changed({ detail: { current, sessions } }) {
        const { session } = this.formTarget.elements;
        const former = current === this.event ? session.value : '';
        this.event = current;
        session.replaceChildren(...sessions.map((name) => new Option(name, name)));
        session.value = sessions.includes(former) ? former : referenceSession(sessions, current);
        this.enable();
        if (null !== current) {
            await this.load(former !== session.value);
        }
    }

    /** Another session of the reference: its sets and the pairs that belong to it. */
    async sessionChanged() {
        await this.load(true);
    }

    async load(other) {
        const { session, set, ref_set: refSet, compare, compare_ref_set: compareRefSet, pairs: pairing } = this.formTarget.elements;
        const reference = session.value;
        try {
            const [own, their] = await Promise.all(['', reference].map((name) => api(`event/venue?session=${encodeURIComponent(name)}`, undefined, 'GET')));
            if (reference !== session.value) {
                return; // chosen again meanwhile, that call fills the form
            }
            this.files = own.calibrations;
            this.fill(set, own.sets, ['stack-after', 'stack-before']);
            this.fill(refSet, own.sets, ['top-l', 'top-r'], true);
            this.fill(compare, their.sets, reference === this.event ? ['stack-before'] : ['stack-final']);
            this.fill(compareRefSet, their.sets, reference === this.event ? ['top-l', 'top-r'] : ['tec-1-final'], true);
            if (other) {
                pairing.value = reference === this.event ? SAME_PAIRS : HALL_PAIRS;
            }
            this.shape();
        } catch (error) {
            this.resultTarget.textContent = error.message;
        }
    }

    /** The sets to choose from. A choice stays while its set exists. */
    fill(select, names, wanted, optional = false) {
        const former = select.value;
        select.replaceChildren(...(optional ? [new Option(t("The set itself"), '')] : []), ...names.map((name) => new Option(name, name)));
        select.value = names.includes(former) ? former : preferred(names, wanted);
        if (-1 === select.selectedIndex) {
            select.selectedIndex = 0;
        }
    }

    shape() {
        calibrationFields(this.calTarget, Object.keys(pairs(this.formTarget.elements.pairs.value)).map(Number), this.files.map((file) => [file, file]), (input) => t("Calibration IN%input%", { input }));
    }

    body() {
        return venueBody(Object.fromEntries(new FormData(this.formTarget)), chosenCalibrations(this.calTarget));
    }

    async compare(event) {
        event.preventDefault();
        await this.run(async () => {
            const data = await api('event/venue', this.body());
            const { head, rows } = venueTable(data);
            this.headTarget.replaceChildren(this.row('th', head));
            this.rowsTarget.replaceChildren(...rows.map((cells) => this.row('td', cells)));

            return [...data.warnings, t("Differences are event minus reference in dB, with both levels in brackets. RMS from 40 Hz to 16 kHz: %rms% dB.", { rms: data.rms?.toFixed(1) ?? '–' })];
        });
    }

    async target() {
        const { session, compare, compare_ref_set, cal } = this.body();
        await this.run(async () => {
            const { target, log_error: logError } = await api('event/venue/target', { session, compare, compare_ref_set, cal, name: this.formTarget.elements.name.value.trim(), time: clock() });
            window.dispatchEvent(new CustomEvent('event:logged'));

            return [t("%file% is written. The Tuning page offers it as target.", { file: target }), ...(undefined === logError ? [] : [t("The event log failed: %error%", { error: logError })])];
        });
    }

    async run(call) {
        this.running = true;
        this.enable();
        this.resultTarget.textContent = '…';
        try {
            this.resultTarget.textContent = (await call()).join('\n');
        } catch (error) {
            this.resultTarget.textContent = error.message;
        } finally {
            this.running = false;
            this.enable();
        }
    }

    enable() {
        this.buttonTargets.forEach((button) => { button.disabled = this.running || null === this.event; });
    }

    row(tag, values) {
        const tr = document.createElement('tr');
        tr.append(...values.map((value) => Object.assign(document.createElement(tag), { textContent: value })));

        return tr;
    }
}
