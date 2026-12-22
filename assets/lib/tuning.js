import { t } from './i18n.js';
import { describeSetting } from './history.js';
import { dbToGain, format, GAIN_MUTED, gainToDb, parse } from './scale.js';

/**
 * Data preparation of the tuning wizard, without the DOM: change tables, live events, plot series. The page
 * (tuning_controller.js) only renders what these return.
 */

/** Steps 3 to 7 that measure and propose, with the groups each one names. */
export const PROPOSE_STEPS = {
    eq: ['group'],
    level: ['a', 'b', 'offset'],
    align: ['a', 'b', 'runs', 'from', 'to'],
    phase: ['a', 'b', 'from', 'to'],
    system: [],
};

/** Most runs of step 5, as Tuning::ALIGN_MAX_RUNS. */
const MAX_RUNS = 10;
/** Fields a step works without; an empty one is not sent. */
const OPTIONAL = ['runs', 'from', 'to'];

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
 * Rows of the change table: setting, from, to; the values read back after apply when given, and whether the user
 * edited the value.
 *
 * @param {Array<{path: string, before: *, after: *}>} changes
 * @param {object|null} applied path => value read back
 * @param {string[]}    edited  paths the user changed from the proposal
 */
export function changeRows(changes, labels = {}, applied = null, edited = []) {
    return (changes ?? []).map(({ path, before, after }) => ({
        path,
        setting: describeSetting(path),
        from: formatChange(path, before, labels),
        to: formatChange(path, after, labels),
        read: null === applied ? null : formatChange(path, applied[path], labels),
        differs: null !== applied && JSON.stringify(applied[path]) !== JSON.stringify(after),
        edited: (edited ?? []).includes(path),
    }));
}

/**
 * How the "To" cell of a change edits its value: {options: [[raw, label], …]} for settings with named values,
 * {text: (raw) => text, parse: (text) => raw | null} for the rest. A delay shows and takes samples, or
 * milliseconds when the text holds "ms".
 *
 * @param {string} path   such as outputs.1.peq.3.freq
 * @param {object} labels Labels constants of the page (SLOPES, PEQ_TYPES, COMP_RATIOS)
 */
export function editor(path, labels = {}) {
    const parts = path.split('.');
    const last = parts.at(-1);
    const parent = parts.at(-2);
    const listed = (names) => ({ options: Object.entries(names ?? {}).map(([raw, label]) => [Number(raw), label]) });
    if ('phase' === last) {
        return { options: [[false, t("Normal")], [true, t("Inverted")]] };
    }
    if (['bypass', 'eq_bypass', 'mute'].includes(last)) {
        return { options: [[true, t("On")], [false, t("Off")]] };
    }
    if ('type' === last && 'peq' === parts.at(-3)) {
        return listed(labels.PEQ_TYPES);
    }
    if ('slope' === last && ['hpf', 'lpf'].includes(parent)) {
        return listed(labels.SLOPES);
    }
    if ('ratio' === last && 'comp' === parent) {
        return listed(labels.COMP_RATIOS);
    }
    if ('delay' === last) {
        return {
            text: (raw) => String(raw),
            parse: (text) => {
                const value = parseFloat(String(text).trim().replace(',', '.'));
                if (!Number.isFinite(value)) {
                    return null;
                }
                return Math.round(/ms/i.test(text) ? value * 48 : value);
            },
        };
    }
    const name = { freq: 'hz', q: 'q', threshold: 'threshold', gain: 'peq' === parts.at(-3) ? 'peq' : 'gain' }[last] ?? 'raw';
    return { text: (raw) => formatChange(path, raw, labels), parse: (text) => parse(name, text) };
}

/**
 * The rows the change table shows before apply: every path the step proposed, at its current value, so a change
 * edited back to its value before stays in the table. After apply only the changes written.
 *
 * @param {object}  proposal a proposal with changes, and proposed.changes once edited
 * @param {boolean} applied
 */
export function shownChanges(proposal, applied) {
    if (applied || !proposal.proposed) {
        return proposal.changes ?? [];
    }
    const current = Object.fromEntries((proposal.changes ?? []).map((c) => [c.path, c.after]));
    return proposal.proposed.changes.map((c) => ({ ...c, after: c.path in current ? current[c.path] : c.before }));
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
 * @param {object} values group, a, b, offset, runs, from, to as texts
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
        } else if (OPTIONAL.includes(field)) {
            if (value) {
                body[field] = Number(value);
            }
        } else if (!value) {
            return { error: t("Choose the groups of this step.") };
        } else {
            body[field] = value;
        }
    }
    if (body.a && body.a === body.b) {
        return { error: t("Choose two different groups.") };
    }
    if (undefined !== body.runs && !(Number.isInteger(body.runs) && body.runs >= 1 && body.runs <= MAX_RUNS)) {
        return { error: t("Runs take a whole number from 1 to %max%.", { max: MAX_RUNS }) };
    }
    if ((undefined === body.from) !== (undefined === body.to)) {
        return { error: t("Give From and To, or neither.") };
    }
    if (undefined !== body.from && !(body.from < body.to)) {
        return { error: t("From must be below To.") };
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

/** The name of an output index as Dsp::label(): "Out3", "DSP2 Out3". */
export function outputLabel(index) {
    const dsp = Math.floor(index / 16) + 1;

    return `${1 === dsp ? '' : `DSP${dsp} `}Out${(index % 16) - 7}`;
}

/** The outputs of a session's groups, each once, as the check takes them ("Out3", "dsp2:out3") with their label. */
export function sessionOutputs(session) {
    return [...new Set(Object.values(session?.groups ?? {}).flat())].map(outputLabel).map((label) => ({ label, name: label.startsWith('DSP') ? label.toLowerCase().replace(' ', ':') : label }));
}

/**
 * The body that starts a session. What the rig works without (calibration, further DSPs, length) is sent only when set.
 *
 * @param {object} fields texts of the setup form
 * @param {object} cal    chosen calibration path by mic input
 */
export function startBody(fields, cal = {}) {
    const mics = micChannels(fields.mic_channels);
    const rig = { rig: fields.rig, capture: fields.capture, mic_channels: mics };
    const files = Object.entries(cal).filter(([input, path]) => '' !== path && mics.includes(Number(input)));
    if (files.length > 0) {
        rig.cal = Object.fromEntries(files);
    }
    if ('device' === fields.rig) {
        Object.assign(rig, { reference_output: fields.reference_output, reference_input: Number(fields.reference_input), trim: Number(fields.trim) });
        const dsps = fields.dsps.trim().split(/\s+/).filter((dsp) => '' !== dsp);
        if (dsps.length > 0) {
            rig.dsps = dsps;
        }
        if ('' !== fields.seconds) {
            rig.seconds = Number(fields.seconds);
        }
    } else {
        rig.playback = fields.playback;
        rig.map = Object.fromEntries(fields.map.split(',').map((pair) => pair.split(':')).map(([output, channel]) => [output.trim(), Number(channel)]));
    }
    // The first colon ends the name, because an output of a further DSP has one too
    const groups = Object.fromEntries(fields.groups.trim().split(/\s+/).map((pair) => [pair.slice(0, pair.indexOf(':')), pair.slice(pair.indexOf(':') + 1)]));

    return { rig, groups, bands: fields.bands.split(',').map(Number), target: fields.target };
}

/** The setup of an event: three mics, the loopback of OUT7 on input 6 and the groups of the rig (docs/event-runbook.md). */
export const EVENT_SETUP = {
    rig: 'device', mic_channels: '1,2,3', reference_input: '6', reference_output: 'out7', trim: '-20', groups: 'skram:out3 flexy:out4 tops:out5,out6',
};

/**
 * The calibration files of an event by mic input: those of the first take of its newest matching set.
 *
 * @param {Array<{name: string, path: string}>} files newest first
 */
export function eventCalibrations(files, event) {
    const first = files.map(({ name, path }) => ({ path, match: name.match(/^(.+)-r1-in(\d+)\.txt$/) })).filter(({ match }) => null !== event && match?.[1].startsWith(`${event}-`));

    return Object.fromEntries(first.filter(({ match }) => match[1] === first[0].match[1]).map(({ match, path }) => [match[2], path]));
}

/**
 * The raw gains that move every output of the named groups by the same dB, as {values} for tuning/set, or {error}.
 * One output that cannot follow stops all of them, since the groups would drift apart.
 *
 * @param {object}      session
 * @param {string[]}    names  groups
 * @param {number}      db
 * @param {object|null} state  device state of the first DSP
 */
export function levelValues(session, names, db, state) {
    const outputs = [...new Set(names.flatMap((name) => session?.groups?.[name] ?? []))];
    if (0 === outputs.length) {
        return { error: t("Tick the groups to move.") };
    }
    const values = {};
    for (const index of outputs) {
        const output = outputLabel(index);
        const raw = index < 16 ? state?.outputs?.[index - 8]?.gain : undefined;
        if (undefined === raw || GAIN_MUTED === raw) {
            return { error: t("The gain of %output% cannot be moved here. Nothing was written.", { output }) };
        }
        const target = gainToDb(raw) + db;
        if (target > 12 || target <= -60) {
            return { error: t("%output% is at the end of its range. Nothing was written.", { output }) };
        }
        values[`outputs.${index - 8}.gain`] = dbToGain(target);
    }

    return { values };
}

/** Group names and outputs of a session as "low = Out1+Out2". */
export function groupText(session) {
    return Object.entries(session?.groups ?? {}).map(([name, outputs]) => `${name} = ${outputs.map(outputLabel).join('+')}`).join(', ');
}

/**
 * The question before a take: the session's outputs, and how loud. The device rig lowers the outputs by its trim and
 * plays the reference output, if it has one, at its own gain (Solo); the laptop rig has a playback level. Both
 * default to −20 dB in RigFactory.
 */
export function noiseQuestion(session) {
    const rig = session?.rig ?? {};
    const outputs = groupText(session);
    if ('device' !== rig.rig) {
        return t("Play noise at %level% dBFS? Outputs: %outputs%", { level: rig.level ?? -20, outputs });
    }
    return t("Play pink noise with the gain changed by %trim% dB? Outputs, with the ones linked to them: %outputs%. The reference output %reference% plays at its own gain.", {
        trim: rig.trim ?? -20, outputs, reference: rig.reference_output ?? '–',
    });
}

/**
 * The third-octave verdict of a verification (Tuning::bandVerdict()), empty without one.
 */
export function verdict(verify) {
    if (typeof verify.pass !== 'boolean') {
        return '';
    }
    const worst = Math.abs((verify.bands ?? []).find((band) => band.label === verify.worst)?.deviation ?? 0).toFixed(2);
    const values = { limit: verify.limit, worst, band: verify.worst };

    return verify.pass
        ? t("Pass: every third-octave band within %limit% dB of the prediction (worst %worst% dB at %band%).", values)
        : t("Fail at %band%: %worst% dB off, limit %limit% dB.", values);
}

/** The mic inputs of the setup field, "1" or "1, 2, 3", as numbers; the server checks them (AutoEq::micChannels()). */
export function micChannels(text) {
    return String(text).split(',').map((v) => Number(v.trim()));
}

/**
 * The rows of a check (Tuning::check()): the first mic's, then with several mics every further mic's with its
 * input after the output, and the arrival spread over the mics among the flags of the first mic's row.
 */
export function checkRows(data) {
    const row = (r, label = '', spread = null) => [
        label ? `${r.output} · ${label}` : r.output,
        `${r.rms.toFixed(1)} dBFS`,
        r.coherent,
        r.polarity,
        null === r.delayMs ? '–' : `${r.delayMs.toFixed(2)} ms`,
        null == r.snr ? '–' : `${r.snr.toFixed(1)} dB`,
        [...r.flags, ...(null == spread ? [] : [t("spread %ms% ms", { ms: spread.toFixed(2) })])].join(', ') || '–',
    ];
    const mics = data.mics ?? [];

    return [
        ...data.rows.map((r) => row(r, 0 === mics.length ? '' : t("first mic"), data.spread?.[r.output] ?? null)),
        ...mics.flatMap((mic) => mic.rows.map((r) => row(r, mic.mic))),
    ];
}
