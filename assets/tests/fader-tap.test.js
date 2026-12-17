import assert from 'node:assert/strict';
import { test } from 'node:test';
import { endTouch, moveTouch, startTouch, TAP_SLOP } from '../lib/fader_tap.js';

const vertical = { travel: 182, min: 0, max: 280, vertical: true };
const horizontal = { travel: 152, min: 0, max: 304, vertical: false };

test('mouse and pen start no gesture, so the native range input stays', () => {
    assert.equal(startTouch('mouse', 10, 100, 140), null);
    assert.equal(startTouch('pen', 10, 100, 140), null);
    assert.deepEqual(startTouch('touch', 10, 100, 140), { x: 10, y: 100, start: 140, value: 140, moved: false });
});

test('a tap without movement keeps the value and selects the fader', () => {
    const gesture = startTouch('touch', 10, 100, 140);

    assert.deepEqual(endTouch(gesture), { tap: true, value: 140 });
});

test('a wobble within the slop is still a tap at the start value', () => {
    let gesture = startTouch('touch', 10, 100, 140);
    gesture = moveTouch(gesture, 10 + TAP_SLOP / 2, 100 - TAP_SLOP / 2, vertical);
    gesture = moveTouch(gesture, 10, 100 + TAP_SLOP, vertical);

    assert.equal(gesture.moved, false);
    assert.deepEqual(endTouch(gesture), { tap: true, value: 140 });
});

test('a drag moves the value by the scaled distance from the start value, not to the touch point', () => {
    let gesture = startTouch('touch', 10, 100, 140);
    // Crossing the slop anchors the drag there, so the slop itself moves nothing
    gesture = moveTouch(gesture, 10, 100 - TAP_SLOP - 1, vertical);
    assert.equal(gesture.moved, true);
    assert.equal(gesture.value, 140);

    // 13 px up on 182 px of travel for 280 steps: +20
    gesture = moveTouch(gesture, 10, 100 - TAP_SLOP - 1 - 13, vertical);
    assert.equal(gesture.value, 160);
    // Back down past the start: below it
    gesture = moveTouch(gesture, 10, 100 - TAP_SLOP - 1 + 26, vertical);
    assert.equal(gesture.value, 100);
    assert.deepEqual(endTouch(gesture), { tap: false, value: 100 });
});

test('a horizontal fader moves to the right, and the value stays inside its range', () => {
    let gesture = startTouch('touch', 50, 20, 300);
    gesture = moveTouch(gesture, 50 + TAP_SLOP + 1, 20, horizontal);
    gesture = moveTouch(gesture, 50 + TAP_SLOP + 1 + 10, 20, horizontal);
    assert.equal(gesture.value, 304);

    gesture = moveTouch(gesture, -500, 20, horizontal);
    assert.equal(gesture.value, 0);
});
