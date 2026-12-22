import test from 'node:test';
import assert from 'node:assert/strict';
import { duration, failures, inputs, matchBody, takesBody } from '../lib/takes.js';

test('inputs are read from a list with spaces', () => {
    assert.deepEqual(inputs('1, 2,3,'), [1, 2, 3]);
    assert.deepEqual(inputs(' '), []);
});

test('three takes of 20 s last ca. 2 minutes 5 seconds', () => {
    assert.equal(duration(3, 20), 125);
});

test('the body carries numbers and only calibrations of recorded mics', () => {
    const fields = { set: ' tops ', outputs: '', mics: '1,2', reference_input: '6', reference_output: 'out7', device: 'default', seconds: '20', trim: '-20', signal: 'pink', repeats: '3', reason: '', amp: ' open ', note: '' };
    assert.deepEqual(takesBody(fields, { 1: '', 2: 'in2.txt', 3: 'in3.txt' }, new Date(2026, 11, 9, 8, 5)), {
        set: 'tops', outputs: '', mics: [1, 2], reference_input: 6, reference_output: 'out7', device: 'default', seconds: 20, trim: -20, signal: 'pink', repeats: 3, reason: '', cal: { 2: 'in2.txt' }, amp: 'open', note: '', time: '08:05',
    });
});

test('the matching set keeps the wiring and drops what would spoil it', () => {
    const body = { set: 'tops', outputs: 'out5', mics: [1, 2], reference_input: 6, seconds: 5, trim: -30, signal: 'white', repeats: 1, reason: 'test', cal: { 2: 'in2.txt' }, amp: 'open' };
    assert.deepEqual(matchBody(body, ' match '), {
        set: 'match', outputs: '', mics: [1, 2], reference_input: 6, seconds: 20, trim: -20, signal: 'pink', repeats: 3, reason: '', cal: {}, amp: 'open',
    });
});

test('only the mics that disagree are named', () => {
    const agreement = { accepted: false, inputs: { 1: { spread: 0.4, band: '1 kHz', accepted: true }, 2: { spread: 1.25, band: '50 Hz', accepted: false } } };
    assert.deepEqual(failures({ agreement }), ['IN2 1.25 dB @ 50 Hz']);
    assert.deepEqual(failures({ agreement: null }), []);
});
