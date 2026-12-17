import { t } from '../lib/i18n.js';
import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';
import { prepare } from '../lib/eq.js';
import { readPref, writePref } from '../lib/prefs.js';
import { Axes, MicAverager, bandLevel, combine, delayMs, delayParam, derive, meterReading, micChoice, parseMics, rowLevels, setMicChoice, takeOptions, ticks } from '../lib/analyzer.js';
import { Waterfall } from '../lib/spectrogram.js';

// key, curve, colour of a single mic and of the average, plot, line dash of the thin per-mic traces
const TRACES = [
    ['mic', 'mic', '#ffee58', 'magnitude', [5, 3]],
    ['ref', 'ref', '#9e9e9e', 'magnitude', null],
    ['mag', 'magnitude', '#40c4ff', 'magnitude', []],
    ['phase', 'phase', '#ff8a65', 'phase', []],
    ['coh', 'coherence', '#69f0ae', 'phase', [1, 3]],
];
// One colour per mic of a multi-mic capture, apart from the trace colours of the average
const MIC_COLORS = ['#f48fb1', '#b39ddb', '#80deea', '#ffcc80', '#a5d6a7', '#bcaaa4', '#ef9a9a', '#9fa8da'];
const MICS_PREF = 'analyzer.mics';
const WATCH = 2000;
const GRID_HZ = [20, 50, 100, 200, 500, 1000, 2000, 5000, 10000, 20000];

/**
 * The realtime analyzer page. Start runs the capture of one or more mics on the board; then the page polls
 * /api/analyzer/frame, averages the band sums of every mic and draws the spectrum, and with a reference the
 * transfer magnitude (on the level axis shifted to 0 dB at the top third), the phase and the coherence. With
 * several mics each mic is a thin trace in its own colour and the power average over the mics chosen for it a bold
 * one; per mic two toggles, kept in the preferences, choose shown and in the average. The phase has no average.
 * With "Follow measurements" on, an idle page watches /api/analyzer every WATCH ms and shows the analyzer as soon
 * as a take starts it. Below the spectrum the spectrogram draws each new frame's average or one mic as one row
 * (lib/spectrogram.js). While the browser tab is hidden nothing is drawn.
 */
export default class extends Controller {
    static targets = ['status', 'follow', 'take', 'capture', 'devices', 'source', 'sourceLabel', 'startButton', 'stopButton', 'delay', 'magnitude', 'spectrogram', 'spectrogramMic', 'phase', 'legend', 'mics', 'view', 'meter', 'meterLevel', 'meterDeviation'];
    static values = { input: String, shown: String, inAverage: String, average: String };

    connect() {
        this.averager = new MicAverager();
        this.averages = new Map();
        this.curves = null;
        this.delays = {};
        this.origin = null;
        this.frame = null;
        this.inputs = '';
        this.choices = readPref(MICS_PREF, {});
        this.inAverage = (input) => micChoice(this.choices, input).average;
        this.waterfall = new Waterfall(this.spectrogramTarget);
        this.configure();
        this.resize = new ResizeObserver(() => {
            this.draw();
            this.drawSpectrogram();
        });
        this.resize.observe(this.magnitudeTarget);
        this.resize.observe(this.spectrogramTarget);
        // A hidden browser tab draws nothing and only buffers spectrogram rows; shown again it redraws
        this.shown = () => {
            if (!document.hidden) {
                this.draw();
                this.drawSpectrogram();
            }
        };
        document.addEventListener('visibilitychange', this.shown);
        this.load();
    }

    disconnect() {
        this.resize?.disconnect();
        document.removeEventListener('visibilitychange', this.shown);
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
        const mics = parseMics(form.mics.value);
        if (null === mics) {
            this.say(t("Enter the mic inputs as numbers separated by commas, each once."));
            return;
        }
        try {
            await api('analyzer/start', {
                device: form.device.value,
                mics,
                reference: '' === form.reference.value ? null : Number(form.reference.value),
            });
            this.averager.reset();
            this.waterfall.clear();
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

    /** Shows every mic of the chosen take; the toggles choose among them. */
    async selectTake() {
        try {
            this.showTakes(await api('analyzer/select', { source: this.takeTarget.value }));
            this.averager.reset();
            this.waterfall.clear();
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
            this.takeTarget.value = status.selected.source;
        }
        if (status.running) {
            const form = this.captureTarget.elements;
            form.mics.value = (status.mics ?? []).join(', ');
            form.reference.value = status.reference ?? '';
        }
    }

    /** While idle with "Follow measurements" on: shows the analyzer once a take starts it. */
    async watch() {
        clearTimeout(this.watcher);
        if (this.active || !this.followTarget.checked) {
            return;
        }
        try {
            const data = await api('analyzer', undefined, 'GET');
            if (data.running && !this.active) {
                this.showTakes(data);
                this.averager.reset();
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

    /** Removes each mic's last found delay from it. */
    findDelay() {
        const found = (this.frame?.mics ?? []).filter((mic) => null !== mic.delay);
        if (found.length) {
            this.delays = Object.fromEntries(found.map((mic) => [mic.input, mic.delay]));
            this.averager.reset();
        }
    }

    zeroDelay() {
        this.delays = {};
        this.averager.reset();
    }

    /** One mic's toggle "shown" or "in the average" changed; kept per browser. */
    toggleMic(event) {
        const box = event.target;
        if (!box.dataset.role) {
            return;
        }
        this.choices = setMicChoice(this.choices, Number(box.dataset.input), box.dataset.role, box.checked);
        writePref(MICS_PREF, this.choices);
        if ('average' === box.dataset.role) {
            this.averager.restartSpread();
        }
        this.curves = this.derived();
        if (this.frame) {
            this.meter();
        }
        this.draw();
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
            traces: new Set(TRACES.map(([key]) => key).filter((key) => f[`trace_${key}`].checked)),
        };
        this.spectrogramTarget.hidden = !f.spectrogram.checked;
        if (f.spectrogram_mic.value !== this.rowSource) {
            // Rows of another source would mix in the image
            this.rowSource = f.spectrogram_mic.value;
            this.waterfall.clear();
        }
        this.drawSpectrogram();
        this.averager.configure({ mode: f.mode.value, alpha: Number(f.alpha.value), count: Number(f.count.value) });
        if (fft !== this.fft) {
            this.fft = fft;
            this.averager.reset();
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
        const s = this.settings;
        try {
            const data = await api(`analyzer/frame?size=${s.size}&window=${s.window}&per_octave=${s.perOctave}&delay=0&delays=${delayParam(this.delays)}&interval=${s.interval / 1000}`, undefined, 'GET');
            const origin = data.frame ? `${data.frame.source}|${data.frame.reference_source}` : this.origin;
            if (origin !== this.origin) {
                // aplay starts each take at another offset: a delay found before does not apply
                this.origin = origin;
                this.zeroDelay();
            }
            if (data.frame?.error) {
                // A followed take that lacks the analyzer's inputs
                this.say(data.frame.error);
            } else if (data.frame?.mics && current(data.frame, s, this.delays) && data.frame.seq !== this.seq) {
                // The worker computes once per interval for every browser: skip a frame seen before or of older settings
                this.seq = data.frame.seq;
                this.frame = data.frame;
                // One pass over all mics; the toggles and spectrogram choice follow the frame's inputs
                this.averages = this.averager.add(data.frame, this.inAverage);
                this.showMics();
                // The raw frame, not the average: the spectrogram shows how the spectrum moves
                this.waterfall.add({ freqs: data.frame.freqs, levels: rowLevels(data.frame, this.rowSource, this.inAverage), seq: data.frame.seq, interval: data.frame.settings?.interval ?? s.interval / 1000 });
                this.curves = this.derived();
                this.meter();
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

    text(frame) {
        const several = frame.mics.length > 1;
        const label = (mic) => (several ? `${this.inputValue} ${mic.input}: ` : '');
        const parts = [
            t("RMS %rms% dBFS", { rms: frame.mics.map((mic) => (several ? `${mic.input}: ${mic.rms}` : mic.rms)).join(' / ') }),
            t("FFT %ms% ms on the board", { ms: frame.compute_ms }),
        ];
        for (const mic of frame.mics.filter((entry) => null !== entry.delay)) {
            parts.push(label(mic) + t("Delay found %found% ms, removed %removed% ms, polarity %polarity%", {
                found: delayMs(mic.delay).toFixed(2),
                removed: delayMs(this.delays[mic.input] ?? 0).toFixed(2),
                polarity: mic.polarity > 0 ? '+' : '−',
            }));
        }
        if ('played' === frame.reference_source) {
            parts.push(t("Reference: played signal"));
        }
        return parts.join(' · ');
    }

    /**
     * The curves to draw: per mic {input, color, curves, spread} in the frame's order, and the power average over
     * the mics in it with the SD of the average over frames.
     */
    derived() {
        const mics = [...this.averages].map(([input, sums], index) => ({
            input, sums, color: MIC_COLORS[index % MIC_COLORS.length], curves: derive(sums), spread: this.averager.micSpread(input),
        }));
        return { mics, average: combine(mics.filter((mic) => this.inAverage(mic.input)).map((mic) => mic.sums)), spread: this.averager.spread };
    }

    /** Builds the per-mic toggles and the spectrogram's mic choice once the frame's inputs change. */
    showMics() {
        const inputs = this.frame.mics.map((mic) => mic.input);
        if (inputs.join(',') === this.inputs) {
            return;
        }
        this.inputs = inputs.join(',');
        const rows = inputs.map((input, index) => {
            const row = document.createElement('span');
            row.className = 'analyzer__mic';
            row.style.setProperty('--c', MIC_COLORS[index % MIC_COLORS.length]);
            const name = document.createElement('b');
            name.textContent = `${this.inputValue} ${input}`;
            const choice = micChoice(this.choices, input);
            row.append(name, this.micToggle(input, 'shown', this.shownValue, choice.shown), this.micToggle(input, 'average', this.inAverageValue, choice.average));
            return row;
        });
        this.micsTarget.replaceChildren(...rows);
        this.micsTarget.hidden = inputs.length < 2;
        const select = this.spectrogramMicTarget;
        const chosen = select.value;
        select.replaceChildren(select.options[0], ...inputs.map((input) => new Option(`${this.inputValue} ${input}`, String(input))));
        select.value = inputs.map(String).includes(chosen) ? chosen : '';
        select.closest('label').hidden = inputs.length < 2;
        if (select.value !== this.rowSource) {
            this.rowSource = select.value;
            this.waterfall.clear();
        }
    }

    micToggle(input, role, text, checked) {
        const label = document.createElement('label');
        const box = document.createElement('input');
        Object.assign(box, { type: 'checkbox', checked });
        Object.assign(box.dataset, { input: String(input), role });
        label.append(box, ` ${text}`);
        return label;
    }

    /** The level-to-target meter: the level of the mics in the average (all when none is) in its band against the target. */
    meter() {
        const sums = [...this.averages].filter(([input]) => this.inAverage(input)).map(([, average]) => average);
        const average = combine(sums.length ? sums : [...this.averages.values()]);
        const f = this.meterTarget.elements;
        const level = null === average ? null : bandLevel({ freqs: average.freqs, mic: average.power }, Number(f.m_low.value), Number(f.m_high.value));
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

    /** Redraws the whole spectrogram; new rows draw themselves in Waterfall.add(). */
    drawSpectrogram() {
        const s = this.settings;
        this.waterfall.render({ fLow: s.fLow, fHigh: s.fHigh, vLow: s.vLow, vHigh: s.vHigh });
    }

    /**
     * Draws the plots: one mic as before (each trace with its SD band); several mics thin in their colours, one
     * line style per trace, and the average bold in the trace colours with its SD band. Nothing while hidden.
     */
    draw() {
        const s = this.settings;
        if (document.hidden) {
            return;
        }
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
        const c = this.curves;
        const shown = [];
        const label = (key) => this.element.querySelector(`input[name="trace_${key}"]`)?.parentElement?.textContent.trim() ?? key;
        const draw = (field, target, values, style) => {
            const map = { magnitude: (v) => v + transferOffset, coherence: (v) => -180 + 360 * v }[field] ?? ((v) => v);
            trace(views[target].canvas.g, views[target].axes, c.mics[0].curves.freqs, values, map, { ...style, wrap: 'phase' === field, fLow: s.fLow, fHigh: s.fHigh });
        };
        if (c?.mics.length === 1) {
            const [mic] = c.mics;
            for (const [key, field, color, target] of TRACES) {
                if (s.traces.has(key) && mic.curves[field]) {
                    draw(field, target, mic.curves[field], { color, width: 'phase' === field ? 1 : 2, sd: mic.spread?.[field] });
                    shown.push([label(key), color]);
                }
            }
        } else if (c?.mics.length) {
            for (const mic of c.mics.filter((entry) => micChoice(this.choices, entry.input).shown)) {
                for (const [key, field, , target, dash] of TRACES) {
                    if (null !== dash && s.traces.has(key) && mic.curves[field]) {
                        draw(field, target, mic.curves[field], { color: mic.color, width: 1, dash });
                    }
                }
                shown.push([`${this.inputValue} ${mic.input}`, mic.color]);
            }
            for (const [key, field, color, target] of TRACES) {
                if (s.traces.has(key) && c.average?.[field]) {
                    draw(field, target, c.average[field], { color, width: 2.5, sd: c.spread?.[field] });
                    shown.push([`${this.averageValue}: ${label(key)}`, color]);
                }
            }
        }
        this.legendTarget.replaceChildren(...shown.map(([text, color]) => {
            const item = document.createElement('li');
            item.textContent = text;
            item.style.setProperty('--c', color);
            return item;
        }));
    }

    axes({ width, height }, low, high) {
        const s = this.settings;
        return new Axes(48, 10, width - 60, height - 32, s.fLow, Math.max(s.fLow * 2, s.fHigh), low, high);
    }
}

function current(frame, s, delays) {
    const f = frame.settings;
    return !f || (f.size === s.size && f.window === s.window && f.per_octave === s.perOctave && 0 === f.delay && delayParam(f.delays) === delayParam(delays));
}

/**
 * One curve over the visible frequencies: the SD band (sd) shaded behind it, a dash pattern, and for the phase
 * (wrap) no line across a jump from +180 to −180.
 */
function trace(g, axes, freqs, values, map, { color, width, dash = [], sd = null, wrap = false, fLow, fHigh }) {
    const visible = (f) => f >= fLow && f <= fHigh;
    if (sd) {
        // Mean ± SD of the averaged frames, shaded behind the trace like the take plots
        const upper = [];
        const lower = [];
        freqs.forEach((f, i) => {
            if (visible(f)) {
                upper.push([axes.x(f), axes.y(map(values[i] + sd[i]))]);
                lower.unshift([axes.x(f), axes.y(map(values[i] - sd[i]))]);
            }
        });
        g.fillStyle = `${color}33`;
        g.beginPath();
        [...upper, ...lower].forEach(([x, y], n) => (n ? g.lineTo(x, y) : g.moveTo(x, y)));
        g.fill();
    }
    g.strokeStyle = color;
    g.lineWidth = width;
    g.setLineDash(dash);
    g.beginPath();
    let pen = false;
    freqs.forEach((f, i) => {
        if (!visible(f)) {
            return;
        }
        const [x, y] = [axes.x(f), axes.y(map(values[i]))];
        const jump = wrap && i > 0 && Math.abs(values[i] - values[i - 1]) > 180;
        jump || !pen ? g.moveTo(x, y) : g.lineTo(x, y);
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
