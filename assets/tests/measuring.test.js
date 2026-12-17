import assert from 'node:assert/strict';
import { test } from 'node:test';
import { describeMeasuring } from '../lib/measuring.js';

test('idle is off', () => {
    assert.deepEqual(describeMeasuring({ measuring: false, listening: false }), { state: 'off', text: 'No measurement running' });
});

test('a take or a test signal is red and asks for quiet', () => {
    assert.deepEqual(describeMeasuring({ measuring: true, listening: false }), { state: 'on', text: 'Measuring: keep quiet' });
});

test('the analyzer live capture listens without asking for quiet', () => {
    const light = describeMeasuring({ measuring: false, listening: true });
    assert.equal(light.state, 'listening');
    assert.doesNotMatch(light.text, /keep quiet/);
    assert.match(light.text, /Analyzer listening/);
});

test('a take beside the listening analyzer stays red and names both', () => {
    const light = describeMeasuring({ measuring: true, listening: true });
    assert.equal(light.state, 'on');
    assert.match(light.text, /keep quiet/);
    assert.match(light.text, /Analyzer listening/);
});

test('an older answer without listening still shows a take', () => {
    assert.equal(describeMeasuring({ measuring: true }).state, 'on');
    assert.equal(describeMeasuring({ measuring: false }).state, 'off');
});
