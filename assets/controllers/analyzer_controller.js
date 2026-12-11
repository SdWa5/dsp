import { t } from '../lib/i18n.js';
import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';
import { onPref, readPref, writePref } from '../lib/prefs.js';
import { prepare } from '../lib/eq.js';
import { Averager, Axes, bandLevel, blank, delayMs, derive, heat, impulse, meterReading, alignTo, removeFraction, rigCapture, Spectrogram, storeTrace, takeOptions, targetCurve, ticks, tracked } from '../lib/analyzer.js';

const TRACES = [
    ['mic', 'mic', '#ffee58', 'magnitude'],
    ['ref', 'ref', '#9e9e9e', 'magnitude'],
    ['mag', 'magnitude', '#40c4ff', 'magnitude'],
    ['phase', 'phase', '#ff8a65', 'phase'],
    ['coh', 'coherence', '#69f0ae', 'phase'],
];
const WATCH = 2000;
/** Colours of the stored traces, one per shown trace in turn */
const OVERLAY_COLORS = ['#f48fb1', '#b39ddb', '#80cbc4', '#ffcc80', '#e6ee9c', '#90caf9'];
const PREDICTION = 'prediction';
const GRID_HZ = [20, 50, 100, 200, 500, 1000, 2000, 5000, 10000, 20000];

/**
 * The realtime analyzer page. Start runs the capture on the board; then the page polls /api/analyzer/frame,
 * averages the band sums and draws the spectrum, and with a reference the transfer magnitude (on the level axis
 * shifted to 0 dB at the top third), the phase and the coherence; magnitude and phase are blanked where the coherence
 * is below the view's threshold. With "Follow measurements" on, an idle page
 * watches /api/analyzer every WATCH ms and shows the analyzer as soon as a take starts it.
 */
export default class extends Controller {
    // The copy inside the tuning wizard takes the session's capture, mic and reference
    static values = { embedded: Boolean };

    static targets = ['status', 'follow', 'take', 'capture', 'devices', 'source', 'sourceLabel', 'startButton', 'stopButton', 'delay', 'track', 'magnitude', 'phase', 'impulse', 'spectrogram', 'legend', 'overlays', 'view', 'meter', 'meterLevel', 'meterDeviation'];

    connect() {
        this.averager = new Averager();
        // The second mic's frames, averaged the same way
        this.secondAverager = new Averager();
        this.spectrogram = new Spectrogram();
        this.curves = null;
        this.secondCurves = null;
        this.delaySamples = 0;
        // The part of the found delay below one sample, removed from the phase in the browser
        this.fraction = 0;
        this.origin = null;
        this.lastDelay = null;
        this.lastFine = null;
        this.traces = readPref('analyzer-traces', []);
        this.overlaysShown = new Set(readPref('analyzer-overlays', []));
        // Both analyzer copies and other tabs share the stored traces
        this.offPrefs = onPref(['analyzer-traces', 'analyzer-overlays'], () => {
            this.traces = readPref('analyzer-traces', []);
            this.overlaysShown = new Set(readPref('analyzer-overlays', []));
            this.renderTraces();
            this.draw();
        });
        this.configure();
        this.renderTraces();
        this.resize = new ResizeObserver(() => this.draw());
        this.resize.observe(this.magnitudeTarget);
        this.load();
    }

    /** Hidden on another page or in a closed panel: such a copy polls nothing, the shown one does. */
    get shown() {
        return null === this.element.closest('[hidden], details:not([open])');
    }

    /** tuning:rig from the wizard: its capture device, mic and reference fill the capture form of the embedded copy. */
    adopt(event) {
        const capture = rigCapture(event.detail);
        if (!this.embeddedValue || !capture) {
            return;
        }
        const form = this.captureTarget.elements;
        if (![...this.devicesTarget.options].some((o) => o.value === capture.device)) {
            this.devicesTarget.add(new Option(capture.device, capture.device));
        }
        form.device.value = capture.device;
        form.mic.value = capture.mic;
        form.reference.value = capture.reference ?? '';
        this.resetAverages();
    }

    resetAverages() {
        this.averager.reset();
        this.secondAverager.reset();
        this.secondCurves = null;
    }

    /** The second mic's input from the capture form, 0 for none. */
    secondInput() {
        return Number(this.captureTarget.elements.second?.value) || 0;
    }

    // --- stored traces --------------------------------------------------------------------------

    /** Keeps the averaged curves on screen as a stored trace, as Smaart's "capture trace". */
    storeTrace() {
        if (!this.curves) {
            this.say(t("Nothing to store yet: start the analyzer first."));
            return;
        }
        const time = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        const take = this.takeTarget.hidden ? '' : ` · ${this.takeTarget.selectedOptions[0]?.textContent ?? ''}`;
        this.saveTraces(storeTrace(this.traces, this.curves, `${time}${take}`, `t${Date.now()}`), `t${Date.now()}`);
    }

    /**
     * tuning:prediction from the wizard: the proposal's predicted transfer, as a shape on the live magnitude. The
     * copy in the wizard stores it; the shared preference brings it to the other copy.
     */
    addPrediction(event) {
        const { freqs, db, label } = event.detail ?? {};
        if (!freqs?.length || !this.embeddedValue) {
            return;
        }
        const traces = storeTrace(this.traces, { freqs, magnitude: db }, label, PREDICTION);
        traces.at(-1).shape = true;
        this.saveTraces(traces, PREDICTION);
    }

    saveTraces(traces, show) {
        this.traces = traces;
        this.overlaysShown.add(show);
        const ids = new Set(traces.map((tr) => tr.id));
        this.overlaysShown = new Set([...this.overlaysShown].filter((id) => ids.has(id)));
        writePref('analyzer-traces', this.traces);
        writePref('analyzer-overlays', [...this.overlaysShown]);
        this.renderTraces();
        this.draw();
    }

    toggleOverlay(event) {
        const id = event.target.dataset.id;
        event.target.checked ? this.overlaysShown.add(id) : this.overlaysShown.delete(id);
        writePref('analyzer-overlays', [...this.overlaysShown]);
        this.draw();
    }

    deleteTrace(event) {
        this.saveTraces(this.traces.filter((tr) => tr.id !== event.params.id), null);
    }

    renderTraces() {
        if (!this.hasOverlaysTarget) {
            return;
        }
        this.overlaysTarget.replaceChildren(...this.traces.map((trace) => {
            const item = document.createElement('li');
            const label = document.createElement('label');
            const box = document.createElement('input');
            box.type = 'checkbox';
            box.dataset.id = trace.id;
            box.checked = this.overlaysShown.has(trace.id);
            box.dataset.action = 'analyzer#toggleOverlay';
            label.append(box, ` ${trace.label}`);
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'toggle';
            remove.textContent = '×';
            remove.title = t("Delete this stored trace");
            remove.dataset.action = 'analyzer#deleteTrace';
            remove.dataset.analyzerIdParam = trace.id;
            item.append(label, remove);
            return item;
        }));
    }

    disconnect() {
        this.offPrefs?.();
        this.resize?.disconnect();
        clearTimeout(this.timer);
        clearTimeout(this.watcher);
    }

    async load() {
        try {
            const data = await api('analyzer', undefined, 'GET');
            this.devicesTarget.replaceChildren(...data.devices.map((d) => new Option(d.name === d.id ? d.id : `${d.name} (${d.id})`, d.id)));
            this.devicesTarget.value = data.device ?? data.default_device;
            await this.loadSources();
            this.followTarget.checked = data.follow;
            this.showTakes(data);
            if (data.running) {
                this.running(true);
            } else {
                this.watch();
            }
        } catch (error) {
            this.say(error.message);
        }
    }

    // The card's capture source (internal, headset or front mic): a mixer setting of the whole card
    async loadSources() {
        try {
            const data = await api(`analyzer/source?device=${encodeURIComponent(this.devicesTarget.value)}`, undefined, 'GET');
            this.showSources(data);
        } catch (error) {
            this.say(error.message);
        }
    }

    async selectSource() {
        try {
            this.showSources(await api('analyzer/source', { device: this.devicesTarget.value, source: this.sourceTarget.value }));
        } catch (error) {
            this.say(error.message);
        }
    }

    showSources({ sources, source }) {
        this.sourceTarget.replaceChildren(...sources.map((name) => new Option(name, name)));
        this.sourceTarget.value = source ?? '';
        this.sourceLabelTarget.hidden = 0 === sources.length;
    }

    async start(event) {
        event.preventDefault();
        const form = this.captureTarget.elements;
        try {
            await api('analyzer/start', {
                device: form.device.value,
                mic: Number(form.mic.value),
                reference: '' === form.reference.value ? null : Number(form.reference.value),
                second: this.secondInput() || null,
            });
            this.resetAverages();
            this.running(true);
        } catch (error) {
            this.say(error.message);
        }
    }

    async toggleFollow() {
        try {
            this.showTakes(await api('analyzer/follow', { on: this.followTarget.checked }));
            this.watch();
        } catch (error) {
            this.say(error.message);
        }
    }

    async selectTake() {
        const value = this.takeTarget.value;
        const split = value.indexOf(':');
        try {
            this.showTakes(await api('analyzer/select', { source: value.slice(split + 1), mic: Number(value.slice(0, split)) }));
            this.resetAverages();
        } catch (error) {
            this.say(error.message);
        }
    }

    /** The followed takes to choose from and the shown inputs. */
    showTakes(status) {
        const options = takeOptions(status.takes ?? [], t("input"));
        this.takeTarget.replaceChildren(...options.map((o) => new Option(o.text, o.value)));
        this.takeTarget.hidden = 0 === options.length;
        if (status.selected) {
            this.takeTarget.value = `${status.selected.mic}:${status.selected.source}`;
        }
        if (status.running) {
            const form = this.captureTarget.elements;
            form.mic.value = status.mic;
            form.reference.value = status.reference ?? '';
        }
    }

    /** While idle with "Follow measurements" on: shows the analyzer once a take starts it. */
    async watch() {
        clearTimeout(this.watcher);
        if (this.active || !this.followTarget.checked) {
            return;
        }
        if (!this.shown) {
            this.watcher = setTimeout(() => this.watch(), WATCH);
            return;
        }
        try {
            const data = await api('analyzer', undefined, 'GET');
            if (data.running && !this.active) {
                this.showTakes(data);
                this.resetAverages();
                this.running(true);
                return;
            }
        } catch {
            // The next look tries again
        }
        this.watcher = setTimeout(() => this.watch(), WATCH);
    }

    async stop() {
        this.running(false);
        await api('analyzer/stop').catch((error) => this.say(error.message));
    }

    findDelay() {
        if (null !== this.lastDelay) {
            this.delaySamples = this.lastDelay;
            this.fraction = null === this.lastFine ? 0 : this.lastFine - this.lastDelay;
            this.resetAverages();
        }
    }

    // Delay tracking: with the toggle on, every search result is applied as Find delay would
    track(frame) {
        const next = this.trackTarget.checked ? tracked(frame, this.delaySamples) : null;
        if (null === next) {
            return;
        }
        this.fraction = next.fraction;
        if (next.reset) {
            this.delaySamples = next.delay;
            this.resetAverages();
        }
    }

    zeroDelay() {
        this.delaySamples = 0;
        this.fraction = 0;
        this.resetAverages();
    }

    noop(event) {
        event.preventDefault();
    }

    /** Reads the view form. A changed FFT setting restarts the averaging. */
    configure() {
        const f = this.viewTarget.elements;
        const fft = `${f.size.value}/${f.window.value}/${f.per_octave.value}`;
        this.settings = {
            size: Number(f.size.value), window: f.window.value, perOctave: Number(f.per_octave.value),
            interval: Math.max(0.25, Number(f.interval.value)) * 1000,
            fLow: Number(f.f_low.value), fHigh: Number(f.f_high.value), vLow: Number(f.v_low.value), vHigh: Number(f.v_high.value),
            blank: Math.min(1, Math.max(0, Number(f.blank.value) || 0)),
            impulse: f.impulse.value,
            spectrogram: f.spectrogram.checked,
            target: f.target_curve.value,
            mtw: f.mtw.checked,
            traces: new Set(TRACES.map(([key]) => key).filter((key) => f[`trace_${key}`].checked)),
        };
        for (const averager of [this.averager, this.secondAverager]) {
            Object.assign(averager, { mode: f.mode.value, alpha: Number(f.alpha.value), count: Number(f.count.value) });
        }
        if (fft !== this.fft) {
            this.fft = fft;
            this.resetAverages();
        }
        this.draw();
    }

    running(on) {
        this.active = on;
        this.startButtonTarget.disabled = on;
        this.stopButtonTarget.disabled = !on;
        clearTimeout(this.timer);
        if (on) {
            this.poll();
        }
    }

    async poll() {
        if (!this.active) {
            return;
        }
        if (!this.shown) {
            this.timer = setTimeout(() => this.poll(), this.settings.interval);
            return;
        }
        const s = this.settings;
        try {
            const data = await api(`analyzer/frame?size=${s.size}&window=${s.window}&per_octave=${s.perOctave}&delay=${this.delaySamples}&interval=${s.interval / 1000}&impulse=${'off' === s.impulse ? 0 : 1}&mtw=${s.mtw ? 1 : 0}&second=${this.secondInput()}`, undefined, 'GET');
            const origin = data.frame ? `${data.frame.source}|${data.frame.reference_source}` : this.origin;
            if (origin !== this.origin) {
                // aplay starts each take at another offset: a delay found before does not apply
                this.origin = origin;
                this.zeroDelay();
            }
            if (data.frame?.error) {
                // A followed take that lacks the analyzer's inputs
                this.say(data.frame.error);
            } else if (data.frame && current(data.frame, s, this.delaySamples, this.secondInput()) && data.frame.seq !== this.seq) {
                // The worker computes once per interval for every browser: skip a frame seen before or of older settings
                this.seq = data.frame.seq;
                const average = this.averager.add(data.frame);
                // The spectrograph shows every frame unaveraged, as the RTA over time
                this.spectrogram.add(data.frame.freqs, derive(data.frame).mic);
                this.curves = derive(average);
                this.response = impulse(average);
                this.curves.phase = removeFraction(this.curves.phase, this.curves.freqs, this.fraction);
                this.spread = this.averager.spread;
                this.addSecond(data.frame.second);
                this.meter(average);
                this.lastDelay = data.frame.delay;
                this.lastFine = data.frame.delay_fine ?? null;
                this.track(data.frame);
                this.say((data.frame.following ? `${t("Following take")} · ` : '') + this.text(data.frame));
                this.startButtonTarget.disabled = true;
                this.draw();
            }
            if (data.status) {
                this.showTakes(data.status);
            }
            if (data.frame?.ended && this.followTarget.checked) {
                this.say(t("Take ended. The analyzer goes on %gap% s after the last measurement.", { gap: data.status?.shot_gap ?? 5 }));
            } else if (data.frame?.ended) {
                // Keep polling: the next take is followed again without a click
                this.say(t("Take ended. Start to resume."));
                this.startButtonTarget.disabled = false;
            } else if (data.frame && !data.frame.running) {
                this.running(false);
                this.watch();
                return;
            }
        } catch (error) {
            // With "Follow measurements" on, an analyzer that ended after its takes waits for the next one
            if (!this.followTarget.checked) {
                this.say(error.message);
            }
            this.running(false);
            this.watch();
            return;
        }
        this.timer = setTimeout(() => this.poll(), this.settings.interval);
    }

    /** Averages the second mic's frame, or forgets its curves when none came. */
    addSecond(second) {
        if (!second || second.error) {
            this.secondAverager.reset();
            this.secondCurves = null;
            return;
        }
        this.secondCurves = derive(this.secondAverager.add(second));
        this.secondCurves.input = second.input;
        this.secondCurves.phase = removeFraction(this.secondCurves.phase, this.secondCurves.freqs, this.fraction);
    }

    text(frame) {
        const parts = [t("RMS %rms% dBFS", { rms: frame.rms }), t("FFT %ms% ms on the board", { ms: frame.compute_ms })];
        if (null !== frame.delay) {
            parts.push(t("Delay found %found% ms, removed %removed% ms, polarity %polarity%", {
                found: delayMs(frame.delay_fine ?? frame.delay).toFixed(3),
                removed: delayMs(this.delaySamples + this.fraction).toFixed(3),
                polarity: frame.polarity > 0 ? '+' : '−',
            }));
        }
        if ('played' === frame.reference_source) {
            parts.push(t("Reference: played signal"));
        }
        if (frame.second?.error) {
            parts.push(frame.second.error);
        }
        return parts.join(' · ');
    }

    /** The level-to-target meter: mic level in its band against the target, while someone turns a gain. */
    meter(average) {
        const f = this.meterTarget.elements;
        const level = bandLevel(average, Number(f.m_low.value), Number(f.m_high.value));
        if (null === level) {
            this.meterLevelTarget.textContent = '–';
            this.meterDeviationTarget.textContent = '';
            delete this.meterDeviationTarget.dataset.ok;
            return;
        }
        const reading = meterReading(level, Number(f.target.value), Number(f.tolerance.value));
        this.meterLevelTarget.textContent = `${level.toFixed(1)} dBFS`;
        this.meterDeviationTarget.textContent = `${reading.arrow} ${reading.deviation > 0 ? '+' : ''}${reading.deviation.toFixed(1)} dB`;
        this.meterDeviationTarget.dataset.ok = String(reading.ok);
    }

    say(text) {
        this.statusTarget.hidden = !text;
        this.statusTarget.textContent = text;
    }

    draw() {
        const s = this.settings;
        const magnitude = prepare(this.magnitudeTarget);
        const phase = prepare(this.phaseTarget);
        if (null === magnitude || null === phase) {
            return;
        }
        // The transfer magnitude sits in the upper third of the level range: 0 dB there
        const transferOffset = s.vHigh - (s.vHigh - s.vLow) / 3;
        const views = {
            magnitude: { canvas: magnitude, axes: this.axes(magnitude, s.vLow, s.vHigh), step: niceStep(s.vHigh - s.vLow), unit: 'dB' },
            phase: { canvas: phase, axes: this.axes(phase, -180, 180), step: 90, unit: '°' },
        };
        for (const view of Object.values(views)) {
            grid(view.canvas.g, view.axes, view.step, view.unit);
        }
        const shown = [];
        const overlays = this.traces.filter((trace) => this.overlaysShown.has(trace.id));
        for (const [key, field, color, target] of TRACES) {
            const values = ['magnitude', 'phase'].includes(field) ? blank(this.curves?.[field], this.curves?.coherence, s.blank) : this.curves?.[field];
            if (!s.traces.has(key)) {
                continue;
            }
            const { g } = views[target].canvas;
            const axes = views[target].axes;
            const map = { magnitude: (v) => v + transferOffset, coherence: (v) => -180 + 360 * v }[field] ?? ((v) => v);
            const visible = (f) => f >= s.fLow && f <= s.fHigh;
            const live = values ? { freqs: this.curves.freqs, values } : null;
            overlays.forEach((trace, n) => {
                // Stored traces behind the live one, dotted; a prediction is a shape, moved onto the live magnitude
                const stored = trace[field];
                if (stored) {
                    const db = trace.shape ? alignTo({ freqs: trace.freqs, db: stored }, live, s.fLow, s.fHigh) : stored;
                    stroke(g, trace.freqs, db, { axes, map, visible, field, color: OVERLAY_COLORS[n % OVERLAY_COLORS.length], dash: [2, 3] });
                }
            });
            const goal = 'magnitude' === field && live ? targetCurve(s.target, live.freqs) : null;
            if (goal) {
                stroke(g, live.freqs, alignTo({ freqs: live.freqs, db: goal }, live, s.fLow, s.fHigh), { axes, map, visible, field, color: '#ffffff', dash: [8, 4] });
            }
            if (!values) {
                continue;
            }
            const sd = this.spread?.[field];
            if (sd) {
                // Mean ± SD of the averaged frames, shaded behind the trace like the take plots
                const upper = [];
                const lower = [];
                this.curves.freqs.forEach((f, i) => {
                    if (visible(f) && null !== values[i]) {
                        upper.push([axes.x(f), axes.y(map(values[i] + sd[i]))]);
                        lower.unshift([axes.x(f), axes.y(map(values[i] - sd[i]))]);
                    }
                });
                g.fillStyle = `${color}33`;
                g.beginPath();
                [...upper, ...lower].forEach(([x, y], n) => (n ? g.lineTo(x, y) : g.moveTo(x, y)));
                g.fill();
            }
            stroke(g, this.curves.freqs, values, { axes, map, visible, field, color, dash: [] });
            const second = this.secondCurves;
            const secondValues = ['magnitude', 'phase'].includes(field) ? blank(second?.[field], second?.coherence, s.blank) : second?.[field];
            if (secondValues && 'ref' !== key) {
                // The second mic: same colour, dashed, no spread
                stroke(g, second.freqs, secondValues, { axes, map, visible, field, color, dash: [6, 4] });
            }
            shown.push([key, color]);
        }
        const items = shown.map(([key, color]) => {
            const item = document.createElement('li');
            item.textContent = this.element.querySelector(`input[name="trace_${key}"]`)?.parentElement?.textContent.trim() ?? key;
            item.style.setProperty('--c', color);
            return item;
        });
        const dashed = (text, colour) => {
            const item = document.createElement('li');
            item.textContent = text;
            item.classList.add('legend__dashed');
            item.style.setProperty('--c', colour);
            return item;
        };
        if (this.secondCurves) {
            items.push(dashed(t("Second mic: input %input% dashed", { input: this.secondCurves.input }), '#bdbdbd'));
        }
        overlays.forEach((trace, n) => items.push(dashed(trace.label, OVERLAY_COLORS[n % OVERLAY_COLORS.length])));
        if (this.curves?.magnitude && targetCurve(s.target, [1000])) {
            items.push(dashed(t("Target %target%", { target: s.target.trim() }), '#ffffff'));
        }
        this.legendTarget.replaceChildren(...items);
        this.drawImpulse();
        this.drawSpectrogram();
    }

    // The mic spectrum over time: newest frame on top, one row per frame, colour over the level range
    drawSpectrogram() {
        const s = this.settings;
        this.spectrogramTarget.hidden = !s.spectrogram;
        const plot = s.spectrogram ? prepare(this.spectrogramTarget) : null;
        if (null === plot) {
            return;
        }
        const { g, width, height } = plot;
        const axes = this.axes({ width, height }, 0, 1);
        const { freqs, history, rows } = this.spectrogram;
        if (freqs) {
            const rowHeight = axes.height / rows;
            // Each band spans from the midpoint to its lower neighbour to the midpoint to its upper one
            const edges = freqs.map((f, i) => [Math.sqrt(f * (freqs[i - 1] ?? f / 2 ** (1 / 12))), Math.sqrt(f * (freqs[i + 1] ?? f * 2 ** (1 / 12)))]);
            history.forEach((levels, row) => {
                freqs.forEach((f, i) => {
                    const [lo, hi] = edges[i];
                    if (hi < s.fLow || lo > s.fHigh) {
                        return;
                    }
                    const x0 = axes.x(Math.max(lo, s.fLow));
                    g.fillStyle = heat(levels[i], s.vLow, s.vHigh);
                    g.fillRect(x0, axes.top + row * rowHeight, axes.x(Math.min(hi, s.fHigh)) - x0 + 0.5, rowHeight + 0.5);
                });
            });
        }
        g.strokeStyle = '#ffffff22';
        g.fillStyle = '#bdbdbd';
        g.font = '11px sans-serif';
        g.textAlign = 'center';
        g.textBaseline = 'top';
        for (const f of GRID_HZ.filter((hz) => hz >= s.fLow && hz <= s.fHigh)) {
            g.beginPath();
            g.moveTo(axes.x(f), axes.top);
            g.lineTo(axes.x(f), axes.top + axes.height);
            g.stroke();
            g.fillText(f >= 1000 ? `${f / 1000}k` : String(f), axes.x(f), axes.top + axes.height + 4);
        }
        g.textAlign = 'right';
        g.textBaseline = 'top';
        g.fillText(t("now"), axes.left - 4, axes.top);
        g.textBaseline = 'bottom';
        g.fillText(`−${Math.round((rows * s.interval) / 1000)} s`, axes.left - 4, axes.top + axes.height);
    }

    // The impulse response (linear, ±1) or the ETC (dB below the peak) over time from the removed delay
    drawImpulse() {
        const mode = this.settings.impulse;
        this.impulseTarget.hidden = 'off' === mode;
        const plot = 'off' === mode ? null : prepare(this.impulseTarget);
        if (null === plot) {
            return;
        }
        const { g, width, height } = plot;
        const etc = 'etc' === mode;
        const [low, high, step, unit] = etc ? [-80, 0, 20, 'dB'] : [-1, 1, 0.5, ''];
        const times = this.response?.times ?? [];
        const [t0, t1] = [times[0] ?? 0, times[times.length - 1] ?? 1];
        const box = { left: 48, top: 10, width: width - 60, height: height - 32 };
        const x = (t) => box.left + (box.width * (t - t0)) / (t1 - t0);
        const y = (v) => box.top + (box.height * (high - Math.min(high, Math.max(low, v)))) / (high - low);
        g.strokeStyle = '#ffffff22';
        g.fillStyle = '#bdbdbd';
        g.lineWidth = 1;
        g.font = '11px sans-serif';
        g.textAlign = 'right';
        g.textBaseline = 'middle';
        for (const v of ticks(low, high, step)) {
            g.beginPath();
            g.moveTo(box.left, y(v));
            g.lineTo(box.left + box.width, y(v));
            g.stroke();
            g.fillText(`${v}${unit}`, box.left - 4, y(v));
        }
        g.textAlign = 'center';
        g.textBaseline = 'top';
        for (const t of ticks(Math.ceil(t0 / 5) * 5, t1, 5)) {
            g.beginPath();
            g.moveTo(x(t), box.top);
            g.lineTo(x(t), box.top + box.height);
            g.stroke();
            g.fillText(`${t} ms`, x(t), box.top + box.height + 4);
        }
        if (!this.response) {
            return;
        }
        const values = etc ? this.response.etc : this.response.ir;
        g.strokeStyle = '#ffee58';
        g.beginPath();
        values.forEach((v, i) => (i ? g.lineTo(x(times[i]), y(v)) : g.moveTo(x(times[i]), y(v))));
        g.stroke();
    }

    axes({ width, height }, low, high) {
        const s = this.settings;
        return new Axes(48, 10, width - 60, height - 32, s.fLow, Math.max(s.fLow * 2, s.fHigh), low, high);
    }
}

function current(frame, s, delay, second) {
    const f = frame.settings;
    return !f || (f.size === s.size && f.window === s.window && f.per_octave === s.perOctave && f.delay === delay && (f.mtw ?? false) === s.mtw && (f.second ?? 0) === second);
}

/** One trace: the pen lifts at blanked points and, for the phase, across a wrap from +180 to −180. */
function stroke(g, freqs, values, { axes, map, visible, field, color, dash }) {
    g.strokeStyle = color;
    g.lineWidth = 'phase' === field ? 1 : 2;
    g.setLineDash(dash);
    g.beginPath();
    let pen = false;
    freqs.forEach((f, i) => {
        if (!visible(f) || null === values[i]) {
            pen = false;
            return;
        }
        const [x, y] = [axes.x(f), axes.y(map(values[i]))];
        if ('phase' === field) {
            const jump = i > 0 && null !== values[i - 1] && Math.abs(values[i] - values[i - 1]) > 180;
            jump || !pen ? g.moveTo(x, y) : g.lineTo(x, y);
        } else {
            pen ? g.lineTo(x, y) : g.moveTo(x, y);
        }
        pen = true;
    });
    g.stroke();
    g.setLineDash([]);
}

function niceStep(span) {
    return span > 80 ? 20 : span > 40 ? 10 : span > 20 ? 6 : 3;
}

function grid(g, axes, step, unit) {
    g.strokeStyle = '#ffffff22';
    g.fillStyle = '#bdbdbd';
    g.lineWidth = 1;
    g.font = '11px sans-serif';
    g.textAlign = 'right';
    g.textBaseline = 'middle';
    for (const v of ticks(axes.vLow, axes.vHigh, step)) {
        const y = axes.y(v);
        g.beginPath();
        g.moveTo(axes.left, y);
        g.lineTo(axes.left + axes.width, y);
        g.stroke();
        g.fillText(`${v}${unit}`, axes.left - 4, y);
    }
    g.textAlign = 'center';
    g.textBaseline = 'top';
    for (const f of GRID_HZ.filter((hz) => hz >= axes.fLow && hz <= axes.fHigh)) {
        const x = axes.x(f);
        g.beginPath();
        g.moveTo(x, axes.top);
        g.lineTo(x, axes.top + axes.height);
        g.stroke();
        g.fillText(f >= 1000 ? `${f / 1000}k` : String(f), x, axes.top + axes.height + 4);
    }
}
