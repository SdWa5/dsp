import assert from 'node:assert/strict';
import test from 'node:test';
import { HALL_PAIRS, pairs, preferred, referenceSession, venueBody, venueTable } from '../lib/venue.js';

test('pairs name the reference input of every spot', () => {
    assert.deepEqual(pairs(HALL_PAIRS), { 1: 1, 2: 3, 3: 2 });
});

test('the card starts with the newest hall and its known sets', () => {
    assert.equal(referenceSession(['2026-12-22-club', '2026-12-20-b-hall', '2026-12-16-a-hall'], '2026-12-22-club'), '2026-12-20-b-hall');
    assert.equal(referenceSession(['2026-12-22-club'], '2026-12-22-club'), '2026-12-22-club');
    assert.equal(referenceSession([], null), '');
    assert.equal(preferred(['a', 'stack-final'], ['stack-final', 'a']), 'stack-final');
    assert.equal(preferred(['a'], ['stack-final']), '');
});

test('the body carries a calibration only where one is chosen', () => {
    const fields = { set: 'stack-after', ref_set: 'top-l', session: 's', compare: 'stack-final', compare_ref_set: '', pairs: '1:1', name: 'hall' };
    const body = { set: 'stack-after', ref_set: 'top-l', session: 's', compare: 'stack-final', compare_ref_set: '', pairs: { 1: 1 } };
    assert.deepEqual(venueBody(fields, { 1: '', 2: '' }), body);
    assert.deepEqual(venueBody(fields, { 1: '', 2: 'in2.txt' }), { ...body, cal: { 2: 'in2.txt' } });
});

test('the table shows the difference first and dashes for missing levels', () => {
    const { head, rows } = venueTable({
        pairs: { 1: 1, 2: 3 },
        bands: [
            { hz: 25.1, label: '25Hz', spots: {}, mean: null },
            { hz: 199.5, label: '200Hz', mean: -0.04, spots: { 1: { venue: 1, reference: 1.04, difference: -0.04 }, 2: { venue: 1, reference: 1, difference: 0 } } },
            { hz: 39.8, label: '40Hz', mean: 2, spots: { 1: { venue: 5, reference: 3, difference: 2 }, 2: { venue: -1.25, reference: null, difference: null } } },
        ],
        sub: { 1: { venue: 9, reference: 6, difference: 3 }, 2: { venue: 5, reference: 6, difference: -1 } },
    });
    assert.deepEqual(head.slice(1, 3), ['IN1', 'IN2 / IN3']);
    assert.deepEqual(rows[0], ['200Hz', '0.0 (+1.0 / +1.0)', '0.0 (+1.0 / +1.0)', '0.0']);
    assert.deepEqual(rows[1], ['40Hz', '+2.0 (+5.0 / +3.0)', '– (−1.3 / –)', '+2.0']);
    assert.deepEqual(rows[2].slice(1), ['+3.0 (+9.0 / +6.0)', '−1.0 (+5.0 / +6.0)', '+1.0']);
    assert.equal(rows.length, 3);
});
