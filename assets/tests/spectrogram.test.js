import assert from 'node:assert/strict';
import { test } from 'node:test';
import { Axes } from '../lib/analyzer.js';
import { colorMap, columnBands, levelIndex, MARGIN, RowBuffer, rowSeconds, SPAN } from '../lib/spectrogram.js';

// The bands of 1/3 octave from 20 Hz to 20 kHz, as the server's Response::grid gives them
const thirds = Array.from({ length: 31 }, (_, i) => 20 * 2 ** (i / 3));
// The FFT plot's axes on a 1000 css px wide canvas
const plot = new Axes(MARGIN.left, 10, 1000 - MARGIN.left - MARGIN.right, 288, 20, 20000, -100, 0);

test('the colour map runs from near black to near white over 256 entries', () => {
    const lut = colorMap();
    assert.equal(lut.length, 768);
    assert.deepEqual([...lut.slice(0, 3)], [0, 0, 4]);
    assert.deepEqual([...lut.slice(765)], [252, 255, 164]);
    const brightness = (i) => lut[i * 3] + lut[i * 3 + 1] + lut[i * 3 + 2];
    for (let i = 1; i < 256; i++) {
        assert.ok(brightness(i) >= brightness(i - 1), `entry ${i} is not darker than ${i - 1}`);
    }
});

test('levels map onto the level range and clamp outside it', () => {
    assert.equal(levelIndex(-100, -100, 0), 0);
    assert.equal(levelIndex(0, -100, 0), 255);
    assert.equal(levelIndex(-50, -100, 0), 128);
    assert.equal(levelIndex(-140, -100, 0), 0);
    assert.equal(levelIndex(12, -100, 0), 255);
    assert.equal(levelIndex(-Infinity, -100, 0), 0);
    assert.equal(levelIndex(-50, 0, 0), 0);
});

test('image columns line up with the FFT plot: the column under x(f) shows the band of f', () => {
    for (const ratio of [1, 2, 3]) {
        const from = Math.round(plot.left * ratio);
        const map = columnBands(thirds, plot, from, Math.round(plot.width * ratio), ratio);
        for (const [band, f] of [[0, 20], [10, thirds[10]], [21, thirds[21]], [30, thirds[30]]]) {
            const column = Math.floor(plot.x(f) * ratio) - from;
            assert.equal(map[Math.min(column, map.length - 1)], band, `ratio ${ratio}, ${f} Hz`);
        }
    }
});

test('columns rise through the bands without gaps and leave out what lies past half a band', () => {
    const narrow = new Axes(0, 0, 600, 100, 10, 24000, -100, 0);
    const map = columnBands(thirds, narrow, 0, 600);
    assert.equal(map[0], -1);
    assert.equal(map[599], -1);
    const used = [...map].filter((band) => band >= 0);
    assert.deepEqual([...new Set(used)], thirds.map((_, i) => i));
    used.forEach((band, i) => assert.ok(0 === i || band >= used[i - 1]));
});

test('a row stands for the frames since the last, one interval after a restart, at most four', () => {
    assert.equal(rowSeconds(1, null, 0.5), 0.5);
    assert.equal(rowSeconds(8, 7, 0.5), 0.5);
    assert.equal(rowSeconds(9, 7, 0.25), 0.5);
    assert.equal(rowSeconds(3, 40, 0.5), 0.5);
    assert.equal(rowSeconds(70, 7, 1), 4);
});

test('the row buffer keeps the span, newest first, and no row the span does not need', () => {
    const buffer = new RowBuffer();
    for (let i = 0; i < 100; i++) {
        buffer.push({ freqs: thirds, levels: [i], seconds: 0.5 });
    }
    assert.equal(buffer.rows.length, SPAN / 0.5);
    assert.equal(buffer.rows[0].levels[0], 99);
    assert.equal(buffer.seconds, SPAN);
    buffer.push({ freqs: thirds, levels: [100], seconds: 5 });
    assert.ok(buffer.seconds - buffer.rows[buffer.rows.length - 1].seconds < SPAN);
    buffer.clear();
    assert.deepEqual(buffer.rows, []);
});

test('the axes invert: f(x(f)) is f', () => {
    for (const f of [20, 1000, 19999]) {
        assert.ok(Math.abs(plot.f(plot.x(f)) - f) < 1e-6 * f);
    }
});
