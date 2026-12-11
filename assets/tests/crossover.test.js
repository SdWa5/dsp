import assert from 'node:assert/strict';
import { test } from 'node:test';
import { crossoverChanges, partnerOf, setPartner } from '../lib/crossover.js';

test('the LowPass of the low output pairs with the HighPass of the high output, both ways', () => {
    const pairs = [{ low: 1, high: 0, slope: true }];
    assert.deepEqual(partnerOf(pairs, 1, 'lpf'), { index: 0, kind: 'hpf', slope: true });
    assert.deepEqual(partnerOf(pairs, 0, 'hpf'), { index: 1, kind: 'lpf', slope: true });
    assert.equal(partnerOf(pairs, 1, 'hpf'), null);
    assert.equal(partnerOf(pairs, 0, 'lpf'), null);
    assert.equal(partnerOf(undefined, 0, 'lpf'), null);
});

test('one filter has one partner; null unpairs', () => {
    let pairs = setPartner([], 1, 'lpf', 0, true);
    assert.deepEqual(pairs, [{ low: 1, high: 0, slope: true }]);
    pairs = setPartner(pairs, 1, 'lpf', 2);
    assert.deepEqual(pairs, [{ low: 1, high: 2, slope: false }], 'the LowPass of Out2 moves to Out3');
    pairs = setPartner(pairs, 2, 'hpf', 3);
    assert.deepEqual(pairs, [{ low: 3, high: 2, slope: false }], 'the HighPass of Out3 takes another partner');
    pairs = setPartner([...pairs, { low: 5, high: 4, slope: false }], 2, 'hpf', null);
    assert.deepEqual(pairs, [{ low: 5, high: 4, slope: false }]);
    assert.deepEqual(setPartner([], 2, 'hpf', 2), [], 'not with itself');
});

test('a filter change lands on the partner, its slope only when linked, never inside the link group', () => {
    const pairs = [{ low: 1, high: 0, slope: false }, { low: 3, high: 2, slope: true }];
    assert.deepEqual(crossoverChanges(pairs, [1], 'lpf', { freq: 120, slope: 10 }), [{ index: 0, kind: 'hpf', freq: 120 }]);
    assert.deepEqual(crossoverChanges(pairs, [2], 'hpf', { freq: 90, slope: 8 }), [{ index: 3, kind: 'lpf', freq: 90, slope: 8 }]);
    assert.deepEqual(crossoverChanges(pairs, [1, 0], 'lpf', { freq: 120, slope: 10 }), [], 'partner in the same group');
    assert.deepEqual(crossoverChanges(pairs, [1, 3], 'lpf', { freq: 120, slope: 10 }).map((c) => c.index), [0, 2]);
    assert.deepEqual(crossoverChanges([], [1], 'lpf', { freq: 1, slope: 1 }), []);
});
