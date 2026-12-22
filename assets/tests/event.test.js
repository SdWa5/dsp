import test from 'node:test';
import assert from 'node:assert/strict';
import { clock, slug, spotsBody } from '../lib/event.js';

const evening = new Date(2026, 11, 9, 8, 5);

test('the clock is the time of day with two digits each', () => {
    assert.equal(clock(evening), '08:05');
});

test('a new event is named by its day and a plain name', () => {
    assert.equal(slug('Krampustek', evening), '2026-12-09-krampustek');
    assert.equal(slug('  Größe & Café / 2 ', evening), '2026-12-09-groesse-cafe-2');
    assert.equal(slug(' ../ ', evening), '');
});

test('the places keep other inputs and send an empty field as null', () => {
    const row = { input: '1', mic: ' M1 ', spot: 'P1', distance_cm: '500', height_cm: '' };
    const other = { mic: 'M4', spot: 'P4', distance_cm: 700, height_cm: 160 };

    assert.deepEqual(spotsBody('21.5', [row], { 1: other, 4: other }, evening), {
        time: '08:05',
        temperature_c: 21.5,
        inputs: { 1: { mic: 'M1', spot: 'P1', distance_cm: 500, height_cm: null }, 4: other },
    });
});
