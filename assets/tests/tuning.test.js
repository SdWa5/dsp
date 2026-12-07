import assert from 'node:assert/strict';
import { test } from 'node:test';
import * as T from '../lib/tuning.js';

const LABELS = { SLOPES: ['Bypass', 'BW -6'], PEQ_TYPES: ['Peak', 'Low Shelf', 'High Shelf', 'Low Pass', 'High Pass', 'Allpass1', 'Allpass2'], COMP_RATIOS: ['1:1.0', '1:1.1'] };

test('values read as the editor shows them', () => {
    assert.equal(T.formatChange('outputs.1.phase', true), 'Inverted');
    assert.equal(T.formatChange('outputs.1.delay', 12), '12 samples (0.25 ms)');
    assert.equal(T.formatChange('outputs.1.gain', 220), '-6.0dB');
    assert.equal(T.formatChange('outputs.1.peq.3.gain', 60), '-6.0dB');
    assert.equal(T.formatChange('outputs.1.peq.3.freq', 170), '1.00KHz');
    assert.equal(T.formatChange('outputs.1.peq.3.type', 6, LABELS), 'Allpass2');
    assert.equal(T.formatChange('outputs.1.lpf.slope', 1, LABELS), 'BW -6');
    assert.equal(T.formatChange('outputs.1.comp.ratio', 1, LABELS), '1:1.1');
    assert.equal(T.formatChange('outputs.1.peq.3.bypass', false), 'Off');
    assert.equal(T.formatChange('outputs.1.gain', null), '–');
});

test('change rows name the setting and flag a read-back that differs', () => {
    const changes = [{ path: 'outputs.1.delay', before: 12, after: 0 }, { path: 'outputs.1.phase', before: true, after: false }];
    const rows = T.changeRows(changes, LABELS, { 'outputs.1.delay': 0, 'outputs.1.phase': true });
    assert.deepEqual(rows.map((r) => [r.setting, r.from, r.to, r.differs]), [
        ['Out2 Delay', '12 samples (0.25 ms)', '0 samples (0.00 ms)', false],
        ['Out2 Phase', 'Inverted', 'Normal', true],
    ]);
    assert.equal(T.changeRows(changes)[0].read, null);
});

test('live events fold into one view, a start begins a new take', () => {
    const events = [
        { seq: 4, phase: 'start', step: 'align', shots: 2 },
        { seq: 5, phase: 'record', shot: 'Out1', k: 0, elapsed: 1.5, total: 6, rms: -30.2, spectrum: { freqs: [1000], mic: [-40] } },
        { seq: 6, phase: 'shot', shot: 'Out1', k: 0, response: { freqs: [1000], db: [-3], coherence: [0.9] } },
    ];
    const view = T.foldLive(T.emptyLive(), events);
    assert.equal(view.seq, 6);
    assert.equal(view.responses.length, 1);
    assert.deepEqual(view.spectrum.mic, [-40]);
    assert.equal(T.foldLive(view, events), view);
    assert.equal(T.liveText(view), 'Analysed shot 1 of 2 (Out1).');
    assert.equal(T.liveText(T.foldLive(view, [{ seq: 7, phase: 'record', shot: 'Out2', k: 1, elapsed: 2, total: 6, rms: -31, spectrum: null }])), 'Recording shot 2 of 2 (Out2), 2.0 of 6.0 s, -31.0 dBFS');
    const next = T.foldLive(view, [{ seq: 8, phase: 'start', step: 'verify', shots: 3 }, { seq: 9, phase: 'error', message: 'busy' }]);
    assert.deepEqual([next.responses, next.step, T.liveText(next)], [[], 'verify', 'The take failed: busy']);
});

test('propose bodies need their groups', () => {
    assert.deepEqual(T.proposeBody('align', { a: 'low', b: 'high' }), { body: { a: 'low', b: 'high' } });
    assert.deepEqual(T.proposeBody('level', { a: 'low', b: 'high', offset: '-3' }), { body: { a: 'low', b: 'high', offset: -3 } });
    assert.deepEqual(T.proposeBody('system', {}), { body: {} });
    assert.ok(T.proposeBody('eq', {}).error);
    assert.ok(T.proposeBody('phase', { a: 'low', b: 'low' }).error);
    assert.ok(T.proposeBody('dance', {}).error);
});

test('plot series keep the order and shift the verify by its offset', () => {
    const proposal = { curves: { predicted: { freqs: [100, 1000], db: [0, 1] }, before: { freqs: [100, 1000], db: [2, 3] } } };
    const series = T.plotSeries(proposal, { offset: 2, measured: { freqs: [100, 1000], db: [2, 4] } });
    assert.deepEqual(series.map((s) => s.key), ['before', 'predicted', 'verified']);
    assert.deepEqual(series[2].db, [0, 2]);
    const centred = T.centred([{ freqs: [100, 1000], db: [4, 6] }]);
    assert.deepEqual(centred[0].db, [-1, 1]);
    assert.equal(T.groupText({ groups: { low: [8, 9], high: [10] } }), 'low = Out1+Out2, high = Out3');
});
