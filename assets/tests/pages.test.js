import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pageFor } from '../lib/pages.js';

test('a known page comes from the hash, anything else falls back', () => {
    const pages = ['gain', 'outputs2', 'analyzer'];
    assert.equal(pageFor('#outputs2', pages), 'outputs2');
    assert.equal(pageFor('analyzer', pages), 'analyzer');
    assert.equal(pageFor('#nothing', pages), 'gain');
    assert.equal(pageFor('', pages), 'gain');
    assert.equal(pageFor(null, pages, 'analyzer'), 'analyzer');
});
