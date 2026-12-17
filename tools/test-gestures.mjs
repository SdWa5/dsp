/**
 * Browser checks of the gestures that must not write by accident: wheel, double-click and touch tap on a changed
 * field, and of the test tone notice. Every API request is mocked, so nothing reaches a device.
 *
 * PLAYWRIGHT_MODULE=/path/to/playwright/index.mjs SDWA5_DSP_TEST_PASSWORD=... node tools/test-gestures.mjs
 */
import assert from 'node:assert/strict';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const url = process.env.SDWA5_DSP_TEST_URL || 'https://sdwa5-dsp.ddev.site';
const browser = await chromium.launch({ headless: true });

async function open(width) {
    const page = await browser.newPage({ ignoreHTTPSErrors: true, locale: 'en-GB', viewport: { width, height: 1000 }, hasTouch: true });
    const commands = [];
    const errors = [];
    const dialogs = [];
    let accept = false;
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('dialog', async (dialog) => {
        dialogs.push(dialog.message());
        await (accept ? dialog.accept() : dialog.dismiss());
    });

    let remote = null;
    let cutOff = null;
    let stalled = false;
    await page.route('**/api/**', async (route) => {
        const name = new URL(route.request().url()).pathname.replace('/api/', '');
        let result = {};
        if ('status' === name) {
            result = { connected: true, bridge: true, target: 'mock', riders: [], queued: 0, resync: null };
        } else if ('state' === name) {
            result = remote;
        } else if (['autoeq', 'tuning'].includes(name)) {
            result = { session: null, devices: [], backups: [], recorder: false, device: '', live: 0 };
        } else if ('measuring' === name) {
            result = { measuring: false, captures: [], restore: cutOff };
        } else if ('measuring/restore' === name) {
            cutOff = null;
            result = { restored: true };
        } else if ('write' === name && stalled) {
            return; // the wifi hangs: no answer at all
        } else if ('write' === name) {
            commands.push(...route.request().postDataJSON().commands);
            // What the editor wrote is what the device now holds
            remote = await page.evaluate(() => window.testDevice.store.state);
        }
        await route.fulfill({ json: result });
    });
    await page.addInitScript(() => {
        window.EventSource = class extends EventTarget {
            constructor() {
                super();
                setTimeout(() => {
                    const state = JSON.parse(document.getElementById('sdwa5-dsp-defaults')?.textContent ?? 'null');
                    if (null === state) {
                        return;
                    }
                    Object.assign(state, { sub_extra: [0, 0], tone_mode: 0, tone_freq: 0, working_status: 0, device_id: 1 });
                    for (const side of ['inputs', 'outputs']) {
                        state[side].forEach((channel, i) => { channel.link = 1 << i; });
                    }
                    // Out1: a limiter and a low pass, the settings a stray tap must not switch off
                    Object.assign(state.outputs[0].comp, { ratio: 15, threshold: 180 });
                    Object.assign(state.outputs[0].lpf, { freq: 100, slope: 10 });
                    state.outputs[0].peq[0].gain = 60;
                    this.dispatchEvent(new MessageEvent('status', { data: JSON.stringify({ connected: true, bridge: true, target: 'mock', riders: [], queued: 0, resync: null }) }));
                    this.dispatchEvent(new MessageEvent('state', { data: JSON.stringify(state) }));
                    window.baseline = state;
                    // The meters are the stream's sign of life
                    setInterval(() => this.dispatchEvent(new MessageEvent('meters', { data: JSON.stringify({ levels: Array(16).fill(-90) }) })), 500);
                }, 30);
            }

            close() {}
        };
    });

    await page.goto(`${url}/login`);
    await page.fill('[name=_password]', process.env.SDWA5_DSP_TEST_PASSWORD ?? '');
    await page.click('button[type=submit]');
    await page.waitForFunction(() => window.baseline);
    remote = await page.evaluate(() => window.baseline);
    await page.evaluate(async () => {
        const asset = performance.getEntriesByType('resource').find((entry) => /\/assets\/lib\/device-[^/]+\.js/.test(entry.name));
        window.testDevice = await import(asset.name);
    });

    return {
        page, commands, errors, dialogs,
        answer: (yes) => { accept = yes; },
        cutOff: (time) => { cutOff = time; },
        stall: (on) => { stalled = on; },
        show: (name) => page.locator(`button[role=tab][data-page=${name}]`).click(),
        value: (path) => page.evaluate((p) => window.testDevice.store.get(p), path),
        /** Waits until the queue and the history are through, then returns and forgets what was sent. */
        sent: async () => {
            await page.waitForTimeout(150);
            await page.waitForFunction(() => !window.testDevice.history.history.busy && !window.testDevice.history.history.pending.length);
            dialogs.length = 0;
            return commands.splice(0);
        },
    };
}

try {
    for (const width of [1440, 390]) {
        const { page, errors, dialogs, answer, cutOff, stall, show, value, sent } = await open(width);
        await show('comp');
        const fader = page.locator('section[data-page=comp] [data-fader-bind-value="outputs.0.comp.ratio"]');
        const slider = fader.locator('input[type=range]');
        await slider.scrollIntoViewIfNeeded();
        const ratio = await value('outputs.0.comp.ratio');

        // A scroll across a fader without the focus writes nothing
        const box = await slider.boundingBox();
        await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
        for (let i = 0; i < 15; i++) {
            await page.mouse.wheel(0, 8);
        }
        assert.deepEqual(await sent(), [], 'wheel without focus');
        assert.equal(await value('outputs.0.comp.ratio'), ratio);

        // With the focus a swipe of 120 px moves one step, a sideways one none
        await slider.scrollIntoViewIfNeeded();
        await slider.focus();
        const focused = await slider.boundingBox();
        await page.mouse.move(focused.x + focused.width / 2, focused.y + focused.height / 2);
        for (let i = 0; i < 15; i++) {
            await page.mouse.wheel(0, 8);
        }
        await page.mouse.wheel(200, 0);
        assert.equal((await sent()).length, 1, 'wheel with focus');
        assert.equal(await value('outputs.0.comp.ratio'), ratio - 1);

        // A double click asks with both values, and a No keeps the setting
        answer(false);
        await slider.dispatchEvent('dblclick');
        assert.match(dialogs[0] ?? '', /^Reset Out1 Compressor Ratio from 1:\S+ to 1:1\.0\?$/);
        assert.deepEqual(await sent(), [], 'double click refused');
        answer(true);
        await slider.dispatchEvent('dblclick');
        assert.equal((await sent()).length, 1, 'double click confirmed');
        assert.equal(await value('outputs.0.comp.ratio'), 0);

        // A tap on the bar of a changed field asks as well
        const field = page.locator('section[data-page=comp] [data-fader-bind-value="outputs.0.comp.threshold"] .fader__value');
        await field.scrollIntoViewIfNeeded();
        const edge = await field.boundingBox();
        answer(false);
        await page.touchscreen.tap(edge.x + 4, edge.y + edge.height / 2);
        await page.waitForTimeout(50);
        assert.match(dialogs[0] ?? '', /^Reset Out1 Compressor Threshold from \S+dB to \S+dB\?$/);
        assert.deepEqual(await sent(), [], 'tap refused');
        assert.equal(await value('outputs.0.comp.threshold'), 180);
        answer(true);
        await page.touchscreen.tap(edge.x + 4, edge.y + edge.height / 2);
        assert.equal((await sent()).length, 1, 'tap confirmed');

        // The faders of the EQ
        await show('outputs0');
        const peq = page.locator('section[data-page=outputs0] [data-peq-target=paramGain]');
        await peq.scrollIntoViewIfNeeded();
        answer(false);
        await peq.dispatchEvent('dblclick');
        assert.match(dialogs[0] ?? '', /^Reset Out1 peq Band 1 Gain from -6\.0dB to \S*0\.0dB\?$/);
        assert.deepEqual(await sent(), [], 'EQ double click refused');
        assert.equal(await value('outputs.0.peq.0.gain'), 60);

        // The slope of the low pass, which a tap would bypass
        const slope = page.locator('section[data-page=outputs0] [data-peq-target=filterSlope][data-peq-kind-param=lpf]');
        await slope.scrollIntoViewIfNeeded();
        const select = await slope.boundingBox();
        await page.touchscreen.tap(select.x + 4, select.y + select.height / 2);
        await page.waitForTimeout(50);
        assert.match(dialogs[0] ?? '', /^Reset Out1 LPF slope from /);
        assert.deepEqual(await sent(), [], 'slope tap refused');
        assert.equal(await value('outputs.0.lpf.slope'), 10);

        // The test tone shows on every page, goes off with one click, and undo cannot bring it back
        const tone = page.locator('.tone-on[data-controller=tone]');
        assert.equal(await tone.isVisible(), false);
        await page.evaluate(() => {
            const { store, history } = window.testDevice;
            history.reset();
            store.edits.clear();
            store.replace({ ...structuredClone(store.state), tone_mode: 1 });
        });
        assert.equal(await tone.isVisible(), true);
        assert.equal(await tone.locator('b').textContent(), 'Test tone on: Pink Noise');
        await tone.locator('button').click();
        assert.deepEqual((await sent()).map((command) => [command.command, command.args.mode]), [['testTone', 0]]);
        assert.equal(await tone.isVisible(), false);
        assert.equal(await page.evaluate(() => window.testDevice.history.history.undo.length), 0);

        // Mute works while an undo, a recall or a tuning write holds the editor, other controls wait
        await show('gain');
        await page.evaluate(() => { window.testDevice.history.locked = true; });
        const strip = (bind) => page.locator(`section[data-page=gain] [data-toggle-bind-value="${bind}"]`);
        await strip('inputs.0.phase').dispatchEvent('click');
        await strip('outputs.1.mute').click();
        await page.evaluate(() => { window.testDevice.history.locked = false; });
        assert.deepEqual((await sent()).map((command) => [command.command, command.args.channel, command.args.on]), [['mute', 9, true]]);

        // On a stalled wifi a mute says that it has not arrived, then springs back, and the next one goes through
        stall(true);
        const mute = strip('outputs.2.mute');
        const message = page.locator('[data-editor-target=error]');
        await mute.click();
        assert.equal(await value('outputs.2.mute'), true);
        await page.waitForTimeout(2500);
        assert.equal(await message.textContent(), 'The board has not confirmed the last change yet.');
        await page.waitForFunction(() => false === window.testDevice.store.get('outputs.2.mute'), null, { timeout: 6000 });
        assert.equal(await message.textContent(), 'The board did not answer within 6 s. Check the wifi.');
        stall(false);
        await sent();
        await mute.click();
        assert.deepEqual((await sent()).map((command) => [command.command, command.args.channel, command.args.on]), [['mute', 10, true]]);

        // A measurement that was cut off shows a notice, whose button puts the device back
        const notice = page.locator('.tone-on[data-controller=restore]');
        assert.equal(await notice.isVisible(), false);
        cutOff('2026-12-17T14:00:00+01:00');
        await notice.waitFor({ state: 'visible', timeout: 3000 });
        assert.match(await notice.locator('b').textContent(), /^The measurement of \S.*2026.* was cut off\. Its test tone and mutes may still be on\.$/);
        assert.ok(await notice.locator('button').evaluate((button) => {
            const { top, bottom } = button.getBoundingClientRect();
            return top >= 0 && bottom <= window.innerHeight;
        }), 'in view wherever the page is scrolled');
        if (process.env.SDWA5_DSP_TEST_SCREENSHOTS) {
            await page.screenshot({ path: `${process.env.SDWA5_DSP_TEST_SCREENSHOTS}/restore-${width}.png` });
        }
        await notice.locator('button').click();
        await notice.waitFor({ state: 'hidden', timeout: 3000 });
        await page.waitForTimeout(1200);
        assert.equal(await notice.isVisible(), false, 'the next poll keeps it hidden');

        assert.deepEqual(errors, []);
        console.log(`${width} px: wheel, double click, tap, test tone, stalled wifi and restore notice ok`);
        await page.close();
    }
} finally {
    await browser.close();
}
