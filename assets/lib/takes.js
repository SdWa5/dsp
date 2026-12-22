// The Event page's take sets: the request, how long it takes and what the verdict says.
import { clock } from './event.js';

/** Inputs of a text such as "1, 2,3". */
export function inputs(text) {
    return text.split(',').map((part) => part.trim()).filter((part) => '' !== part).map(Number);
}

/**
 * Seconds of a set without its countdown, rounded to five: every take records, plays 2 s before it and is analysed for
 * as long as it recorded (measured on the board).
 */
export function duration(repeats, seconds) {
    return 5 * Math.round(repeats * (2 * seconds + 2) / 5);
}

/** The body that takes a set. fields are the texts of the form, cal the chosen calibration file by input. */
export function takesBody(fields, cal, date = new Date()) {
    const mics = inputs(fields.mics);

    return {
        set: fields.set.trim(),
        outputs: fields.outputs.trim(),
        mics,
        reference_input: Number(fields.reference_input),
        reference_output: fields.reference_output.trim(),
        device: fields.device,
        seconds: Number(fields.seconds),
        trim: Number(fields.trim),
        signal: fields.signal,
        repeats: Number(fields.repeats),
        reason: fields.reason.trim(),
        cal: Object.fromEntries(Object.entries(cal).filter(([input, file]) => '' !== file && mics.includes(Number(input)))),
        amp: fields.amp.trim(),
        note: fields.note.trim(),
        time: clock(date),
    };
}

/** The body of the matching set: the whole rig, three takes, no calibration. body is what the card Take sets would send. */
export function matchBody(body, set) {
    return { ...body, set: set.trim(), outputs: '', seconds: 20, trim: -20, signal: 'pink', repeats: 3, reason: '', cal: {} };
}

/** The mics whose takes do not agree, such as "IN2 1.25 dB at 50 Hz", empty when all do. */
export function failures({ agreement }) {
    return Object.entries(agreement?.inputs ?? {})
        .filter(([, { accepted }]) => !accepted)
        .map(([input, { spread, band }]) => `IN${input} ${spread.toFixed(2)} dB @ ${band}`);
}
