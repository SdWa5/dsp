import assert from 'node:assert/strict';
import { test } from 'node:test';
import { Averager, Axes, MicAverager, bandLevel, combine, delayMs, delayParam, derive, meterReading, micChoice, micFrames, parseMics, rowLevels, setMicChoice, takeOptions, ticks } from '../lib/analyzer.js';

const frame = (scale, extra = {}) => ({ freqs: [100, 1000], mic: [scale, scale], ref: [1, 1], re: [-0.5 * 1, -0.5], im: [0, 0], ...extra });

test('exponential averaging weights the newest frame with alpha', () => {
    const averager = new Averager('exp', 0.5);
    averager.add(frame(1));
    assert.deepEqual(averager.add(frame(3)).mic, [2, 2]);
});

test('fixed averaging is the mean of the last count frames', () => {
    const averager = new Averager('fixed', 0.3, 2);
    averager.add(frame(1));
    averager.add(frame(3));
    assert.deepEqual(averager.add(frame(5)).mic, [4, 4]);
});

test('fixed averaging keeps the SD in dB of the frames', () => {
    const averager = new Averager('fixed', 0.3, 2);
    averager.add(frame(1));
    assert.equal(averager.spread, null);
    averager.add(frame(100));
    assert.ok(Math.abs(averager.spread.mic[0] - Math.sqrt(200)) < 1e-9);
    assert.ok(Math.abs(averager.spread.magnitude[0]) < 1e-9);
});

test('exponential averaging keeps a weighted SD, none keeps no spread', () => {
    const averager = new Averager('exp', 0.5);
    averager.add(frame(1));
    averager.add(frame(100));
    // diff 20 dB: variance (1 - 0.5) * 0.5 * 400 = 100
    assert.ok(Math.abs(averager.spread.mic[0] - 10) < 1e-9);
    const none = new Averager('none');
    none.add(frame(1));
    none.add(frame(100));
    assert.equal(none.spread, null);
});

test('a new band grid starts the average over', () => {
    const averager = new Averager('exp', 0.5);
    averager.add(frame(1));
    assert.deepEqual(averager.add({ freqs: [100], mic: [9], ref: null, re: null, im: null }).mic, [9]);
});

test('derive gives magnitude, phase and coherence of H = -0.5', () => {
    const curves = derive(frame(0.25));
    assert.ok(Math.abs(curves.magnitude[0] + 6.02) < 0.01);
    assert.equal(Math.abs(curves.phase[0]), 180);
    assert.equal(curves.coherence[0], 1);
});

test('without a reference only the spectrum is derived', () => {
    const curves = derive({ freqs: [100], mic: [1], ref: null, re: null, im: null });
    assert.deepEqual(curves.mic, [0]);
    assert.equal(curves.magnitude, null);
});

test('axes, ticks and delay', () => {
    const axes = new Axes(0, 0, 100, 100, 20, 20000, -60, 0);
    assert.equal(axes.x(20), 0);
    assert.equal(axes.x(20000), 100);
    assert.equal(axes.y(-90), 100);
    assert.deepEqual(ticks(-60, 0, 20), [-60, -40, -20, 0]);
    assert.equal(delayMs(48), 1);
});

test('band level sums the mic power of the bands in range', () => {
    const average = { freqs: [50, 500, 1000, 5000], mic: [1, 0.5, 0.5, 1] };
    assert.ok(Math.abs(bandLevel(average, 400, 2000)) < 1e-9);
    assert.equal(bandLevel(average, 20000, 22000), null);
});

test('meter reading points down when too loud and is OK within tolerance', () => {
    assert.deepEqual(meterReading(-10, -20, 1), { deviation: 10, ok: false, arrow: '▼' });
    assert.deepEqual(meterReading(-25, -20, 1), { deviation: -5, ok: false, arrow: '▲' });
    assert.equal(meterReading(-20.5, -20, 1).ok, true);
});

test('takeOptions lists every followed take with known mics, all its mics in one choice', () => {
    const takes = [{ source: '/t/a:1.wav', name: 'a:1', mics: [1, 2] }, { source: '/t/b.wav', name: 'b', mics: [] }];
    assert.deepEqual(takeOptions(takes, 'in'), [{ value: '/t/a:1.wav', text: 'a:1 · in 1, 2' }]);
});

// A frame of the multi-mic API: one entry per mic, H of each mic given by its scale against ref 1
const multi = (scales, extra = {}) => ({
    freqs: [100, 1000],
    mics: scales.map((scale, n) => ({ input: n + 1, mic: [scale ** 2, scale ** 2], ref: [1, 1], re: [scale, scale], im: [0, 0], rms: -20, delay: null, polarity: null })),
    ...extra,
});
const near = (actual, expected, delta = 1e-9) => assert.ok(Math.abs(actual - expected) < delta, `${actual} is not ${expected}`);

test('micFrames gives each mic as a single frame with the bands', () => {
    const entries = micFrames(multi([1, 0.5]));
    assert.deepEqual(entries.map((entry) => entry.input), [1, 2]);
    assert.deepEqual(entries[1].freqs, [100, 1000]);
    assert.deepEqual(derive(entries[1]).mic.map(Math.round), [-6, -6]);
});

test('combine is the power average: mean |X|² and mean |H|², not the mean of dB', () => {
    // 0 dB and −20 dB: the power mean is 10·log10((1 + 0.01) / 2) = −2.97 dB, the dB mean would be −10 dB
    const average = combine(micFrames(multi([1, 0.1])));
    near(average.mic[0], 10 * Math.log10(1.01 / 2));
    near(average.magnitude[0], 10 * Math.log10(1.01 / 2));
    near(average.ref[0], 0);
    assert.equal(average.phase, null, 'an average has no phase');
    near(average.power[0], 1.01 / 2);
});

test('the coherence of the average is the mean of the coherences', () => {
    const coherent = micFrames(multi([1]))[0];
    // |Sxy|² = 0.25 against Sxx·Syy = 1: coherence 0.25
    const noisy = { ...coherent, input: 2, mic: [1, 1], re: [0.5, 0.5] };
    near(combine([coherent, noisy]).coherence[0], (1 + 0.25) / 2);
});

test('combine without a reference gives the spectrum alone, and null without mics', () => {
    const average = combine([{ freqs: [100], mic: [1], ref: null, re: null, im: null }, { freqs: [100], mic: [0.5], ref: null, re: null, im: null }]);
    near(average.power[0], 0.75);
    assert.equal(average.magnitude, null);
    assert.equal(combine([]), null);
});

test('MicAverager averages every mic in one pass and drops a mic that leaves', () => {
    const averager = new MicAverager('exp', 0.5);
    averager.add(multi([1, 0.5, 0.25]));
    const averages = averager.add(multi([3, 0.5, 0.25]));
    assert.deepEqual([...averages.keys()], [1, 2, 3]);
    assert.deepEqual(averages.get(1).mic, [5, 5]);
    assert.equal(averager.add(multi([1])).size, 1);
    assert.deepEqual([...averager.mics.keys()], [1]);
});

test('MicAverager tracks the spread of the average over the chosen mics only', () => {
    const averager = new MicAverager('fixed', 0.3, 2);
    averager.add(multi([1, 0.1]), (input) => 1 === input);
    averager.add(multi([10, 0.001]), (input) => 1 === input);
    // Mic 1 alone: 0 dB and 20 dB give an SD of sqrt(200) dB
    near(averager.spread.mic[0], Math.sqrt(200));
    averager.restartSpread();
    assert.equal(averager.spread, null);
    averager.add(multi([1, 1]), () => false);
    assert.equal(averager.spread, null, 'no mic in the average, no spread');
    averager.configure({ count: 5 });
    assert.equal(averager.mics.get(1).count, 5);
    assert.equal(averager.total.count, 5);
});

test('rowLevels shows the average of the chosen mics or one mic', () => {
    const frame = multi([1, 0.1]);
    near(rowLevels(frame, '')[0], 10 * Math.log10(1.01 / 2));
    near(rowLevels(frame, '2')[0], -20);
    near(rowLevels(frame, '', (input) => 2 === input)[0], -20);
    near(rowLevels(frame, '', () => false)[0], 10 * Math.log10(1.01 / 2), 1e-9);
    near(rowLevels(frame, '7')[0], 10 * Math.log10(1.01 / 2), 1e-9);
});

test('parseMics reads a list of inputs and refuses anything else', () => {
    assert.deepEqual(parseMics('1, 2,3'), [1, 2, 3]);
    assert.deepEqual(parseMics(' 4 '), [4]);
    assert.equal(parseMics('1, 1'), null);
    assert.equal(parseMics('1, x'), null);
    assert.equal(parseMics(''), null);
});

test('delayParam lists the removed delays by rising input', () => {
    assert.equal(delayParam({ 3: 96, 1: 120 }), '1:120,3:96');
    assert.equal(delayParam({}), '');
    assert.equal(delayParam([]), '', 'PHP encodes an empty map as a list');
});

test('mic choices default to shown and in the average and toggle per input', () => {
    let choices = {};
    assert.deepEqual(micChoice(choices, 2), { shown: true, average: true });
    choices = setMicChoice(choices, 2, 'average', false);
    choices = setMicChoice(choices, 3, 'shown', false);
    assert.deepEqual(choices, { excluded: [2], hidden: [3] });
    assert.deepEqual(micChoice(choices, 2), { shown: true, average: false });
    assert.deepEqual(micChoice(setMicChoice(choices, 2, 'average', true), 2), { shown: true, average: true });
});
