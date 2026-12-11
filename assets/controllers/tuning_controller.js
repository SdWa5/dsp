import { t } from '../lib/i18n.js';
import { Controller } from '@hotwired/stimulus';
import { api, getLabels, history } from '../lib/device.js';
import { drawGrid, Plot, prepare } from '../lib/eq.js';
import { describeSetting } from '../lib/history.js';
import { centred, changeRows, editor, emptyLive, foldLive, groupText, liveText, plotSeries, proposeBody, PROPOSE_STEPS, shownChanges, verdict } from '../lib/tuning.js';

const POLL_MS = 500;
const SPECTRUM = [['mic', '#ffee58'], ['ref', '#9e9e9e']];
const legend = (key) => ({
    a: t("Group A"), b: t("Group B"), base: t("Without the step's bands"), before: t("Before"), predicted: t("Predicted"),
    verified: t("Verified"), mic: t("Mic"), ref: t("Reference"),
})[key] ?? key;

/**
 * The tuning wizard page. Every action is one call to /api/tuning, the same session as sdwa5-dsp:tune. While a
 * measuring call blocks, the page polls /api/tuning/live and draws the mic spectrum and every analysed shot.
 */
export default class extends Controller {
    static targets = ['status', 'warnings', 'setup', 'devices', 'laptopOnly', 'deviceOnly', 'session', 'summary', 'stepForm',
        'groupField', 'groupSelect', 'busyOff', 'live', 'plot', 'legend', 'table', 'tableHead', 'tableBody', 'proposalCard',
        'proposalStep', 'proposalSummary', 'changes', 'verifyStats', 'apply', 'verify', 'reset'];

    connect() {
        this.session = null;
        this.busy = false;
        this.view = emptyLive();
        this.resize = new ResizeObserver(() => this.draw());
        this.resize.observe(this.plotTarget);
        this.load();
    }

    disconnect() {
        this.resize?.disconnect();
        clearInterval(this.poller);
    }

    // --- actions --------------------------------------------------------------------------------

    async load() {
        await this.run(null, async () => {
            const data = await api('tuning', undefined, 'GET');
            this.view = { ...emptyLive(), seq: data.live };
            this.fillDevices(data.devices ?? [], data.device);
            this.show(data.session);
        });
    }

    rigChanged() {
        const device = 'device' === this.setupTarget.querySelector('[name=rig]').value;
        this.laptopOnlyTargets.forEach((el) => { el.hidden = device; });
        this.deviceOnlyTargets.forEach((el) => { el.hidden = !device; });
    }

    stepChanged() {
        const fields = PROPOSE_STEPS[this.stepFormTarget.elements.step.value] ?? [];
        this.groupFieldTargets.forEach((el) => { el.hidden = !fields.includes(el.dataset.field); });
    }

    async start(event) {
        event.preventDefault();
        const form = event.target.elements;
        const groups = {};
        for (const pair of form.groups.value.trim().split(/\s+/)) {
            const [name, outputs] = pair.split(':');
            groups[name] = outputs;
        }
        const rig = { rig: form.rig.value, capture: form.capture.value, mic_channel: Number(form.mic_channel.value) };
        if ('device' === rig.rig) {
            Object.assign(rig, { reference_output: form.reference_output.value, reference_input: Number(form.reference_input.value), trim: Number(form.trim.value) });
        } else {
            rig.playback = form.playback.value;
            rig.map = Object.fromEntries(form.map.value.split(',').map((p) => p.split(':')).map(([o, c]) => [o.trim(), Number(c)]));
        }
        const bands = form.bands.value.split(',').map(Number);
        await this.call(t("Taking the backup…"), 'tuning/start', { rig, groups, bands, target: form.target.value });
    }

    async check() {
        const data = await this.measure(t("Checking every output…"), 'tuning/check', {});
        if (data) {
            this.showTable([t("Output"), t("RMS"), t("Coherent"), t("Polarity"), t("Delay"), t("SNR"), t("Flags")], data.rows.map((r) => [
                r.output, `${r.rms.toFixed(1)} dBFS`, r.coherent, r.polarity, null === r.delayMs ? '–' : `${r.delayMs.toFixed(2)} ms`, null == r.snr ? '–' : `${r.snr.toFixed(1)} dB`, r.flags.join(', ') || '–',
            ]));
        }
    }

    async gains() {
        const data = await this.call(null, 'tuning/gains', undefined, 'GET');
        if (data) {
            this.showTable([t("Group"), t("Output"), t("Gain")], Object.entries(data.gains).flatMap(([group, outputs]) => Object.entries(outputs).map(([output, db]) => [group, output, `${db > 0 ? '+' : ''}${db.toFixed(1)} dB`])));
        }
    }

    async propose(event = null) {
        event?.preventDefault();
        const form = this.stepFormTarget.elements;
        const step = form.step.value;
        const { body, error } = proposeBody(step, { group: form.group.value, a: form.a.value, b: form.b.value, offset: form.offset.value });
        if (error) {
            this.say(error, true);
            return;
        }
        const previous = this.proposalStep;
        this.proposalStep = step;
        if (!await this.measure(t("Measuring for %step%…", { step }), `tuning/propose/${step}`, body)) {
            this.proposalStep = previous;
            this.render();
        }
    }

    async apply() {
        const step = this.proposalStep;
        const proposal = this.session?.steps?.[step]?.proposal;
        if (!proposal || !window.confirm(t("Write %count% setting(s) of step %step%? Revert all changes undoes them.", { count: proposal.changes.length, step }))) {
            return;
        }
        const paths = proposal.changes.map((c) => c.path);
        await this.run(t("Writing…"), async () => {
            const data = await history.run(`Apply tuning ${step}`, () => api('tuning/apply', { step }), { paths });
            this.show((data ?? await api('tuning', undefined, 'GET')).session);
        });
    }

    /**
     * Posts every To value that differs from the proposal. A field whose text is untouched keeps its current
     * value, so rounding in the shown text never turns into an edit.
     */
    async edit() {
        const step = this.proposalStep;
        const proposal = this.session?.steps?.[step]?.proposal;
        if (!proposal) {
            return;
        }
        const proposed = Object.fromEntries((proposal.proposed?.changes ?? proposal.changes).map((c) => [c.path, c.after]));
        const values = {};
        for (const field of this.changesTarget.querySelectorAll('[data-path]')) {
            const path = field.dataset.path;
            let value = JSON.parse(field.dataset.current);
            if ('SELECT' === field.tagName) {
                value = JSON.parse(field.value);
            } else if (field.value !== field.dataset.text) {
                value = editor(path, getLabels()).parse(field.value);
            }
            if (null === value) {
                this.say(t("%value% is no valid value for %setting%.", { value: field.value, setting: describeSetting(path) }), true);
                return;
            }
            if (JSON.stringify(value) !== JSON.stringify(proposed[path])) {
                values[path] = value;
            }
        }
        await this.call(t("Predicting anew…"), 'tuning/edit', { step, values });
    }

    async resetEdit() {
        await this.call(t("Predicting anew…"), 'tuning/edit', { step: this.proposalStep, values: {} });
    }

    async verify() {
        await this.measure(t("Measuring again…"), 'tuning/verify', { step: this.proposalStep });
    }

    async revert() {
        const touched = this.session?.touched ?? [];
        if (0 === touched.length) {
            this.say(t("Nothing to revert."));
            return;
        }
        if (window.confirm(t("Write the backup values of %count% setting(s) back?", { count: touched.length }))) {
            await this.run(t("Reverting…"), async () => {
                const data = await history.run('Revert tuning', () => api('tuning/revert'), { paths: touched });
                this.show((data ?? await api('tuning', undefined, 'GET')).session);
            });
        }
    }

    async discard() {
        if (window.confirm(t("End the tuning session? The takes and the backup stay on the server."))) {
            await this.call(t("Ending the session…"), 'tuning/discard');
        }
    }

    // --- calls ----------------------------------------------------------------------------------

    /** A call that answers with the session. Returns the answer, or null when it failed. */
    async call(message, path, body = undefined, method = 'POST') {
        let data = null;
        await this.run(message, async () => {
            data = await api(path, 'GET' === method ? undefined : body ?? {}, method);
            if (undefined !== data.session) {
                this.show(data.session);
            }
        });
        return data;
    }

    /** A call that records: the live panel polls meanwhile, and the history waits. */
    async measure(message, path, body) {
        this.poller = setInterval(() => this.poll(), POLL_MS);
        history.suspended = true;
        history.history.notify();
        try {
            return await this.call(message, path, body);
        } finally {
            clearInterval(this.poller);
            history.suspended = false;
            history.history.notify();
            await this.poll();
        }
    }

    async poll() {
        try {
            const data = await api(`tuning/live?since=${this.view.seq}`, undefined, 'GET');
            this.view = foldLive(this.view, data.events);
            this.liveTarget.textContent = liveText(this.view);
            if (!this.session?.steps?.[this.proposalStep]?.proposal || this.busy) {
                this.draw();
            }
        } catch {
            // The next poll tries again
        }
    }

    async run(message, work) {
        if (this.busy) {
            return false;
        }
        this.busy = true;
        this.element.classList.add('is-busy');
        this.render();
        if (null !== message) {
            this.say(message);
        }
        try {
            await work();
            if (null !== message) {
                this.say('');
            }
            return true;
        } catch (error) {
            this.say(error.message, true);
            return false;
        } finally {
            this.busy = false;
            this.element.classList.remove('is-busy');
            this.render();
            this.draw();
        }
    }

    say(message, error = false) {
        this.statusTarget.textContent = message;
        this.statusTarget.classList.toggle('is-error', error);
        this.statusTarget.hidden = '' === message;
    }

    // --- display --------------------------------------------------------------------------------

    show(session) {
        this.session = session ?? null;
        // The step proposed last on this page, else the last one of the session, for example after a reload
        const proposed = Object.keys(this.session?.steps ?? {}).filter((k) => this.session.steps[k].proposal);
        if (!proposed.includes(this.proposalStep)) {
            this.proposalStep = proposed.at(-1) ?? null;
        }
        this.render();
        this.draw();
    }

    render() {
        const active = null !== this.session;
        this.setupTarget.hidden = active;
        this.sessionTarget.hidden = !active;
        this.busyOffTargets.forEach((el) => { el.disabled = this.busy; });
        if (!active) {
            this.proposalCardTarget.hidden = true;
            return;
        }
        this.summaryTarget.textContent = `${groupText(this.session)} · ${this.session.rig.rig}`;
        const rig = JSON.stringify(this.session.rig);
        if (rig !== this.rigSent) {
            // The analyzer inside the wizard takes the session's capture, mic and reference
            this.rigSent = rig;
            window.dispatchEvent(new CustomEvent('tuning:rig', { detail: this.session.rig }));
        }
        const names = Object.keys(this.session.groups);
        for (const select of this.groupSelectTargets) {
            if (select.options.length !== names.length) {
                select.replaceChildren(...names.map((n) => new Option(n, n)));
            }
        }
        if (names.length > 1 && this.stepFormTarget.elements.a.value === this.stepFormTarget.elements.b.value) {
            this.stepFormTarget.elements.b.value = names[1];
        }
        this.stepChanged();
        const step = this.session.steps?.[this.proposalStep];
        const proposal = step?.proposal;
        this.proposalCardTarget.hidden = !proposal;
        if (!proposal) {
            return;
        }
        this.proposalStepTarget.textContent = this.proposalStep;
        this.proposalSummaryTarget.textContent = proposal.summary ?? '';
        this.warningsTarget.replaceChildren(...(proposal.warnings ?? []).map((text) => Object.assign(document.createElement('li'), { textContent: text })));
        const shown = shownChanges(proposal, Boolean(step.applied));
        const rows = changeRows(shown, getLabels(), step.applied ?? null, proposal.edited ?? []);
        // Before apply the To column takes corrections, which predict anew
        const editable = !this.busy && !step.applied;
        this.changesTarget.replaceChildren(...(0 === rows.length
            ? [this.row([t("Nothing to change."), '', '', ''])]
            : rows.map((r, i) => {
                const row = this.row([r.setting, r.from, editable ? '' : r.to, null === r.read ? '' : `${r.read}${r.differs ? ' ⚠' : ''}`]);
                if (editable) {
                    row.cells[2].replaceChildren(this.field(shown[i], r.setting));
                }
                row.cells[2].classList.toggle('is-edited', r.edited);
                return row;
            })));
        this.applyTarget.disabled = this.busy || 0 === proposal.changes.length || Boolean(step.applied);
        this.resetTarget.hidden = 0 === (proposal.edited ?? []).length || Boolean(step.applied);
        this.resetTarget.disabled = this.busy;
        this.verifyTarget.disabled = this.busy;
        const verify = step.verify;
        this.verifyStatsTarget.textContent = verify
            ? [t("Measured against the prediction: %max% dB max, %rms% dB RMS deviation after an offset of %offset% dB.", { max: verify.max, rms: verify.rms, offset: verify.offset }), verdict(verify)].filter(Boolean).join(' ')
            : '';
    }

    fillDevices(devices, selected) {
        if (devices.length > 0) {
            this.devicesTarget.replaceChildren(...devices.map((d) => new Option(`${d.name} (${d.id})`, d.id)));
            if (devices.some((d) => d.id === selected)) {
                this.devicesTarget.value = selected;
            }
        }
    }

    showTable(head, rows) {
        this.tableTarget.hidden = false;
        this.tableHeadTarget.replaceChildren(...head.map((text) => Object.assign(document.createElement('th'), { textContent: text })));
        this.tableBodyTarget.replaceChildren(...rows.map((cells) => this.row(cells)));
    }

    /** The To cell of a change before apply: a choice or a text field, which edit() reads back. */
    field(change, setting) {
        const how = editor(change.path, getLabels());
        let field;
        if (how.options) {
            field = document.createElement('select');
            field.append(...how.options.map(([raw, label]) => new Option(label, JSON.stringify(raw), false, JSON.stringify(raw) === JSON.stringify(change.after))));
        } else {
            field = Object.assign(document.createElement('input'), { type: 'text', value: how.text(change.after) });
        }
        Object.assign(field.dataset, { path: change.path, current: JSON.stringify(change.after), text: field.value, action: 'change->tuning#edit' });
        field.setAttribute('aria-label', setting);
        return field;
    }

    row(cells) {
        const row = document.createElement('tr');
        row.append(...cells.map((text) => Object.assign(document.createElement('td'), { textContent: String(text) })));
        return row;
    }

    /** While measuring: the live spectrum and the analysed shots. Otherwise: the curves of the proposal. */
    draw() {
        const canvas = prepare(this.plotTarget);
        if (null === canvas) {
            return;
        }
        const { g, width, height } = canvas;
        const plot = new Plot(48, 14, width - 60, height - 36);
        drawGrid(g, plot, width, height);
        const step = this.session?.steps?.[this.proposalStep];
        let series;
        if (this.busy || !step?.proposal) {
            series = centred(this.view.responses.map((r, i) => ({ key: r.shot, color: ['#ff8a65', '#40c4ff', '#69f0ae', '#ce93d8'][i % 4], dash: [], freqs: r.freqs, db: r.db })));
            const spectrum = this.view.spectrum;
            if (spectrum && this.busy) {
                const peak = Math.max(...SPECTRUM.flatMap(([key]) => spectrum[key] ?? []));
                series.push(...SPECTRUM.filter(([key]) => spectrum[key]).map(([key, color]) => ({ key, color, dash: [3, 3], freqs: spectrum.freqs, db: spectrum[key].map((v) => v - peak + 12) })));
            }
        } else {
            series = centred(plotSeries(step.proposal, step.verify));
            const predicted = series.find((s) => 'predicted' === s.key);
            const sent = predicted ? `${this.proposalStep}|${predicted.db.join(',')}` : null;
            if (predicted && sent !== this.predictionSent) {
                // The analyzer inside the wizard shows the prediction over the live transfer
                this.predictionSent = sent;
                window.dispatchEvent(new CustomEvent('tuning:prediction', { detail: { freqs: predicted.freqs, db: predicted.db, label: `${legend('predicted')} · ${this.proposalStep}` } }));
            }
        }
        for (const s of series) {
            g.strokeStyle = s.color;
            g.lineWidth = 2;
            g.setLineDash(s.dash);
            g.beginPath();
            s.freqs.forEach((f, i) => {
                const [x, y] = [plot.x(f), plot.y(Math.max(-18.5, Math.min(18.5, s.db[i])))];
                if (0 === i) {
                    g.moveTo(x, y);
                } else {
                    g.lineTo(x, y);
                }
            });
            g.stroke();
        }
        g.setLineDash([]);
        this.legendTarget.replaceChildren(...series.map((s) => {
            const item = document.createElement('li');
            item.textContent = legend(s.key);
            item.style.setProperty('--c', s.color);
            return item;
        }));
    }
}
