import assert from 'node:assert/strict';
import { test } from 'node:test';
import { formValues, overlayView, QUIET_SECONDS, settingsBody, vibration } from '../lib/countdown.js';

const run = (fields) => ({
    id: 'a1', name: 'take-1', phase: 'countdown', remaining: 30, lead: 30, cancelled: false, cancelling: false,
    visual: true, size: 'normal', vibrate: true, ...fields,
});

test('no run or a switched off overlay shows nothing', () => {
    assert.equal(overlayView(null), null);
    assert.equal(overlayView(undefined), null);
    assert.equal(overlayView(run({ visual: false })), null);
});

test('the countdown asks to leave the room, then for quiet over its last seconds', () => {
    const leave = overlayView(run({ remaining: 29.2 }));
    assert.deepEqual([leave.phase, leave.seconds, leave.text, leave.name, leave.cancellable], ['leave', 30, 'Leave the room', 'take-1', true]);
    assert.equal(overlayView(run({ remaining: QUIET_SECONDS + 0.5 })).phase, 'leave');
    const quiet = overlayView(run({ remaining: QUIET_SECONDS }));
    assert.deepEqual([quiet.phase, quiet.seconds, quiet.text], ['quiet', 10, 'Quiet please: the take starts']);
});

test('the seconds count on locally between two polls and stop at zero', () => {
    assert.equal(overlayView(run({ remaining: 12 }), 0.4).seconds, 12);
    assert.equal(overlayView(run({ remaining: 12 }), 1).seconds, 11);
    assert.equal(overlayView(run({ remaining: 12 }), 2.5).phase, 'quiet');
    assert.equal(overlayView(run({ remaining: 0.5 }), 3).seconds, 0);
    assert.equal(overlayView(run({ remaining: 5 }), -2).seconds, 5, 'a clock going back adds nothing');
});

test('the take records with its seconds left, or without them when unknown or overrun', () => {
    const measuring = overlayView(run({ phase: 'measuring', remaining: 8.3 }));
    assert.deepEqual([measuring.phase, measuring.seconds, measuring.text, measuring.cancellable], ['measuring', 9, 'Measuring: keep quiet', true]);
    assert.equal(overlayView(run({ phase: 'measuring', remaining: null })).seconds, null);
    assert.equal(overlayView(run({ phase: 'measuring', remaining: 1 }), 4).seconds, null);
    assert.equal(overlayView(run({ phase: 'measuring', remaining: 1 }), 4).phase, 'measuring');
});

test('the end shows done or cancelled, without seconds or cancel', () => {
    const done = overlayView(run({ phase: 'done', remaining: null }));
    assert.deepEqual([done.phase, done.seconds, done.text, done.cancellable], ['done', null, 'Done', false]);
    const cancelled = overlayView(run({ phase: 'done', remaining: null, cancelled: true }));
    assert.deepEqual([cancelled.phase, cancelled.text], ['cancelled', 'Cancelled']);
});

test('a pressed cancel says so until the run ends and cannot be pressed twice', () => {
    const view = overlayView(run({ cancelling: true, remaining: 20 }));
    assert.deepEqual([view.phase, view.text, view.cancellable], ['leave', 'Cancelling…', false]);
});

test('the size and the vibration follow the settings of the run', () => {
    assert.equal(overlayView(run({ size: 'huge' })).size, 'huge');
    assert.equal(overlayView(run({ size: 'giant' })).size, 'normal');
    assert.equal(overlayView(run({ vibrate: false })).vibrate, false);
});

test('a phone vibrates once per second over the last seconds, long at the start', () => {
    const at = (remaining, fields = {}) => overlayView(run({ remaining, ...fields }));
    assert.equal(vibration(at(6)), null);
    assert.equal(vibration(at(5)), 150);
    assert.equal(vibration(at(5), 5), null, 'that second vibrated already');
    assert.equal(vibration(at(0)), 600);
    assert.equal(vibration(at(3, { vibrate: false })), null);
    assert.equal(vibration(at(3, { phase: 'measuring' })), null);
    assert.equal(vibration(null), null);
});

const STORED = {
    lead: 30, gaps: [15, 8, 4, 2, 1], via: 'pa', outputs: '', trim: -30, sine: 1000, loud: 0, quiet: -6,
    speech: false, end: true, playback: 'default', visual: true, size: 'normal', vibrate: true,
};

test('the card shows the stored settings and sends them back unchanged', () => {
    const fields = formValues(STORED);
    assert.equal(fields.gaps, '15,8,4,2,1');
    assert.equal(fields.lead, '30');
    assert.deepEqual(settingsBody(fields), { ...STORED, gaps: '15,8,4,2,1' });
});

test('the card sends numbers with a decimal comma, leaves empty numbers out and keeps empty outputs', () => {
    const body = settingsBody({ ...formValues(STORED), trim: '-24,5', lead: '', outputs: ' out1,out2 ', gaps: ' ' });
    assert.equal(body.trim, -24.5);
    assert.equal(body.outputs, 'out1,out2');
    assert.equal('lead' in body, false);
    assert.equal('gaps' in body, false);
    assert.equal(settingsBody({ outputs: '' }).outputs, '');
});

test('a number that is no number or no whole number is refused before sending', () => {
    assert.throws(() => settingsBody({ lead: 'abc' }), /lead takes a number/);
    assert.throws(() => settingsBody({ lead: '2.5' }), /lead takes a number/);
    assert.throws(() => settingsBody({ trim: '1e999' }), /trim takes a number/);
});
