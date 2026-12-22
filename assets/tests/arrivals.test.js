import assert from 'node:assert/strict';
import test from 'node:test';
import { arrivalRows, arrivalText } from '../lib/arrivals.js';

const mic = { distance_cm: 516, taped_ms: 15.03, measured_ms: 24.63, spread_ms: 0, error_ms: 0, unclear: false, ok: true };

test('a mic at its spot is confirmed', () => {
    const answer = { mics: { 1: mic, 2: { ...mic, error_ms: -0.01 } }, offset_ms: 9.6, ok: true };
    assert.deepEqual(arrivalRows(answer)[1], ['IN2', '516 cm', '15.03 ms', '24.63 ms', '−0.01 ms', '✓']);
    assert.deepEqual(arrivalText(answer), ['Every mic stands where its distance says.', 'Delay of the DSP and the interface: 9.60 ms.']);
});

test('a wrong spot and an unclear arrival are named', () => {
    const wrong = { ...mic, error_ms: 13.8, ok: false };
    const unclear = { ...mic, measured_ms: null, error_ms: null, unclear: true, ok: false };
    const answer = { mics: { 1: mic, 2: wrong, 3: unclear }, offset_ms: null, ok: false };
    assert.deepEqual(arrivalRows(answer).map((row) => row.slice(3)), [['24.63 ms', '+0.00 ms', '✓'], ['24.63 ms', '+13.80 ms', '✗'], ['–', '–', 'unclear']]);
    assert.deepEqual(arrivalText(answer), ['A mic stands elsewhere, or two cables are swapped.', 'The arrival at a mic is unclear. Take a set of one top alone.']);
});
