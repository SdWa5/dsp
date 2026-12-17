import { t } from '../lib/i18n.js';
import { Controller } from '@hotwired/stimulus';
import { api, store, history } from '../lib/device.js';
import { channelLabel } from '../lib/channels.js';
import { visibleChannels } from '../lib/channelview.js';
import { DEG_PER_DB, drawGrid, Plot, prepare } from '../lib/eq.js';

const CURVES = [
    ['measured', '#9e9e9e', []],
    ['goal', '#ffffff', [6, 4]],
    ['eq', '#ffee58', []],
    ['eq_phase', '#ffee58', [2, 3], DEG_PER_DB],
    ['after', '#69f0ae', []],
    ['verified', '#40c4ff', []],
];
const FIT_FIELDS = ['target', 'low', 'high', 'max_boost', 'max_cut', 'max_q', 'tolerance'];

const signed = (v) => `${v > 0 ? '+' : ''}${v.toFixed(1)}`;
const hz = (v) => (v >= 1000 ? `${(v / 1000).toFixed(2)} kHz` : `${v.toFixed(0)} Hz`);

/**
 * The auto EQ page. Every step is one API call to /api/autoeq and answers with the session, which this
 * controller only displays: setup, recordings, fit with its curves, apply, verify, revert, backups.
 */
export default class extends Controller {
    static targets = ['status', 'setup', 'devices', 'recorderNote', 'measure', 'summary', 'recordings', 'record', 'wav',
        'calibration', 'calibrationRemove', 'calibrationFile', 'fitCard', 'fitForm', 'fitButton', 'result', 'plot',
        'verifiedLegend', 'stats', 'bands', 'applyCard', 'applyNote', 'apply', 'verify', 'revert', 'backups', 'warnings'];

    connect() {
        this.session = null;
        this.recorder = true;
        this.busy = false;
        this.off = store.subscribe(() => this.renderLabels());
        this.resize = new ResizeObserver(() => this.draw());
        this.resize.observe(this.plotTarget);
        this.load();
    }

    disconnect() {
        this.off?.();
        this.resize?.disconnect();
        clearInterval(this.timer);
    }

    // --- steps ----------------------------------------------------------------------------------

    async load() {
        await this.run(null, async () => {
            const data = await api('autoeq', undefined, 'GET');
            this.recorder = data.recorder;
            this.devices = data.devices;
            this.defaultDevice = data.device;
            this.backupList = data.backups;
            this.show(data.session);
        });
    }

    async start(event) {
        event.preventDefault();
        const form = event.target;
        const checked = [...form.elements.outputs].filter((c) => c.checked).map((c) => Number(c.value));
        // A hidden output keeps its checkbox for when it shows again, but is neither measured nor written
        const outputs = visibleChannels(checked);
        if (checked.length > 0 && 0 === outputs.length) {
            this.say(t("Every chosen output is hidden. Show it under Channel Visibility or choose a visible output."), true);
            return;
        }
        const body = { outputs, device: form.elements.device.value };
        for (const name of ['bands', 'seconds', 'settle']) {
            body[name] = Number(form.elements[name].value);
        }
        body.mic_channels = form.elements.mic_channels.value.split(',').map((v) => Number(v.trim()));
        if (await this.step(t("Taking the backup…"), 'autoeq/start', body)) {
            this.load();
        }
    }

    async record() {
        await this.recording(false);
    }

    async verify() {
        await this.recording(true);
    }

    /** Asks first: a session left open would otherwise play noise at full gain on one tap. */
    async recording(verify) {
        const session = this.session;
        if (this.busy || !window.confirm(t("Play pink noise at full gain on every routed output that is not muted? Measured: %outputs%", { outputs: this.outputNames() }))) {
            return;
        }
        let left = Math.ceil(session.settle + session.seconds);
        const what = verify ? t("Verify recording with the bands on") : t("Recording position %position%", { position: this.positions().length + 1 });
        const tick = () => this.say(t("%what%: pink noise is playing, %seconds% s left…", { what, seconds: left }));
        tick();
        this.timer = setInterval(() => { left = Math.max(0, left - 1); tick(); }, 1000);
        let done = false;
        try {
            done = await this.step(null, 'autoeq/record', { verify, session: session.id });
        } finally {
            clearInterval(this.timer);
        }
        if (done) {
            this.say('');
            if (this.session?.fit) {
                this.fit();
            }
        }
    }

    chooseWav() {
        this.wavTarget.click();
    }

    async uploadWav() {
        const files = [...this.wavTarget.files];
        this.wavTarget.value = '';
        for (const file of files) {
            const verify = Boolean(this.session?.applied) && window.confirm(t("Is %file% a verify recording, made with the bands on?", { file: file.name }));
            await this.step(t("Analysing %file%…", { file: file.name }), `autoeq/upload?name=${encodeURIComponent(file.name.replace(/\.wav$/i, ''))}${verify ? '&verify=1' : ''}`, file);
        }
    }

    remove(event) {
        const index = Number(event.params.index);
        this.step(t("Removing…"), 'autoeq/remove', { index });
    }

    chooseCalibration() {
        this.calibrationFileTarget.click();
    }

    async uploadCalibration() {
        const file = this.calibrationFileTarget.files[0];
        this.calibrationFileTarget.value = '';
        if (file) {
            await this.step(t("Loading %file%…", { file: file.name }), 'autoeq/calibration', file);
        }
    }

    removeCalibration() {
        this.step(t("Removing the calibration…"), 'autoeq/calibration', '');
    }

    async fit(event = null) {
        event?.preventDefault();
        const form = this.fitFormTarget;
        const body = {};
        for (const name of FIT_FIELDS) {
            body[name] = 'target' === name ? form.elements[name].value : Number(form.elements[name].value);
        }
        await this.step(t("Fitting…"), 'autoeq/fit', body);
    }

    apply() {
        const bands = this.session?.fit?.result?.bands ?? [];
        const outputs = this.outputNames();
        if (window.confirm(t("Write %count% band(s) to %outputs%? The backup %backup% can undo it.", { count: bands.length, outputs, backup: this.session.backup }))) {
            this.step(t("Writing the bands…"), 'autoeq/apply');
        }
    }

    async revert(event) {
        const backup = event.params.backup ?? this.session?.backup;
        if (backup && window.confirm(t("Restore the PEQ from %backup%?", { backup }))) {
            if (await this.step(t("Restoring the backup…"), 'autoeq/revert', event.params.backup ? { backup } : {})) {
                this.say(t("Restored from %backup%.", { backup }));
            }
        }
    }

    async discard() {
        if (window.confirm(t("End the session? Its recordings are deleted, the backups stay."))) {
            this.step(t("Ending the session…"), 'autoeq/discard');
        }
    }

    /** One API call that answers with the session. True when it worked. */
    step(message, path, body = {}) {
        return this.run(message, async () => {
            const write = () => api(path, body);
            const bulk = ['autoeq/apply', 'autoeq/revert'].includes(path);
            const measurement = path === 'autoeq/record';
            if (measurement) { history.suspended = true; history.history.notify(); }
            let data;
            try {
                const outputs = path === 'autoeq/revert' && body.backup ? null : this.session?.outputs;
                const paths = history.history.paths.filter(p => /^outputs\.[0-7]\.peq\./.test(p) && (!outputs || outputs.includes(8 + Number(p.split('.')[1]))));
                data = bulk ? await history.run(path === 'autoeq/apply' ? 'Apply Auto EQ' : 'Restore Auto EQ bands', write, { paths }) : await write();
            } finally { if (measurement) { history.suspended = false; history.history.notify(); } }
            // The history was reset during the write, so read the session again
            data ??= await api('autoeq', undefined, 'GET');
            if (undefined !== data.warnings) {
                this.warn(data.warnings);
            }
            this.show(data.session);
        });
    }

    async run(message, work) {
        if (this.busy) {
            return false;
        }
        this.busy = true;
        this.element.classList.add('is-busy');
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
        }
    }

    /** Warnings about the chosen outputs: they stay until the next start or recording answers. */
    warn(warnings) {
        this.warningsTarget.replaceChildren(...warnings.map((text) => Object.assign(document.createElement('li'), { textContent: text })));
    }

    say(message, error = false) {
        this.statusTarget.textContent = message;
        this.statusTarget.classList.toggle('is-error', error);
        this.statusTarget.hidden = '' === message;
    }

    // --- display --------------------------------------------------------------------------------

    positions() {
        return (this.session?.recordings ?? []).filter((r) => !r.verify);
    }

    outputNames() {
        return (this.session?.outputs ?? []).map((o) => channelLabel(o, store.state)).join(', ');
    }

    show(session) {
        this.session = session;
        if (session?.fit?.settings) {
            for (const name of FIT_FIELDS) {
                this.fitFormTarget.elements[name].value = session.fit.settings[name];
            }
        }
        this.render();
    }

    render() {
        const session = this.session;
        const active = null !== session;
        this.setupTarget.hidden = active;
        this.measureTarget.hidden = !active;
        this.fitCardTarget.hidden = !active || 0 === this.positions().length;
        const fit = session?.fit?.result ?? null;
        this.applyCardTarget.hidden = !active || null === fit;
        this.renderDevices();
        this.renderBackups();
        if (!active) {
            return;
        }
        this.recordTarget.textContent = t("Record position %position%", { position: this.positions().length + 1 });
        this.recordTarget.disabled = this.busy || !this.recorder;
        this.verifyTarget.hidden = !session.applied;
        this.verifyTarget.disabled = this.busy || !this.recorder;
        this.calibrationTarget.textContent = session.calibration ?? t("none");
        this.calibrationRemoveTarget.hidden = null === session.calibration;
        this.recordingsTarget.replaceChildren(...session.recordings.map((r, i) => this.recordingItem(r, i)));
        this.renderLabels();
        if (null === fit) {
            return;
        }
        this.resultTarget.hidden = false;
        this.verifiedLegendTarget.hidden = !fit.verified;
        this.statsTarget.textContent = t("Deviation from the target %rms_before% dB RMS (peak %peak_before% dB) before, %rms_after% dB RMS (peak %peak_after% dB) predicted after.", { rms_before: fit.rms_before, peak_before: fit.peak_before, rms_after: fit.rms_after, peak_after: fit.peak_after });
        this.bandsTarget.replaceChildren(...(0 === fit.bands.length
            ? [this.row(['–', t("Already within the tolerance, no bands needed."), '', ''])]
            : fit.bands.map((b, i) => this.row([String(i + 1), hz(b.hz), `${signed(b.db)} dB`, b.q_value.toFixed(2)]))));
        this.applyTarget.disabled = this.busy || 0 === fit.bands.length;
        this.draw();
    }

    renderLabels() {
        const session = this.session;
        if (!session || !this.hasSummaryTarget) {
            return;
        }
        const summary = session.mic_channels.length > 1
            ? "%outputs% · bands 1 to %bands% · mics on inputs %input% of %device%"
            : "%outputs% · bands 1 to %bands% · mic on input %input% of %device%";
        this.summaryTarget.textContent = t(summary, { outputs: this.outputNames(), bands: session.bands, input: session.mic_channels.join(', '), device: session.device });
        this.applyNoteTarget.textContent = session.applied
            ? t("Applied to %outputs%. Record a verify position with the bands on to compare the result with the prediction.", { outputs: this.outputNames() })
            : t("Writes the fitted bands to %outputs%. The other bands stay as they are. The backup %backup% can undo it.", { outputs: this.outputNames(), backup: session.backup });
    }

    renderDevices() {
        this.recorderNoteTarget.hidden = this.recorder;
        const devices = this.devices ?? [];
        if (devices.length > 0 && this.devicesTarget.options.length !== devices.length) {
            // The first fill selects the configured device (SDWA5_DSP_CAPTURE_DEVICE), later ones keep the choice
            const selected = this.devicesFilled ? this.devicesTarget.value : this.defaultDevice;
            this.devicesFilled = true;
            this.devicesTarget.replaceChildren(...devices.map((d) => new Option(`${d.name} (${d.id})`, d.id)));
            if (devices.some((d) => d.id === selected)) {
                this.devicesTarget.value = selected;
            }
        }
    }

    renderBackups() {
        const backups = this.backupList ?? [];
        this.backupsTarget.replaceChildren(...(0 === backups.length
            ? [Object.assign(document.createElement('li'), { textContent: t("No backups yet.") })]
            : backups.map((b) => this.backupItem(b))));
    }

    recordingItem(recording, index) {
        const item = document.createElement('li');
        const name = document.createElement('span');
        name.textContent = recording.name;
        item.append(name);
        if (recording.verify) {
            const badge = document.createElement('span');
            badge.className = 'badge';
            badge.textContent = t("verify");
            item.append(' ', badge);
        }
        item.append(' ', this.button(t("Remove"), 'autoeq#remove', { index }));
        return item;
    }

    backupItem(backup) {
        const item = document.createElement('li');
        const time = new Date(backup.time * 1000).toLocaleString();
        const outputs = backup.outputs.map((o) => channelLabel(o, store.state)).join(', ') || t("all outputs");
        item.append(`${time} · ${outputs} `, this.button(t("Revert"), 'autoeq#revert', { backup: backup.file }));
        item.title = backup.file;
        return item;
    }

    button(text, action, params) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'toggle';
        button.textContent = text;
        button.dataset.action = action;
        for (const [key, value] of Object.entries(params)) {
            button.dataset[`autoeq${key[0].toUpperCase()}${key.slice(1)}Param`] = String(value);
        }
        button.disabled = this.busy;
        return button;
    }

    row(cells) {
        const row = document.createElement('tr');
        row.append(...cells.map((text) => Object.assign(document.createElement('td'), { textContent: text })));
        return row;
    }

    draw() {
        const fit = this.session?.fit?.result;
        const canvas = prepare(this.plotTarget);
        if (!fit || null === canvas) {
            return;
        }
        const { g, width, height } = canvas;
        const plot = new Plot(48, 14, width - 60, height - 36);
        drawGrid(g, plot, width, height);
        const { low, high } = this.session.fit.settings;
        g.fillStyle = '#0008';
        g.fillRect(plot.left, plot.top, plot.x(low) - plot.left, plot.height);
        g.fillRect(plot.x(high), plot.top, plot.left + plot.width - plot.x(high), plot.height);
        for (const [key, color, dash, perDb = 1] of CURVES) {
            const values = fit[key]?.map((v) => v / perDb);
            if (!values) {
                continue;
            }
            g.strokeStyle = color;
            g.lineWidth = 'measured' === key || 'eq_phase' === key ? 1.5 : 2;
            g.setLineDash(dash);
            g.beginPath();
            fit.freqs.forEach((f, i) => {
                const [x, y] = [plot.x(f), plot.y(Math.max(-18.5, Math.min(18.5, values[i])))];
                if (0 === i) {
                    g.moveTo(x, y);
                } else {
                    g.lineTo(x, y);
                }
            });
            g.stroke();
        }
        g.setLineDash([]);
        g.fillStyle = '#ffee58';
        g.textAlign = 'center';
        g.textBaseline = 'bottom';
        fit.bands.forEach((b, i) => {
            const x = plot.x(b.hz);
            const y = plot.y(Math.max(-18, Math.min(18, b.db)));
            g.beginPath();
            g.arc(x, y, 5, 0, 2 * Math.PI);
            g.fill();
            g.fillText(String(i + 1), x, y - 7);
        });
    }
}
