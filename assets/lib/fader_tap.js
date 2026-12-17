/**
 * Touch on a fader: a tap only selects it, a drag moves the value from where it was, never to the touch point.
 *
 * The native range input jumps to the point a finger touches, so a tap on a phone could change a level live.
 * fader_controller.js keeps a gesture from startTouch() for a touch pointer and leaves mouse and pen to the
 * native input. The gesture stays a tap until the finger moves more than TAP_SLOP pixels; from that point on the
 * value follows the finger along the fader, scaled by the knob's travel.
 */

/** Pixels a finger may wander before a tap becomes a drag */
export const TAP_SLOP = 8;

/**
 * The gesture a pointer starts on a fader, null for mouse and pen, which keep the native behaviour.
 *
 * @param {string} pointerType PointerEvent.pointerType
 * @param {number} x clientX
 * @param {number} y clientY
 * @param {number} value the fader's value before the touch
 * @returns {{x: number, y: number, start: number, value: number, moved: boolean}|null}
 */
export function startTouch(pointerType, x, y, value) {
    return 'touch' === pointerType ? { x, y, start: value, value, moved: false } : null;
}

/**
 * The gesture after the finger moved to x, y. Within TAP_SLOP of the start it stays a tap at the start value;
 * once past it, the point where it crossed becomes the anchor, so the value does not jump by the slop, and the
 * value moves by the distance along the fader from there: up for a vertical fader, right for a horizontal one.
 *
 * @param {{x: number, y: number, start: number, value: number, moved: boolean}} gesture
 * @param {number} x clientX
 * @param {number} y clientY
 * @param {{travel: number, min: number, max: number, vertical: boolean}} track travel: pixels the knob moves from min to max
 * @returns {{x: number, y: number, start: number, value: number, moved: boolean}}
 */
export function moveTouch(gesture, x, y, track) {
    if (!gesture.moved) {
        if (Math.hypot(x - gesture.x, y - gesture.y) <= TAP_SLOP) {
            return gesture;
        }
        return { ...gesture, x, y, moved: true };
    }
    const along = track.vertical ? gesture.y - y : x - gesture.x;
    const raw = gesture.start + along * (track.max - track.min) / Math.max(1, track.travel);

    return { ...gesture, value: Math.max(track.min, Math.min(track.max, Math.round(raw))) };
}

/**
 * What the end of a gesture leaves: a tap selects the fader and keeps the start value, a drag keeps its value.
 *
 * @param {{start: number, value: number, moved: boolean}} gesture
 * @returns {{tap: boolean, value: number}}
 */
export function endTouch(gesture) {
    return gesture.moved ? { tap: false, value: gesture.value } : { tap: true, value: gesture.start };
}
