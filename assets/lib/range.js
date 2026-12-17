import { GAIN_MUTED } from './scale.js';
import { getPath } from './store.js';
// Range inputs draw their own track and knob (app.css), so the knob can take a colour of its own. The filled part
// of the track comes from --fill, which paintRange() keeps in step with the value.

/** Where a value lies on a range, 0 at min and 1 at max, clamped. */
export function rangeFill(value, min, max) {
    return max > min ? Math.max(0, Math.min(1, (value - min) / (max - min))) : 0;
}

/** Sets --fill on a range input from its current value. */
export function paintRange(input) {
    input.style.setProperty('--fill', rangeFill(Number(input.value), Number(input.min), Number(input.max)).toFixed(4));
}

/** Pixels of scrolling that move a fader one step, about one notch of a mouse wheel. */
export const WHEEL_STEP = 100;
/** Pixels per unit of deltaY: pixels, lines (three to a notch) and pages. */
const WHEEL_UNITS = [1, WHEEL_STEP / 3, WHEEL_STEP];

/**
 * The steps a wheel event moves a fader, up positive, and the distance left over for the next event. A touchpad
 * sends many small events per swipe, so they add up. A change of direction starts anew, a sideways swipe counts 0.
 */
export function wheelSteps(rest, { deltaY, deltaMode = 0 }) {
    const pixels = deltaY * (WHEEL_UNITS[deltaMode] ?? 1);
    const total = (rest * pixels < 0 ? 0 : rest) + pixels;
    // Three lines add up to a step in spite of rounding
    const steps = Math.trunc(total / WHEEL_STEP + Math.sign(total) * 1e-9);
    return { steps: 0 === steps ? 0 : -steps, rest: total - steps * WHEEL_STEP };
}

/** Resolve a numeric fader default, preserving explicit overrides and clamping to the available range. */
export function faderDefault(defaults, path, min, max, override) {
    const value = override ?? getPath(defaults, path);
    return Number.isFinite(value) ? Math.max(min, Math.min(max, value)) : null;
}

/**
 * Whether a fader shows a red knob: a gain at raw 0 (the bottom, which mutes) or with its Mute button set, an
 * output delay at 0 samples, which is no delay. fmt: the fader's value format, which decides the rule.
 */
export function knobMuted(fmt, value, mute) {
    return true === mute || ('gain' === fmt && GAIN_MUTED === value) || ('delay' === fmt && 0 === value);
}

/**
 * Whether the red knob is a ring rather than filled: a gain muted by its lowest step alone, not by its Mute button.
 */
export function knobHollow(fmt, value, mute) {
    return true !== mute && 'gain' === fmt && GAIN_MUTED === value;
}
