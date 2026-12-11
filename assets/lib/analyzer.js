/**
 * The realtime analyzer's maths in the browser. The server sends per frame and band the mic power, the reference
 * power and the cross spectrum conj(ref)·mic (re, im); here they are averaged over frames and turned into the
 * spectrum (RTA), the transfer function H = Sxy / Sxx and the coherence |Sxy|² / (Sxx·Syy). The frame's impulse
 * response (ir) and its Hilbert transform (irh) are averaged the same way, see impulse().
 */

const KEYS = ['mic', 'ref', 're', 'im', 'ir', 'irh'];

/** Impulse response samples before the removed delay, as AnalyzerFrame::IR_PRE */
export const IR_PRE = 64;

/**
 * Averages frames: "exp" weights the newest frame with alpha, "fixed" is the plain mean of the last count frames,
 * "none" shows the newest alone. A frame with other bands (resolution changed) starts over. Beside the average it
 * keeps the spread: the SD in dB of each frame's derived curves (mic, ref, magnitude) over the same frames, plain
 * for "fixed" and exponentially weighted for "exp"; null for "none" or a single frame.
 */
export class Averager {
    constructor(mode = 'exp', alpha = 0.3, count = 8) {
        Object.assign(this, { mode, alpha, count });
        this.reset();
    }

    reset() {
        this.frames = [];
        this.average = null;
        this.curves = [];
        this.ew = null;
        this.spread = null;
    }

    add(frame) {
        if (this.average && this.average.freqs.length !== frame.freqs.length) {
            this.reset();
        }
        if ('fixed' === this.mode) {
            this.frames.push(frame);
            this.frames.splice(0, Math.max(0, this.frames.length - this.count));
            this.average = mean(this.frames);
        } else if ('exp' === this.mode && this.average) {
            const a = this.alpha;
            const next = { freqs: frame.freqs };
            for (const key of KEYS) {
                next[key] = frame[key] && this.average[key] ? frame[key].map((v, i) => a * v + (1 - a) * this.average[key][i]) : frame[key];
            }
            this.average = next;
        } else {
            this.average = { freqs: frame.freqs, ...Object.fromEntries(KEYS.map((key) => [key, frame[key]])) };
        }
        this.spread = this.track(derive(frame));
        return this.average;
    }

    /** Updates and returns the per-band SD in dB of the derived curves. */
    track(curves) {
        if ('fixed' === this.mode) {
            this.curves.push(curves);
            this.curves.splice(0, Math.max(0, this.curves.length - this.count));
            return this.curves.length < 2 ? null : Object.fromEntries(SPREAD.map((key) => [key, sd(this.curves.map((c) => c[key]))]));
        }
        if ('exp' !== this.mode) {
            return null;
        }
        const first = null === this.ew;
        this.ew ??= {};
        const a = this.alpha;
        for (const key of SPREAD) {
            const x = curves[key];
            const state = this.ew[key];
            if (!x || !state) {
                this.ew[key] = x ? { mean: [...x], variance: x.map(() => 0) } : null;
                continue;
            }
            x.forEach((v, i) => {
                // West's exponentially weighted variance
                const diff = v - state.mean[i];
                state.mean[i] += a * diff;
                state.variance[i] = (1 - a) * (state.variance[i] + a * diff * diff);
            });
        }
        return first ? null : Object.fromEntries(SPREAD.map((key) => [key, this.ew[key]?.variance.map(Math.sqrt) ?? null]));
    }
}

const SPREAD = ['mic', 'ref', 'magnitude'];

/** Sample SD per band of equal-length arrays; null when any of them is missing. */
function sd(rows) {
    if (rows.some((row) => !row)) {
        return null;
    }
    const n = rows.length;
    return rows[0].map((_, i) => {
        const m = rows.reduce((sum, row) => sum + row[i], 0) / n;
        return Math.sqrt(rows.reduce((sum, row) => sum + (row[i] - m) ** 2, 0) / (n - 1));
    });
}

function mean(frames) {
    const last = frames[frames.length - 1];
    const result = { freqs: last.freqs };
    for (const key of KEYS) {
        result[key] = frames.every((f) => f[key])
            ? last[key].map((_, i) => frames.reduce((sum, f) => sum + f[key][i], 0) / frames.length)
            : last[key];
    }
    return result;
}

const db = (power) => 10 * Math.log10(Math.max(power, 1e-20));

/**
 * The curves of an average: mic and ref spectrum in dBFS, and with a reference the transfer magnitude in dB, the
 * phase in degrees (−180…180) and the coherence 0…1.
 */
export function derive(average) {
    const result = { freqs: average.freqs, mic: average.mic.map(db), ref: null, magnitude: null, phase: null, coherence: null };
    if (!average.ref || !average.re || !average.im) {
        return result;
    }
    const cross = average.re.map((re, i) => re * re + average.im[i] * average.im[i]);
    result.ref = average.ref.map(db);
    result.magnitude = cross.map((c, i) => db(c / Math.max(average.ref[i] ** 2, 1e-40)));
    result.phase = average.re.map((re, i) => (Math.atan2(average.im[i], re) * 180) / Math.PI);
    result.coherence = cross.map((c, i) => Math.min(1, c / Math.max(average.ref[i] * average.mic[i], 1e-40)));
    return result;
}

/**
 * Coherence blanking: the values with null where the coherence is below the threshold, as Smaart hides unreliable
 * transfer data. A threshold of 0 or no coherence keeps every value.
 */
export function blank(values, coherence, threshold) {
    if (!values || !coherence || threshold <= 0) {
        return values;
    }
    return values.map((v, i) => (coherence[i] < threshold ? null : v));
}

/**
 * The phase without a residual delay of a fraction of a sample: the board's delay line removes whole samples, and
 * the parabolic peak of the delay search leaves up to half a sample, 37.5° at 10 kHz. Adds 360·f·fraction/rate
 * degrees and wraps to −180…180.
 */
export function removeFraction(phase, freqs, fraction, rate = 48000) {
    if (!phase || !fraction) {
        return phase;
    }
    return phase.map((p, i) => {
        const shifted = p + (360 * freqs[i] * fraction) / rate;
        return shifted - 360 * Math.round(shifted / 360);
    });
}

/**
 * Delay tracking: what a frame's delay search means for the removed delay. The whole frames go to the board's
 * delay line, which resets the average only when they change; the fraction is a browser phase correction and
 * follows every search. Null without a search result.
 */
export function tracked(frame, delaySamples) {
    if (null === (frame.delay ?? null)) {
        return null;
    }
    return { delay: frame.delay, fraction: (frame.delay_fine ?? frame.delay) - frame.delay, reset: frame.delay !== delaySamples };
}

/**
 * The impulse response view of an average: time in ms from the removed delay, the response scaled to its largest
 * magnitude (±1), and the ETC, the envelope energy ir² + irh² in dB below its peak, floored at −120 dB. Null
 * without a reference.
 */
export function impulse(average, rate = 48000) {
    if (!average.ir || !average.irh) {
        return null;
    }
    const peak = average.ir.reduce((max, v) => Math.max(max, Math.abs(v)), 1e-20);
    const energy = average.ir.map((v, i) => v * v + average.irh[i] * average.irh[i]);
    const top = energy.reduce((max, e) => Math.max(max, e), 1e-40);
    return {
        times: average.ir.map((_, i) => (1000 * (i - IR_PRE)) / rate),
        ir: average.ir.map((v) => v / peak),
        etc: energy.map((e) => Math.max(-120, 10 * Math.log10(Math.max(e / top, 1e-12)))),
    };
}

/**
 * The spectrograph's history: the mic spectrum in dB of every new frame, newest first, at most `rows` of them. A
 * frame with other bands starts over.
 */
export class Spectrogram {
    constructor(rows = 120) {
        this.rows = rows;
        this.reset();
    }

    reset() {
        this.freqs = null;
        this.history = [];
    }

    add(freqs, levels) {
        if (this.freqs && this.freqs.length !== freqs.length) {
            this.reset();
        }
        this.freqs = freqs;
        this.history.unshift(levels);
        this.history.length = Math.min(this.history.length, this.rows);
    }
}

const VIRIDIS = [[68, 1, 84], [59, 82, 139], [33, 145, 140], [94, 201, 98], [253, 231, 37]];

/** The viridis colour of a level between low and high, clamped, as rgb(). */
export function heat(level, low, high) {
    const t = Math.min(1, Math.max(0, (level - low) / Math.max(high - low, 1e-9))) * (VIRIDIS.length - 1);
    const i = Math.min(VIRIDIS.length - 2, Math.floor(t));
    const f = t - i;
    const [r, g, b] = VIRIDIS[i].map((c, k) => Math.round(c + f * (VIRIDIS[i + 1][k] - c)));
    return `rgb(${r}, ${g}, ${b})`;
}

/** Samples to milliseconds at the capture rate. */
export function delayMs(samples, rate = 48000) {
    return (1000 * samples) / rate;
}

/** A log frequency, linear value plot area with configurable ranges. */
export class Axes {
    constructor(left, top, width, height, fLow, fHigh, vLow, vHigh) {
        Object.assign(this, { left, top, width, height, fLow, fHigh, vLow, vHigh });
    }

    x(f) {
        return this.left + (this.width * Math.log(f / this.fLow)) / Math.log(this.fHigh / this.fLow);
    }

    y(v) {
        const clamped = Math.max(this.vLow, Math.min(this.vHigh, v));
        return this.top + (this.height * (this.vHigh - clamped)) / (this.vHigh - this.vLow);
    }
}

/** Gridline values from low to high in steps, for an axis. */
export function ticks(low, high, step) {
    const values = [];
    for (let v = Math.ceil(low / step) * step; v <= high + 1e-9; v += step) {
        values.push(Math.round(v * 1e6) / 1e6);
    }
    return values;
}

/**
 * The live level-to-target meter's level: the mic power summed over the bands from fLow to fHigh in dBFS, null
 * without a band in range.
 */
export function bandLevel(average, fLow, fHigh) {
    let sum = 0;
    let bands = 0;
    average.freqs.forEach((f, i) => {
        if (f >= fLow && f <= fHigh) {
            sum += average.mic[i];
            bands++;
        }
    });
    return bands ? db(sum) : null;
}

/**
 * The meter's deviation from the target and the direction to turn the gain; within the tolerance the reading is OK.
 */
export function meterReading(level, target, tolerance) {
    const deviation = level - target;
    const ok = Math.abs(deviation) <= tolerance;
    return { deviation, ok, arrow: ok ? '✓' : deviation > 0 ? '▼' : '▲' };
}

/**
 * The choices of the followed takes: one per take and mic input, value "mic:source", newest take last.
 *
 * @param {Array<{source: string, name: string, mics: number[]}>} takes
 * @param {string} input the word for an input
 * @returns {Array<{value: string, text: string}>}
 */
export function takeOptions(takes, input = 'input') {
    return takes.flatMap((take) => take.mics.map((mic) => ({ value: `${mic}:${take.source}`, text: `${take.name} · ${input} ${mic}` })));
}

/**
 * The analyzer capture of a tuning session's rig: its capture device and mic input, and the reference input of a
 * device rig. A laptop rig has none, its reference is the played signal of each take.
 */
export function rigCapture(rig) {
    if (!rig || !rig.capture) {
        return null;
    }
    return {
        device: rig.capture,
        mic: Number(rig.mic_channel) || 1,
        reference: 'device' === rig.rig && rig.reference_input ? Number(rig.reference_input) : null,
    };
}

/** Most stored traces kept per browser; the oldest goes first */
export const MAX_TRACES = 12;

/** The curves a stored trace keeps, rounded to 0.01 so a dozen fit the browser's storage easily */
const STORED = ['mic', 'magnitude', 'phase', 'coherence'];

/**
 * The stored traces with a snapshot of averaged curves (derive()) added as the newest, as Smaart's "capture trace".
 * A trace with the same id replaces the older one, so a new prediction takes the place of the last.
 */
export function storeTrace(traces, curves, label, id) {
    const trace = { id, label, freqs: [...curves.freqs] };
    for (const key of STORED) {
        if (curves[key]) {
            trace[key] = curves[key].map((v) => (null === v ? null : Math.round(v * 100) / 100));
        }
    }
    return [...traces.filter((t) => t.id !== id), trace].slice(-MAX_TRACES);
}

/**
 * A target curve in dB on $freqs: "flat" or "tilt:<dB per octave>" around 1 kHz, as the auto EQ's TargetCurve.
 * Null for anything else.
 */
export function targetCurve(spec, freqs) {
    const text = String(spec ?? '').trim();
    const tilt = 'flat' === text ? 0 : /^tilt:([-+]?\d+(?:\.\d+)?)$/.exec(text)?.[1];
    if (undefined === tilt) {
        return null;
    }
    return freqs.map((f) => Number(tilt) * Math.log2(f / 1000) + 0);
}

/**
 * A shape (target or prediction, relative dB) moved onto the live trace: by the mean difference to the live values
 * at the nearest live frequency, over $low..$high. Unmoved without live values there.
 */
export function alignTo(shape, live, low = 100, high = 10000) {
    const differences = [];
    shape.freqs.forEach((f, i) => {
        if (f < low || f > high || null === shape.db[i] || !live?.values) {
            return;
        }
        let nearest = 0;
        live.freqs.forEach((g, k) => {
            if (Math.abs(Math.log(g / f)) < Math.abs(Math.log(live.freqs[nearest] / f))) {
                nearest = k;
            }
        });
        if (null !== live.values[nearest] && undefined !== live.values[nearest]) {
            differences.push(live.values[nearest] - shape.db[i]);
        }
    });
    if (0 === differences.length) {
        return shape.db;
    }
    const offset = differences.reduce((a, b) => a + b, 0) / differences.length;
    return shape.db.map((v) => (null === v ? null : v + offset));
}
