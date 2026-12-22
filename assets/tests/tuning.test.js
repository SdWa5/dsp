import assert from 'node:assert/strict';
import { test } from 'node:test';
import * as S from '../lib/scale.js';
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

test('change rows mark the edited settings', () => {
    const changes = [{ path: 'outputs.1.delay', before: 12, after: 6 }, { path: 'outputs.1.phase', before: true, after: false }];
    assert.deepEqual(T.changeRows(changes, LABELS, null, ['outputs.1.delay']).map((r) => r.edited), [true, false]);
    assert.deepEqual(T.changeRows(changes).map((r) => r.edited), [false, false]);
});

test('a change edits as the editor types it', () => {
    const delay = T.editor('outputs.1.delay', LABELS);
    assert.equal(delay.text(12), '12');
    assert.equal(delay.parse('10'), 10);
    assert.equal(delay.parse('0.5 ms'), 24);
    assert.equal(delay.parse('x'), null);
    assert.equal(T.editor('outputs.1.peq.3.freq', LABELS).parse('1k'), S.hzToIndex(1000));
    assert.equal(T.editor('outputs.1.peq.3.gain', LABELS).parse('-3'), S.dbToPeqGain(-3));
    assert.equal(T.editor('outputs.1.gain', LABELS).parse('-6'), S.dbToGain(-6));
    assert.equal(T.editor('outputs.1.peq.3.q', LABELS).parse('x'), null);
    assert.deepEqual(T.editor('outputs.1.phase', LABELS).options, [[false, 'Normal'], [true, 'Inverted']]);
    assert.deepEqual(T.editor('outputs.1.peq.3.bypass', LABELS).options, [[true, 'On'], [false, 'Off']]);
    assert.deepEqual(T.editor('outputs.1.peq.3.type', LABELS).options.at(-1), [6, 'Allpass2']);
    assert.deepEqual(T.editor('outputs.1.comp.ratio', LABELS).options, [[0, '1:1.0'], [1, '1:1.1']]);
    const gain = T.editor('outputs.1.peq.3.gain', LABELS);
    assert.equal(gain.parse(gain.text(60)), 60);
});

test('the table keeps a change edited back to its value before', () => {
    const proposed = [{ path: 'outputs.1.delay', before: 12, after: 0 }, { path: 'outputs.1.phase', before: true, after: false }];
    const proposal = { proposed: { changes: proposed }, changes: [{ path: 'outputs.1.phase', before: true, after: false }] };
    assert.deepEqual(T.shownChanges(proposal, false).map((c) => c.after), [12, false]);
    assert.equal(T.shownChanges(proposal, true), proposal.changes);
    assert.equal(T.shownChanges({ changes: proposed }, false), proposed);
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

test('runs and region are optional, and both ends of a region belong together', () => {
    const groups = { a: 'low', b: 'high' };
    assert.deepEqual(T.proposeBody('align', { ...groups, runs: '', from: '', to: '' }), { body: groups });
    assert.deepEqual(T.proposeBody('align', { ...groups, runs: '3', from: '70', to: '140' }), { body: { ...groups, runs: 3, from: 70, to: 140 } });
    assert.deepEqual(T.proposeBody('phase', { ...groups, runs: '3', from: '70', to: '140' }), { body: { ...groups, from: 70, to: 140 } });
    for (const wrong of [{ from: '70' }, { to: '140' }, { from: '140', to: '70' }, { runs: '11' }, { runs: '0' }, { runs: '1.5' }]) {
        assert.ok(T.proposeBody('align', { ...groups, ...wrong }).error, JSON.stringify(wrong));
    }
});

test('a start sends only what is set', () => {
    const fields = {
        rig: 'device', capture: 'default', mic_channels: '1,2', groups: ' low:out1  high:dsp2:out2,out3 ', bands: '3,2,2', target: 'flat',
        reference_output: 'out7', reference_input: '6', trim: '-20', dsps: '', seconds: '', playback: 'default', map: 'out1:1, out2:2',
    };
    const rig = { rig: 'device', capture: 'default', mic_channels: [1, 2], reference_output: 'out7', reference_input: 6, trim: -20 };
    assert.deepEqual(T.startBody(fields, { 1: '', 3: '/c/in3.txt' }), { rig, groups: { low: 'out1', high: 'dsp2:out2,out3' }, bands: [3, 2, 2], target: 'flat' });
    assert.deepEqual(T.startBody({ ...fields, dsps: 'dcx:/dev/ttyUSB0 b.sock,8', seconds: '10' }, { 2: '/c/in2.txt' }).rig, { ...rig, cal: { 2: '/c/in2.txt' }, dsps: ['dcx:/dev/ttyUSB0', 'b.sock,8'], seconds: 10 });
    assert.deepEqual(T.startBody({ ...fields, rig: 'laptop' }).rig, { rig: 'laptop', capture: 'default', mic_channels: [1, 2], playback: 'default', map: { out1: 1, out2: 2 } });
});

test('the event setup takes the files of the newest matching set', () => {
    const file = (name) => ({ name, path: `/c/${name}` });
    const files = ['e-match-2-r2-in2.txt', 'e-match-2-r1-in3.txt', 'e-match-2-r1-in2.txt', 'e-match-r1-in2.txt', 'e-match-r1-in4.txt', 'other-r1-in2.txt'].map(file);
    assert.deepEqual(T.eventCalibrations(files, 'e'), { 2: '/c/e-match-2-r1-in2.txt', 3: '/c/e-match-2-r1-in3.txt' });
    assert.deepEqual(T.eventCalibrations(files, null), {});
});

test('the level row moves its groups by the same amount or not at all', () => {
    const session = { groups: { skram: [10], flexy: [11], tops: [12, 13], far: [25] } };
    const state = { outputs: [280, 280, 270, 200, 400, 398, 0, 280].map((gain) => ({ gain })) };
    assert.deepEqual(T.levelValues(session, ['skram', 'flexy'], -0.5, state), { values: { 'outputs.2.gain': 265, 'outputs.3.gain': 195 } });
    assert.deepEqual(T.levelValues(session, ['skram', 'flexy'], 1, state), { values: { 'outputs.2.gain': 280, 'outputs.3.gain': 210 } });
    assert.ok(T.levelValues(session, ['skram', 'tops'], 1, state).error);
    assert.deepEqual(T.levelValues(session, ['tops'], -1, state), { values: { 'outputs.4.gain': 390, 'outputs.5.gain': 388 } });
    assert.ok(T.levelValues({ groups: { muted: [14] } }, ['muted'], 1, state).error);
    assert.ok(T.levelValues(session, ['far'], 1, state).error);
    assert.ok(T.levelValues(session, [], 1, state).error);
    assert.ok(T.levelValues(session, ['skram'], 1, null).error);
});

test('outputs carry the DSP they sit on', () => {
    const session = { groups: { low: [8], high: [25, 8] } };
    assert.deepEqual(T.sessionOutputs(session), [{ label: 'Out1', name: 'Out1' }, { label: 'DSP2 Out2', name: 'dsp2:out2' }]);
    assert.equal(T.groupText(session), 'low = Out1, high = DSP2 Out2+Out1');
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

test('the verify verdict names the worst band, none without one', () => {
    const bands = [{ label: '1kHz', hz: 1000, deviation: -0.2 }, { label: '1.6kHz', hz: 1600, deviation: 1.4 }];
    assert.equal(T.verdict({ pass: false, worst: '1.6kHz', limit: 1, bands }), 'Fail at 1.6kHz: 1.40 dB off, limit 1 dB.');
    assert.equal(T.verdict({ pass: true, worst: '1kHz', limit: 1, bands }), 'Pass: every third-octave band within 1 dB of the prediction (worst 0.20 dB at 1kHz).');
    assert.equal(T.verdict({ pass: null, worst: null, limit: 1, bands: [] }), '');
    assert.equal(T.verdict({ max: 0.3 }), '');
});

test('the question before a take names the level and the outputs', () => {
    const groups = { low: [8], high: [9, 10] };
    assert.equal(T.noiseQuestion({ rig: { rig: 'device', trim: -12, reference_output: 'out7' }, groups }),
        'Play pink noise with the gain changed by -12 dB? Outputs, with the ones linked to them: low = Out1, high = Out2+Out3. The reference output out7 plays at its own gain.');
    assert.equal(T.noiseQuestion({ rig: { rig: 'laptop' }, groups }), 'Play noise at -20 dBFS? Outputs: low = Out1, high = Out2+Out3');
});

test('micChannels reads one input or a comma list', () => {
    assert.deepEqual(T.micChannels('1'), [1]);
    assert.deepEqual(T.micChannels(' 1, 2,3 '), [1, 2, 3]);
});

test('checkRows keeps one mic as it was and lists every further mic', () => {
    const r = (output, polarity, delayMs) => ({ output, rms: -30, coherent: '100 Hz to 1 kHz', polarity, delayMs, snr: null, flags: [] });
    const one = T.checkRows({ rows: [r('Out1', 'normal', 2.9)] });
    assert.deepEqual(one, [['Out1', '-30.0 dBFS', '100 Hz to 1 kHz', 'normal', '2.90 ms', '–', '–']]);

    const three = T.checkRows({
        rows: [r('Out1', 'normal', 2.9)],
        mics: [{ mic: 'input 2', rows: [r('Out1', 'normal', 3.1)] }, { mic: 'input 3', rows: [r('Out1', 'unclear', null)] }],
        spread: { Out1: 0.2 },
    });
    assert.deepEqual(three.map((row) => row[0]), ['Out1 · first mic', 'Out1 · input 2', 'Out1 · input 3']);
    assert.equal(three[0][6], 'spread 0.20 ms');
    assert.equal(three[2][4], '–');
});
