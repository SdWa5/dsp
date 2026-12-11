import assert from 'node:assert/strict';
import { test } from 'node:test';
import { Averager, Axes, bandLevel, blank, delayMs, derive, heat, impulse, IR_PRE, meterReading, MAX_TRACES, alignTo, removeFraction, rigCapture, Spectrogram, storeTrace, targetCurve, takeOptions, ticks, tracked } from '../lib/analyzer.js';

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

test('takeOptions lists every mic of every followed take', () => {
    const takes = [{ source: '/t/a:1.wav', name: 'a:1', mics: [1, 2] }, { source: '/t/b.wav', name: 'b', mics: [] }];
    assert.deepEqual(takeOptions(takes, 'in'), [
        { value: '1:/t/a:1.wav', text: 'a:1 · in 1' },
        { value: '2:/t/a:1.wav', text: 'a:1 · in 2' },
    ]);
});

test('coherence blanking nulls values below the threshold and keeps all at 0', () => {
    const coherence = [0.2, 0.5, 0.9];
    assert.deepEqual(blank([1, 2, 3], coherence, 0.5), [null, 2, 3]);
    assert.deepEqual(blank([1, 2, 3], coherence, 0), [1, 2, 3]);
    assert.deepEqual(blank([1, 2, 3], null, 0.5), [1, 2, 3]);
    assert.equal(blank(null, coherence, 0.5), null);
});

test('a residual half sample is removed from the phase and wrapped', () => {
    // Half a sample at 48 kHz is 37.5° at 10 kHz and 90° at 24 kHz
    const phase = removeFraction([-37.5, 175, 0], [10000, 2400, 100], 0.5);
    assert.ok(Math.abs(phase[0]) < 1e-9);
    assert.ok(Math.abs(phase[1] - (175 + 9 - 360)) < 1e-9);
    assert.ok(Math.abs(phase[2] - 0.375) < 1e-9);
    assert.deepEqual(removeFraction([10, 20], [100, 200], 0), [10, 20]);
    assert.equal(removeFraction(null, [100], 0.5), null);
});

test('delay tracking resets only on a new whole-sample delay and keeps the fraction', () => {
    assert.deepEqual(tracked({ delay: 140, delay_fine: 140.25 }, 0), { delay: 140, fraction: 0.25, reset: true });
    assert.deepEqual(tracked({ delay: 140, delay_fine: 139.75 }, 140), { delay: 140, fraction: -0.25, reset: false });
    assert.deepEqual(tracked({ delay: 7 }, 7), { delay: 7, fraction: 0, reset: false });
    assert.equal(tracked({ delay: null }, 0), null);
    assert.equal(tracked({}, 0), null);
});

test('the impulse view scales the response, puts 0 ms at the removed delay and the ETC peak at 0 dB', () => {
    const ir = new Array(IR_PRE + 4).fill(0);
    const irh = new Array(IR_PRE + 4).fill(0);
    ir[IR_PRE + 2] = -0.5;
    irh[IR_PRE + 2] = 0.5;
    ir[IR_PRE + 3] = 0.05;
    const view = impulse({ ir, irh });
    assert.equal(view.times[IR_PRE], 0);
    assert.ok(Math.abs(view.times[IR_PRE + 3] - 0.0625) < 1e-9);
    assert.equal(view.ir[IR_PRE + 2], -1);
    assert.equal(view.etc[IR_PRE + 2], 0);
    assert.ok(Math.abs(view.etc[IR_PRE + 3] - 10 * Math.log10(0.0025 / 0.5)) < 1e-9);
    assert.equal(view.etc[0], -120);
    assert.equal(impulse({ ir: null, irh: null }), null);
});

test('the averager keeps the impulse response of the frames', () => {
    const averager = new Averager('fixed', 0.3, 2);
    averager.add(frame(1, { ir: [1, 0], irh: [0, 1] }));
    assert.deepEqual(averager.add(frame(1, { ir: [3, 0], irh: [0, 3] })).ir, [2, 0]);
});

test('the spectrogram keeps the newest rows first and starts over on other bands', () => {
    const history = new Spectrogram(2);
    history.add([100, 200], [-10, -20]);
    history.add([100, 200], [-11, -21]);
    history.add([100, 200], [-12, -22]);
    assert.deepEqual(history.history, [[-12, -22], [-11, -21]]);
    history.add([100, 200, 400], [-1, -2, -3]);
    assert.deepEqual(history.history, [[-1, -2, -3]]);
});

test('heat maps the level range onto viridis and clamps outside it', () => {
    assert.equal(heat(-100, -100, 0), 'rgb(68, 1, 84)');
    assert.equal(heat(0, -100, 0), 'rgb(253, 231, 37)');
    assert.equal(heat(-50, -100, 0), 'rgb(33, 145, 140)');
    assert.equal(heat(-200, -100, 0), heat(-100, -100, 0));
    assert.equal(heat(50, -100, 0), heat(0, -100, 0));
});

test('the wizard analyzer takes the rig capture, mic and reference', () => {
    assert.deepEqual(
        rigCapture({ rig: 'device', capture: 'plughw:CARD=UMC1820', mic_channel: 1, reference_input: 6 }),
        { device: 'plughw:CARD=UMC1820', mic: 1, reference: 6 },
    );
    assert.deepEqual(
        rigCapture({ rig: 'laptop', capture: 'plughw:CARD=PCH', mic_channel: 2, playback: 'default' }),
        { device: 'plughw:CARD=PCH', mic: 2, reference: null },
    );
    assert.equal(rigCapture(null), null);
    assert.equal(rigCapture({ rig: 'laptop' }), null);
});

test('a stored trace keeps the curves, rounded, newest last, at most MAX_TRACES', () => {
    const curves = { freqs: [100, 1000], mic: [-20.123, -30], ref: [-10, -10], magnitude: [-3.456, null], phase: [10, 20], coherence: [0.987654, 0.5] };
    let traces = storeTrace([], curves, 'A', 'a');
    assert.deepEqual(traces[0], { id: 'a', label: 'A', freqs: [100, 1000], mic: [-20.12, -30], magnitude: [-3.46, null], phase: [10, 20], coherence: [0.99, 0.5] });
    for (let n = 0; n < MAX_TRACES + 3; ++n) {
        traces = storeTrace(traces, curves, `T${n}`, `t${n}`);
    }
    assert.equal(traces.length, MAX_TRACES);
    assert.equal(traces.at(-1).id, `t${MAX_TRACES + 2}`);
    traces = storeTrace(traces, { freqs: [100], mic: [1] }, 'P', 't5');
    assert.equal(traces.filter((t) => 't5' === t.id).length, 1);
    assert.equal(traces.at(-1).label, 'P');
});

test('a target is flat or tilted around 1 kHz, anything else none', () => {
    assert.deepEqual(targetCurve('flat', [100, 1000]), [0, 0]);
    assert.deepEqual(targetCurve('tilt:-1', [250, 1000, 4000]), [2, 0, -2]);
    assert.equal(targetCurve('file:x.txt', [1000]), null);
    assert.equal(targetCurve('', [1000]), null);
});

test('a shape moves onto the live trace by the mean difference at the nearest live frequency', () => {
    const shape = { freqs: [125, 1000, 8000, 20000], db: [2, 0, -2, -5] };
    const live = { freqs: [120, 1050, 7900, 19000], values: [-8, -10, -12, 30] };
    assert.deepEqual(alignTo(shape, live), [-8, -10, -12, -15], '20 kHz lies outside 100 Hz..10 kHz');
    assert.deepEqual(alignTo(shape, null), shape.db);
    assert.deepEqual(alignTo(shape, { freqs: [1000], values: [null] }), shape.db);
});
