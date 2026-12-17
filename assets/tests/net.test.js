import assert from 'node:assert/strict';
import { test } from 'node:test';
import { limitOf, noticeLate, Watchdog } from '../lib/net.js';
import { api, queue, store } from '../lib/device.js';
import { Store } from '../lib/store.js';

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

test('short calls have a limit, takes have none', () => {
    assert.equal(limitOf('write'), 6);
    for (const path of ['tuning/check', 'autoeq/record', 'dcx', 'upload', 'measuring/restore']) {
        assert.equal(limitOf(path), null, path);
    }
});

test('a late answer is announced once and cleared, a quick one not', async () => {
    const calls = [];
    const run = (ms) => noticeLate(() => wait(ms).then(() => 'ok'), 0.02, () => calls.push('late'), (late) => calls.push(late));
    assert.equal(await run(60), 'ok');
    assert.equal(await run(0), 'ok');
    await wait(40);
    assert.deepEqual(calls, ['late', true, false]);
});

test('the watchdog bites only after a first sign of life', () => {
    let now = 0;
    const dog = new Watchdog(10, () => now);
    now = 60000;
    assert.equal(dog.silent, false);
    dog.seen();
    now += 10000;
    assert.equal(dog.silent, false);
    now += 1;
    assert.equal(dog.silent, true);
    dog.seen();
    assert.equal(dog.silent, false);
});

test('a stalled call ends with a message', async (t) => {
    t.mock.method(AbortSignal, 'timeout', () => AbortSignal.abort(new DOMException('The operation timed out.', 'TimeoutError')));
    t.mock.method(globalThis, 'fetch', async (url, { signal }) => { signal.throwIfAborted(); });

    await assert.rejects(api('write', { commands: [] }), { message: 'The board did not answer within 6 s. Check the wifi.' });
});

test('an answer that breaks off is no success', async (t) => {
    const answer = (json) => ({ status: 200, ok: true, json });
    const fetch = t.mock.method(globalThis, 'fetch', async () => answer(async () => { throw new TypeError('network error'); }));
    await assert.rejects(api('write', { commands: [] }), { message: 'network error' });

    fetch.mock.mockImplementation(async () => answer(async () => JSON.parse('')));
    assert.deepEqual(await api('write', { commands: [] }), {});
});

test('a failed write keeps the edits made after it', () => {
    let now = 0;
    const own = new Store(1500, () => now);
    own.replace({ mute: false, gain: 1 });
    own.set('mute', true);
    now = 100;
    const sentAt = now;
    now = 5000;
    own.set('gain', 2);
    now = 7000;
    own.fallBack(sentAt);
    assert.deepEqual(own.state, { mute: false, gain: 2 });
});

test('a write that does not get through shows what the device holds', async (t) => {
    t.mock.method(globalThis, 'fetch', async () => { throw new TypeError('Failed to fetch'); });
    store.replace({ outputs: [{ mute: false }] });
    store.set('outputs.0.mute', true);

    await queue.push({ command: 'mute', args: { channel: 8, on: true } });

    assert.equal(store.get('outputs.0.mute'), false);
});
