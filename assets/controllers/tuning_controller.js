import { t } from '../lib/i18n.js';
import { Controller } from '@hotwired/stimulus';
import { calibrationFields, chosenCalibrations } from '../lib/calibration.js';
import { api, getLabels, history, store } from '../lib/device.js';
import { drawGrid, Plot, prepare } from '../lib/eq.js';
import { describeSetting } from '../lib/history.js';
import {
    centred, changeRows, checkRows, editor, emptyLive, eventCalibrations, EVENT_SETUP, foldLive, formatChange, groupText, levelValues, liveText, micChannels, noiseQuestion, plotSeries, proposeBody,
    PROPOSE_STEPS, sessionOutputs, shownChanges, startBody, verdict,
} from '../lib/tuning.js';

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
    static targets = ['status', 'warnings', 'setup', 'setupForm', 'cal', 'target', 'devices', 'laptopOnly', 'deviceOnly', 'session', 'summary', 'stepForm',
        'groupField', 'groupSelect', 'expect', 'levelGroups', 'busyOff', 'live', 'plot', 'legend', 'table', 'tableHead', 'tableBody', 'proposalCard',
        'proposalStep', 'proposalSummary', 'changes', 'verifyStats', 'apply', 'verify', 'reset'];

    connect() {
        this.session = null;
        this.busy = false;
        this.view = emptyLive();
        this.files = { event: null, calibrations: [], targets: [] };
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
            this.fillFiles(data);
            this.show(data.session);
        });
    }

    /** Another event or new files of the open one, such as after the mic matching. */
    async refreshFiles() {
        try {
            this.fillFiles(await api('tuning', undefined, 'GET'));
        } catch {
            // The next change of the event tries again
        }
    }

    fillFiles({ event = null, calibrations = [], targets = [] }) {
        this.files = { event, calibrations, targets };
        this.micsChanged();
        const chosen = this.targetTarget.value;
        this.targetTarget.querySelectorAll('[data-file]').forEach((option) => option.remove());
        this.targetTarget.append(...targets.map(({ name, path }) => {
            const option = new Option(name, `file:${path}`);
            option.dataset.file = '';

            return option;
        }));
        this.targetTarget.value = chosen;
        if (-1 === this.targetTarget.selectedIndex) {
            this.targetTarget.value = 'flat';
        }
    }

    /** One calibration select per mic input. */
    micsChanged() {
        const inputs = micChannels(this.setupFormTarget.elements.mic_channels.value).filter((input) => input > 0);
        calibrationFields(this.calTarget, inputs, this.files.calibrations.map(({ name, path }) => [path, name]), (input) => t("Calibration IN%input%", { input }));
    }

    /** Fills the form for an event, with the calibration files its mic matching wrote. */
    eventSetup() {
        for (const [name, value] of Object.entries(EVENT_SETUP)) {
            this.setupFormTarget.elements[name].value = value;
        }
        this.rigChanged();
        this.micsChanged();
        const chosen = eventCalibrations(this.files.calibrations, this.files.event);
        this.calTarget.querySelectorAll('select').forEach((select) => { select.value = chosen[select.dataset.input] ?? ''; });
        this.say(0 === Object.keys(chosen).length ? t("The open event has no calibration files. Match the mics on the Event page first.") : '');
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
        await this.call(t("Taking the backup…"), 'tuning/start', startBody(Object.fromEntries(new FormData(this.setupFormTarget)), chosenCalibrations(this.calTarget)));
    }

    async check() {
        const expect = Object.fromEntries([...this.expectTarget.querySelectorAll('select')].filter(({ value }) => '' !== value).map(({ name, value }) => [name, value]));
        const data = await this.measure(t("Checking every output…"), 'tuning/check', { expect });
        if (data) {
            this.showTable([t("Output"), t("RMS"), t("Coherent"), t("Polarity"), t("Delay"), t("SNR"), t("Flags")], checkRows(data));
            this.warningsTarget.replaceChildren(...(data.warnings ?? []).map((text) => Object.assign(document.createElement('li'), { textContent: text })));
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
        const { body, error } = proposeBody(step, Object.fromEntries(['group', 'a', 'b', 'offset', 'runs', 'from', 'to'].map((name) => [name, form[name].value])));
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

    /** Moves the ticked groups by the same amount. */
    async level({ params: { db } }) {
        const names = [...this.levelGroupsTarget.querySelectorAll('input:checked')].map(({ value }) => value);
        const { values, error } = levelValues(this.session, names, db, store.state);
        if (error) {
            this.say(error, true);
            return;
        }
        const done = await this.run(t("Writing…"), async () => {
            const data = await history.run('Set tuning level', () => api('tuning/set', { values, session: this.session?.id }), { paths: Object.keys(values) });
            this.show((data ?? await api('tuning', undefined, 'GET')).session);
            const show = (path, value) => formatChange(path, value, getLabels());
            this.showTable([t("Setting"), t("From"), t("To")], (data?.changes ?? []).map(({ path, before, now }) => [describeSetting(path), show(path, before), show(path, now)]));
        });
        if (!done) {
            // A write that landed partly counts as changed, so Revert must know it
            await this.reload();
        }
    }

    /** The session as the server has it, after an answer that carried none. */
    async reload() {
        try {
            this.show((await api('tuning', undefined, 'GET')).session);
        } catch {
            // The status already names the error
        }
    }

    async keep() {
        if (!window.confirm(t("End the tuning session and keep its changes on the device? Revert is no longer possible afterwards."))) {
            return;
        }
        const data = await this.call(t("Ending the session…"), 'tuning/keep', { session: this.session?.id });
        if (data) {
            this.say(t("The device keeps its settings. To undo them later, open the backup %file% with File > Open preset file.", { file: data.backup }));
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

    /**
     * A call that records, after a question, since a session left open would otherwise play noise on one tap. The
     * live panel polls meanwhile, and the history waits.
     */
    async measure(message, path, body) {
        if (this.busy || !window.confirm(noiseQuestion(this.session))) {
            return null;
        }
        this.poller = setInterval(() => this.poll(), POLL_MS);
        history.suspended = true;
        history.history.notify();
        try {
            return await this.call(message, path, { ...body, session: this.session?.id });
        } finally {
            clearInterval(this.poller);
            history.suspended = false;
            history.history.notify();
            // A poll still under way may have missed the last events
            await this.polling;
            await this.poll();
        }
    }

    /** Asks for the live events, one request at a time: a slow answer must not pile up requests on the server. */
    poll() {
        this.polling ??= this.fetchLive().finally(() => { this.polling = null; });
        return this.polling;
    }

    async fetchLive() {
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

    /** One expected side per output, kept while the session keeps its outputs. */
    renderExpected() {
        const outputs = sessionOutputs(this.session);
        const key = outputs.map(({ name }) => name).join();
        if (key === this.expectTarget.dataset.outputs) {
            return;
        }
        this.expectTarget.dataset.outputs = key;
        this.expectTarget.replaceChildren(...outputs.map(({ name, label }) => {
            const field = document.createElement('label');
            const select = document.createElement('select');
            select.name = name;
            select.append(new Option('–', ''), new Option(t("low"), 'low'), new Option(t("high"), 'high'));
            field.append(t("%output% should play", { output: label }), ' ', select);

            return field;
        }));
    }

    /** One tick per group for the level row, kept while the session keeps its groups. */
    renderLevel() {
        const names = Object.keys(this.session.groups);
        if (names.join() === this.levelGroupsTarget.dataset.groups) {
            return;
        }
        this.levelGroupsTarget.dataset.groups = names.join();
        this.levelGroupsTarget.replaceChildren(...names.map((name) => {
            const field = document.createElement('label');
            field.append(Object.assign(document.createElement('input'), { type: 'checkbox', value: name }), ` ${name}`);

            return field;
        }));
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
        this.renderExpected();
        this.renderLevel();
        const step = this.session.steps?.[this.proposalStep];
        const proposal = step?.proposal;
        this.proposalCardTarget.hidden = !proposal;
        if (!proposal) {
            return;
        }
        this.proposalStepTarget.textContent = this.proposalStep;
        this.proposalSummaryTarget.textContent = proposal.summary ?? '';
        this.warningsTarget.replaceChildren(...[...(proposal.warnings ?? []), ...(step.verify?.warnings ?? [])].map((text) => Object.assign(document.createElement('li'), { textContent: text })));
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
