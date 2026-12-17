/**
 * The realtime analyzer's maths in the browser. The server sends per frame, mic and band the mic power, the
 * reference power and the cross spectrum conj(ref)·mic (re, im); here they are averaged over frames per mic and
 * turned into the spectrum (RTA), the transfer function H = Sxy / Sxx and the coherence |Sxy|² / (Sxx·Syy), and
 * into the power average over the mics chosen for it (combine()).
 */

const KEYS = ['mic', 'ref', 're', 'im'];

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
 * The mic entries of a frame, each as a single-mic frame {freqs, input, mic, ref, re, im, rms, delay, polarity}.
 */
export function micFrames(frame) {
    return (frame.mics ?? []).map((entry) => ({ freqs: frame.freqs, ...entry }));
}

/**
 * The power average over mics, from their band sums (averaged over frames or raw): the spectrum is the mean of
 * the mic powers |X|², the transfer magnitude the mean of |H|² = |Sxy|² / Sxx², the coherence the mean of the
 * mics' coherences, the reference the mean of the reference powers, each per band and then in dB. Phase and
 * delay of an average are not defined, so phase is null. power keeps the linear mean mic power for the level
 * meter. Null without a mic.
 */
export function combine(list) {
    if (0 === list.length) {
        return null;
    }
    const n = list.length;
    const freqs = list[0].freqs;
    const mean = (value) => freqs.map((_, i) => list.reduce((sum, sums) => sum + value(sums, i), 0) / n);
    const power = mean((sums, i) => sums.mic[i]);
    const result = { freqs, power, mic: power.map(db), ref: null, magnitude: null, phase: null, coherence: null };
    if (!list.every((sums) => sums.ref && sums.re && sums.im)) {
        return result;
    }
    const cross = (sums, i) => sums.re[i] * sums.re[i] + sums.im[i] * sums.im[i];
    result.ref = mean((sums, i) => sums.ref[i]).map(db);
    result.magnitude = mean((sums, i) => cross(sums, i) / Math.max(sums.ref[i] ** 2, 1e-40)).map(db);
    result.coherence = mean((sums, i) => Math.min(1, cross(sums, i) / Math.max(sums.ref[i] * sums.mic[i], 1e-40)));
    return result;
}

/**
 * The frame averaging of every mic of a capture in one pass per frame: one Averager per mic input, and the
 * spread (SD over frames) of the power average over the chosen mics, tracked from each raw frame's average the
 * way Averager tracks a single mic. Inputs that leave the frame are dropped.
 */
export class MicAverager {
    constructor(mode = 'exp', alpha = 0.3, count = 8) {
        this.options = { mode, alpha, count };
        this.reset();
    }

    reset() {
        this.mics = new Map();
        this.restartSpread();
    }

    /** Forgets the average's spread, for another choice of mics in it. */
    restartSpread() {
        this.total = new Averager(this.options.mode, this.options.alpha, this.options.count);
        this.bands = null;
        this.spread = null;
    }

    /** Takes {mode, alpha, count} for every mic and the average. */
    configure(options) {
        Object.assign(this.options, options);
        for (const averager of [...this.mics.values(), this.total]) {
            Object.assign(averager, this.options);
        }
    }

    /**
     * Adds one frame for all its mics; inAverage(input) says whether a mic is part of the average.
     *
     * @returns {Map<number, object>} the averaged band sums by input, in the frame's order
     */
    add(frame, inAverage = () => true) {
        const entries = micFrames(frame);
        const inputs = new Set(entries.map((entry) => entry.input));
        for (const input of [...this.mics.keys()]) {
            if (!inputs.has(input)) {
                this.mics.delete(input);
            }
        }
        const averages = new Map();
        for (const entry of entries) {
            if (!this.mics.has(entry.input)) {
                this.mics.set(entry.input, new Averager(this.options.mode, this.options.alpha, this.options.count));
            }
            averages.set(entry.input, this.mics.get(entry.input).add(entry));
        }
        const curves = combine(entries.filter((entry) => inAverage(entry.input)));
        if (curves && this.bands !== curves.freqs.length) {
            this.total.reset();
            this.bands = curves.freqs.length;
        }
        this.spread = curves ? this.total.track(curves) : null;
        return averages;
    }

    /** The spread of one mic over the averaged frames, as Averager.spread. */
    micSpread(input) {
        return this.mics.get(input)?.spread ?? null;
    }
}

/**
 * The spectrogram row of a raw frame in dB: the chosen mic input, or the power average over the mics in the
 * average (all mics when none is) for any other choice.
 */
export function rowLevels(frame, choice, inAverage = () => true) {
    const entries = micFrames(frame);
    const one = entries.find((entry) => String(entry.input) === String(choice));
    if (one) {
        return derive(one).mic;
    }
    const chosen = entries.filter((entry) => inAverage(entry.input));
    return combine(chosen.length ? chosen : entries)?.mic ?? [];
}

/**
 * The mic inputs typed into the capture form ("1, 2, 3" or "1 2 3"), null for anything else or one twice.
 *
 * @returns {number[]|null}
 */
export function parseMics(text) {
    const parts = String(text).split(/[\s,;]+/).filter(Boolean);
    if (0 === parts.length || parts.some((part) => !/^\d{1,2}$/.test(part))) {
        return null;
    }
    const mics = parts.map(Number);
    return new Set(mics).size === mics.length ? mics : null;
}

/** Removed delays by input as the frame API's delays parameter, "1:120,2:96", inputs rising; "" for none. */
export function delayParam(delays) {
    return Object.entries(delays ?? {})
        .map(([input, samples]) => [Number(input), Number(samples)])
        .sort((a, b) => a[0] - b[0])
        .map(([input, samples]) => `${input}:${samples}`)
        .join(',');
}

/**
 * The per-mic view choices {hidden: [inputs], excluded: [inputs]} as kept in the preferences: a mic is shown and
 * in the average unless listed, so a new input starts with both.
 */
export function micChoice(choices, input) {
    return { shown: !(choices.hidden ?? []).includes(input), average: !(choices.excluded ?? []).includes(input) };
}

/** The choices with one toggle of one input set; role is "shown" or "average". */
export function setMicChoice(choices, input, role, on) {
    const key = 'shown' === role ? 'hidden' : 'excluded';
    const rest = (choices[key] ?? []).filter((other) => other !== input);
    return { ...choices, [key]: on ? rest : [...rest, input].sort((a, b) => a - b) };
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

    /** The frequency at x, the inverse of x(). */
    f(x) {
        return this.fLow * (this.fHigh / this.fLow) ** ((x - this.left) / this.width);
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
 * The choices of the followed takes: one per take with known mics, value its source, showing all its mics;
 * newest take last.
 *
 * @param {Array<{source: string, name: string, mics: number[]}>} takes
 * @param {string} input the word for an input
 * @returns {Array<{value: string, text: string}>}
 */
export function takeOptions(takes, input = 'input') {
    return takes.filter((take) => take.mics.length).map((take) => ({ value: take.source, text: `${take.name} · ${input} ${take.mics.join(', ')}` }));
}
