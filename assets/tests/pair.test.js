import assert from 'node:assert/strict';
import test from 'node:test';
import { pairFiles } from '../lib/pair.js';

test('only the files of the event are offered, pair by pair', () => {
    const files = { matrix: ['2026-12-19-club-2', '2026-12-19-club', '2026-12-18-hall'], dcx: ['2026-12-19-clubhouse', '2026-12-19-club'] };
    assert.deepEqual(pairFiles(files, '2026-12-19-club'), ['2026-12-19-club.bin', '2026-12-19-club.dcx.json', '2026-12-19-club-2.bin']);
    assert.deepEqual(pairFiles({ matrix: [], dcx: [] }, '2026-12-19-club'), []);
});
