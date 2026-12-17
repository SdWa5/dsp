/**
 * The realtime analyzer's spectrogram (waterfall): the mic spectrum over time, frequency across on the FFT plot's
 * log axis, newest row on top, level as colour on the FFT plot's level range. Rows come from the frames the
 * analyzer already polls, one per frame, so it costs no capture or FFT of its own. One Waterfall shows one row
 * source; several mic inputs get one each.
 */
import { Axes, ticks } from './analyzer.js';
import { prepare } from './eq.js';

/** Seconds of history the spectrogram shows. */
export const SPAN = 20;

/** Margins in css px around the image; left and right are the FFT plot's, so both share the x axis. */
export const MARGIN = { left: 48, right: 12, top: 4, bottom: 26 };

// Inferno-like stops from quiet to loud: black, violet, red, orange, yellow, white
const STOPS = [
    [0, [0, 0, 4]],
    [0.2, [40, 11, 84]],
    [0.4, [101, 21, 110]],
    [0.6, [188, 55, 84]],
    [0.75, [237, 105, 37]],
    [0.9, [251, 180, 26]],
    [1, [252, 255, 164]],
];

/**
 * The colour map: 256 RGB triplets from quiet (index 0) to loud (255).
 *
 * @returns {Uint8ClampedArray} 768 values
 */
export function colorMap(stops = STOPS) {
    const lut = new Uint8ClampedArray(256 * 3);
    for (let i = 0; i < 256; i++) {
        const t = i / 255;
        let k = 1;
        while (k < stops.length - 1 && stops[k][0] < t) {
            k++;
        }
        const [t0, c0] = stops[k - 1];
        const [t1, c1] = stops[k];
        const a = t1 > t0 ? (t - t0) / (t1 - t0) : 0;
        for (let c = 0; c < 3; c++) {
            lut[i * 3 + c] = Math.round(c0[c] + a * (c1[c] - c0[c]));
        }
    }
    return lut;
}

/** The colour map index 0…255 of a level on the range low…high, clamped. */
export function levelIndex(level, low, high) {
    if (!Number.isFinite(level) || high <= low) {
        return 0;
    }
    return Math.max(0, Math.min(255, Math.round((255 * (level - low)) / (high - low))));
}

/**
 * The band of each image column: for column c of count columns starting at device pixel `from`, the index of the
 * band nearest in log frequency to the column's centre, −1 outside the bands' range (half a band beyond the
 * outer centres). `ratio` is the device pixel ratio, so column centres sit at (from + c + 0.5) / ratio css px.
 *
 * @param {number[]} freqs band centres, rising
 * @returns {Int16Array}
 */
export function columnBands(freqs, axes, from, count, ratio = 1) {
    const map = new Int16Array(count).fill(-1);
    if (0 === freqs.length) {
        return map;
    }
    const logs = freqs.map(Math.log);
    const half = logs.length > 1 ? (logs[logs.length - 1] - logs[0]) / (logs.length - 1) / 2 : Math.log(2) / 2;
    let band = 0;
    for (let c = 0; c < count; c++) {
        const lf = Math.log(axes.f((from + c + 0.5) / ratio));
        if (lf < logs[0] - half || lf > logs[logs.length - 1] + half) {
            continue;
        }
        // Columns rise in frequency, so the nearest band only moves up
        while (band < logs.length - 1 && Math.abs(logs[band + 1] - lf) <= Math.abs(logs[band] - lf)) {
            band++;
        }
        map[c] = band;
    }
    return map;
}

/**
 * The time a frame's row stands for: the frames since the last row times the interval, so a poll that missed a
 * frame leaves no gap; one interval for the first row or a new worker (seq not rising); at most 4 intervals.
 */
export function rowSeconds(seq, lastSeq, interval) {
    const frames = null === lastSeq || seq <= lastSeq ? 1 : Math.min(4, seq - lastSeq);
    return frames * interval;
}

/**
 * The rows of the last `span` seconds, newest first. A row is {freqs, levels, seconds}; rows of another band
 * resolution stay and are drawn with their own bands.
 */
export class RowBuffer {
    constructor(span = SPAN) {
        this.span = span;
        this.clear();
    }

    clear() {
        this.rows = [];
        this.seconds = 0;
    }

    push(row) {
        this.rows.unshift(row);
        this.seconds += row.seconds;
        // Keep the row that crosses the span: it fills the image's bottom edge
        while (this.rows.length > 1 && this.seconds - this.rows[this.rows.length - 1].seconds >= this.span) {
            this.seconds -= this.rows.pop().seconds;
        }
    }
}

/**
 * The spectrogram on one canvas. add() draws the new row alone: it shifts the image down by the row's height
 * and puts one row of pixels on top. render() redraws all from the buffer, on resize, a changed range and when
 * shown again. While the page is hidden or the canvas has no size (another editor tab, switched off), rows are
 * only buffered, and the first row that can be drawn again redraws all.
 */
export class Waterfall {
    constructor(canvas) {
        this.canvas = canvas;
        this.buffer = new RowBuffer();
        this.lut = colorMap();
        this.lastSeq = null;
        this.layout = null;
        this.maps = new Map();
    }

    /** Forgets the rows, for another input or a new capture. */
    clear() {
        this.buffer.clear();
        this.lastSeq = null;
        this.render();
    }

    /**
     * One frame's row. seq is the worker's frame number, interval its seconds.
     *
     * @param {{freqs: number[], levels: number[], seq: number, interval: number}} row
     */
    add({ freqs, levels, seq, interval }) {
        const seconds = rowSeconds(seq, this.lastSeq, interval);
        this.lastSeq = seq;
        const row = { freqs, levels, seconds };
        this.buffer.push(row);
        const l = this.layout;
        if (!l || this.stale || l.width !== this.canvas.width) {
            this.render();
            return;
        }
        if (document.hidden) {
            this.stale = true;
            return;
        }
        l.carry += seconds * l.perSecond;
        const height = Math.min(l.height, Math.floor(l.carry));
        l.carry -= height;
        if (height < 1) {
            return;
        }
        const g = this.canvas.getContext('2d');
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        if (height < l.height) {
            g.drawImage(this.canvas, l.left, l.top, l.columns, l.height - height, l.left, l.top + height, l.columns, l.height - height);
        }
        const image = g.createImageData(l.columns, height);
        this.paint(image.data, row, 0, height, l.columns);
        g.putImageData(image, l.left, l.top);
        g.restore();
    }

    /** Redraws everything for the view range {fLow, fHigh, vLow, vHigh}; none keeps the last. */
    render(range = null) {
        this.range = range ?? this.range;
        this.stale = true;
        const prepared = this.range && !document.hidden ? prepare(this.canvas) : null;
        if (null === prepared) {
            return;
        }
        const { g, width, height } = prepared;
        const ratio = this.canvas.width / width;
        const r = this.range;
        const axes = new Axes(MARGIN.left, MARGIN.top, width - MARGIN.left - MARGIN.right, height - MARGIN.top - MARGIN.bottom, r.fLow, Math.max(r.fLow * 2, r.fHigh), r.vLow, r.vHigh);
        const left = Math.round(axes.left * ratio);
        const top = Math.round(axes.top * ratio);
        const columns = Math.max(1, Math.round(axes.width * ratio));
        const rows = Math.max(1, Math.round(axes.height * ratio));
        this.layout = { axes, ratio, left, top, columns, height: rows, perSecond: rows / SPAN, carry: 0, width: this.canvas.width };
        this.maps.clear();
        this.labels(g, axes);
        const image = g.createImageData(columns, rows);
        let y = 0;
        for (const row of this.buffer.rows) {
            const end = Math.min(rows, y + row.seconds * this.layout.perSecond);
            this.paint(image.data, row, Math.round(y), Math.round(end), columns);
            y = end;
            if (y >= rows) {
                break;
            }
        }
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.putImageData(image, left, top);
        g.restore();
        this.stale = false;
    }

    /** Fills pixel rows from…to of an RGBA buffer `columns` wide with one spectrogram row. */
    paint(data, row, from, to, columns) {
        const l = this.layout;
        const r = this.range;
        const key = row.freqs.length;
        if (!this.maps.has(key)) {
            this.maps.set(key, columnBands(row.freqs, l.axes, l.left, columns, l.ratio));
        }
        const map = this.maps.get(key);
        const line = new Uint8ClampedArray(columns * 4);
        const indices = row.levels.map((level) => levelIndex(level, r.vLow, r.vHigh) * 3);
        for (let c = 0; c < columns; c++) {
            const band = map[c];
            if (band < 0) {
                continue;
            }
            const i = indices[band];
            line.set([this.lut[i], this.lut[i + 1], this.lut[i + 2], 255], c * 4);
        }
        for (let y = from; y < to; y++) {
            data.set(line, y * columns * 4);
        }
    }

    /** The time axis on the left and the colour legend with its dB scale under the image. */
    labels(g, axes) {
        g.fillStyle = '#bdbdbd';
        g.strokeStyle = '#ffffff22';
        g.font = '11px sans-serif';
        g.textAlign = 'right';
        // The outer labels stay inside the canvas: top-aligned at the top, bottom-aligned at the bottom
        for (const [t, baseline] of [[0, 'top'], [10, 'middle'], [20, 'bottom']]) {
            g.textBaseline = baseline;
            g.fillText(`${t ? '−' : ''}${t} s`, axes.left - 4, axes.top + (axes.height * t) / SPAN);
        }
        const bar = axes.top + axes.height + 4;
        const gradient = g.createLinearGradient(axes.left, 0, axes.left + axes.width, 0);
        for (let i = 0; i < 256; i += 15) {
            gradient.addColorStop(i / 255, `rgb(${this.lut[i * 3]}, ${this.lut[i * 3 + 1]}, ${this.lut[i * 3 + 2]})`);
        }
        gradient.addColorStop(1, `rgb(${this.lut[765]}, ${this.lut[766]}, ${this.lut[767]})`);
        g.fillStyle = gradient;
        g.fillRect(axes.left, bar, axes.width, 6);
        g.fillStyle = '#bdbdbd';
        g.textBaseline = 'top';
        const span = axes.vHigh - axes.vLow;
        const step = span > 80 ? 20 : span > 40 ? 10 : span > 20 ? 6 : 3;
        for (const v of ticks(axes.vLow, axes.vHigh, step)) {
            // The end labels align inwards, so the first clears the unit and the last the edge
            g.textAlign = v === axes.vLow ? 'left' : v === axes.vHigh ? 'right' : 'center';
            g.fillText(`${v}`, axes.left + (axes.width * (v - axes.vLow)) / span, bar + 8);
        }
        g.textAlign = 'right';
        g.fillText('dB', axes.left - 4, bar + 8);
    }
}
