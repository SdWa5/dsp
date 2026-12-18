import { t } from './i18n.js';
// The countdown before a take: what the overlay of every editor page shows from the "countdown" of GET /api/measuring
// (CountdownState::current()), and the settings form of the countdown card (CountdownSettings).

/** Seconds before the take from which the overlay asks for quiet instead of leaving the room */
export const QUIET_SECONDS = 10;
/** Seconds before the take on which a phone vibrates, where the setting and the browser allow it */
export const VIBRATE_SECONDS = 5;

/**
 * What the overlay shows of a polled run, $elapsed seconds after the answer arrived, or null to hide it: no run,
 * or the overlay switched off. phase is "leave" while the countdown has more than QUIET_SECONDS left, "quiet" for
 * its last seconds, then "measuring" while the take records and "done" for a few seconds (cancelled when stopped).
 * seconds is the whole seconds left, rounded up, or null when unknown (a take of unknown length, the end).
 */
export function overlayView(countdown, elapsed = 0) {
    if (!countdown || false === countdown.visual) {
        return null;
    }
    const left = null == countdown.remaining ? null : Math.max(0, countdown.remaining - Math.max(0, elapsed));
    const seconds = null == left ? null : Math.max(0, Math.ceil(left - 1e-9));
    const view = {
        id: countdown.id,
        name: countdown.name ?? '',
        size: 'huge' === countdown.size ? 'huge' : 'normal',
        vibrate: true === countdown.vibrate,
        cancellable: !countdown.cancelling && 'done' !== countdown.phase,
    };
    if ('countdown' === countdown.phase) {
        const phase = seconds > QUIET_SECONDS ? 'leave' : 'quiet';
        return { ...view, phase, seconds, text: countdown.cancelling ? t("Cancelling…") : phaseText(phase) };
    }
    if ('measuring' === countdown.phase) {
        // A take that runs past its estimate still records: the seconds go, the request for quiet stays
        return { ...view, phase: 'measuring', seconds: seconds > 0 ? seconds : null, text: countdown.cancelling ? t("Cancelling…") : phaseText('measuring') };
    }

    return { ...view, phase: countdown.cancelled ? 'cancelled' : 'done', seconds: null, text: phaseText(countdown.cancelled ? 'cancelled' : 'done') };
}

/** The overlay's line for a phase. */
export function phaseText(phase) {
    return {
        leave: t("Leave the room"),
        quiet: t("Quiet please: the take starts"),
        measuring: t("Measuring: keep quiet"),
        done: t("Done"),
        cancelled: t("Cancelled"),
    }[phase] ?? '';
}

/**
 * The vibration for a view, for navigator.vibrate(), when its second differs from $previous (the second that
 * vibrated last): a short pulse on each of the last VIBRATE_SECONDS of the countdown, a long one at the start.
 * Null for nothing.
 */
export function vibration(view, previous = null) {
    if (!view?.vibrate || 'quiet' !== view.phase || null == view.seconds || view.seconds === previous || view.seconds > VIBRATE_SECONDS) {
        return null;
    }

    return 0 === view.seconds ? 600 : 150;
}

/** The fields of the countdown card for stored settings, every value as the form shows it. */
export function formValues(settings) {
    return {
        lead: String(settings.lead),
        gaps: settings.gaps.join(','),
        via: settings.via,
        outputs: settings.outputs,
        trim: String(settings.trim),
        sine: String(settings.sine),
        loud: String(settings.loud),
        quiet: String(settings.quiet),
        speech: Boolean(settings.speech),
        end: Boolean(settings.end),
        playback: settings.playback,
        visual: Boolean(settings.visual),
        size: settings.size,
        vibrate: Boolean(settings.vibrate),
    };
}

const NUMBERS = { lead: 'int', sine: 'int', trim: 'float', loud: 'float', quiet: 'float' };
const SWITCHES = ['speech', 'end', 'visual', 'vibrate'];
const TEXTS = ['gaps', 'via', 'outputs', 'playback', 'size'];

/**
 * The body of POST /api/countdown from the card's fields (strings, booleans for the switches). A field left empty
 * or missing is left out, so the stored value stays; the server checks every value. A number that is no number throws.
 */
export function settingsBody(fields) {
    const body = {};
    for (const [key, kind] of Object.entries(NUMBERS)) {
        const text = String(fields[key] ?? '').trim().replace(',', '.');
        if ('' === text) {
            continue;
        }
        const value = Number(text);
        if (!Number.isFinite(value) || ('int' === kind && !Number.isInteger(value))) {
            throw new Error(t("%field% takes a number.", { field: key }));
        }
        body[key] = value;
    }
    for (const key of SWITCHES) {
        if (key in fields) {
            body[key] = Boolean(fields[key]);
        }
    }
    for (const key of TEXTS) {
        if (key in fields && !('gaps' === key && '' === String(fields[key]).trim())) {
            body[key] = String(fields[key]).trim();
        }
    }

    return body;
}
