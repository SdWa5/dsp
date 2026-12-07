import { t } from './i18n.js';
import { describeSetting } from './history.js';
import { format } from './scale.js';

/**
 * Data preparation of the tuning wizard, without the DOM: change tables, live events, plot series. The page
 * (tuning_controller.js) only renders what these return.
 */

/** Steps 3 to 7 that measure and propose, with the groups each one names. */
export const PROPOSE_STEPS = {
    eq: ['group'],
    level: ['a', 'b', 'offset'],
    align: ['a', 'b'],
    phase: ['a', 'b'],
    system: [],
};

/** Curves of a proposal or verify, drawn in this order. */
export const SERIES = [
    ['a', '#9e9e9e', [4, 3]],
    ['b', '#bdbdbd', [2, 3]],
    ['base', '#757575', []],
    ['before', '#ff8a65', []],
    ['predicted', '#69f0ae', []],
    ['verified', '#40c4ff', []],
];

const yesNo = (value) => (value ? t("On") : t("Off"));

/**
 * One state value at a HistoryPatch path as the editor shows it.
 *
 * @param {string} path  such as outputs.1.peq.3.freq
 * @param {*}      value raw state value
 * @param {object} labels Labels constants of the page (SLOPES, PEQ_TYPES, COMP_RATIOS)
 */
export function formatChange(path, value, labels = {}) {
    const parts = path.split('.');
    const last = parts.at(-1);
    const parent = parts.at(-2);
    if (null === value || undefined === value) {
        return '–';
    }
    if ('phase' === last) {
        return value ? t("Inverted") : t("Normal");
    }
    if ('boolean' === typeof value) {
        return yesNo(value);
    }
    if ('freq' === last) {
        return format('hz', value);
    }
    if ('q' === last) {
        return format('q', value);
    }
    if ('gain' === last) {
        return format('peq' === parts.at(-3) ? 'peq' : 'gain', value);
    }
    if ('type' === last && 'peq' === parts.at(-3)) {
        return labels.PEQ_TYPES?.[value] ?? String(value);
    }
    if ('slope' === last && ['hpf', 'lpf'].includes(parent)) {
        return labels.SLOPES?.[value] ?? String(value);
    }
    if ('ratio' === last && 'comp' === parent) {
        return format('ratio', value, null, labels);
    }
    if ('delay' === last) {
        return t("%samples% samples (%ms% ms)", { samples: value, ms: (value / 48).toFixed(2) });
    }
    return String(value);
}

/**
 * Rows of the change table: setting, from, to; the values read back after apply when given.
 *
 * @param {Array<{path: string, before: *, after: *}>} changes
 * @param {object|null} applied path => value read back
 */
export function changeRows(changes, labels = {}, applied = null) {
    return (changes ?? []).map(({ path, before, after }) => ({
        path,
        setting: describeSetting(path),
        from: formatChange(path, before, labels),
        to: formatChange(path, after, labels),
        read: null === applied ? null : formatChange(path, applied[path], labels),
        differs: null !== applied && JSON.stringify(applied[path]) !== JSON.stringify(after),
    }));
}

/** The empty view of the live panel. */
export function emptyLive() {
    return { seq: 0, step: null, shots: 0, phase: null, shot: null, k: 0, elapsed: 0, total: 0, rms: null, spectrum: null, responses: [], error: null };
}

/**
 * Folds polled events into the live view. A start event begins a new take; events at or below the view's seq
 * are ignored, so a repeated poll changes nothing.
 */
export function foldLive(view, events) {
    let next = view;
    for (const event of events ?? []) {
        if (event.seq <= next.seq) {
            continue;
        }
        next = { ...next, seq: event.seq, phase: event.phase };
        if ('start' === event.phase) {
            next = { ...emptyLive(), seq: event.seq, phase: 'start', step: event.step, shots: event.shots };
        } else if ('record' === event.phase) {
            next = { ...next, shot: event.shot, k: event.k, elapsed: event.elapsed, total: event.total, rms: event.rms, spectrum: event.spectrum };
        } else if ('shot' === event.phase) {
            next = { ...next, shot: event.shot, k: event.k, responses: [...next.responses.filter((r) => r.k !== event.k), { shot: event.shot, k: event.k, ...event.response }] };
        } else if ('error' === event.phase) {
            next = { ...next, error: event.message };
        }
    }
    return next;
}

/** One status line for the live view. */
export function liveText(view) {
    if (null === view.phase) {
        return '';
    }
    if ('error' === view.phase) {
        return t("The take failed: %message%", { message: view.error });
    }
    if ('done' === view.phase) {
        return t("Take done.");
    }
    if ('start' === view.phase) {
        return t("Starting %step%…", { step: view.step });
    }
    const shot = t("shot %k% of %shots% (%shot%)", { k: view.k + 1, shots: view.shots, shot: view.shot });
    if ('shot' === view.phase) {
        return t("Analysed %shot%.", { shot });
    }
    return t("Recording %shot%, %elapsed% of %total% s, %rms% dBFS", { shot, elapsed: view.elapsed.toFixed(1), total: view.total.toFixed(1), rms: null === view.rms ? '–' : view.rms.toFixed(1) });
}

/**
 * The request body of a propose step from the form values, or an error text.
 *
 * @param {string} step  eq, level, align, phase or system
 * @param {object} values group, a, b, offset
 */
export function proposeBody(step, values) {
    const fields = PROPOSE_STEPS[step];
    if (!fields) {
        return { error: t("Unknown step %step%.", { step }) };
    }
    const body = {};
    for (const field of fields) {
        const value = values[field];
        if ('offset' === field) {
            body.offset = Number(value ?? 0) || 0;
        } else if (!value) {
            return { error: t("Choose the groups of this step.") };
        } else {
            body[field] = value;
        }
    }
    if (body.a && body.a === body.b) {
        return { error: t("Choose two different groups.") };
    }
    return { body };
}

/**
 * Curves to plot for a proposal, with the verify measurement shifted onto the prediction by its offset.
 *
 * @return {Array<{key: string, color: string, dash: number[], freqs: number[], db: number[]}>}
 */
export function plotSeries(proposal, verify = null) {
    const curves = { ...(proposal?.curves ?? {}) };
    if (verify?.measured) {
        curves.verified = { freqs: verify.measured.freqs, db: verify.measured.db.map((v) => v - (verify.offset ?? 0)) };
    }
    return SERIES.filter(([key]) => curves[key]?.freqs?.length).map(([key, color, dash]) => ({ key, color, dash, freqs: curves[key].freqs, db: curves[key].db }));
}

/**
 * Shifts curves by one offset so that their mean over the plot range sits at 0 dB: takes are relative to an
 * unknown level, the shape is what counts.
 */
export function centred(series, low = 100, high = 10000) {
    const values = series.flatMap((s) => s.db.filter((_, i) => s.freqs[i] >= low && s.freqs[i] <= high));
    if (0 === values.length) {
        return series;
    }
    const mean = values.reduce((a, b) => a + b, 0) / values.length;
    return series.map((s) => ({ ...s, db: s.db.map((v) => v - mean) }));
}

/** Group names and outputs of a session as "low = Out1+Out2". */
export function groupText(session) {
    return Object.entries(session?.groups ?? {}).map(([name, outputs]) => `${name} = ${outputs.map((o) => `Out${o - 7}`).join('+')}`).join(', ');
}
