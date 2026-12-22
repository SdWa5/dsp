import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { writeBody } from '../lib/dcx.js';
import { t } from '../lib/i18n.js';

// The DCX2496 page controller against a minimal DOM: the server formats every value, the page only places it.
const body = readFileSync(new URL('../controllers/dcx_controller.js', import.meta.url), 'utf8')
    .replace(/^import .*;\n/gm, '').replace('export default class', 'return class');

class Node {
    constructor(tag) {
        this.tag = tag;
        this.children = [];
        this.dataset = {};
        this.hidden = false;
        this.ownText = '';
    }

    append(...nodes) {
        this.children.push(...nodes);
    }

    replaceChildren(...nodes) {
        this.children = nodes;
    }

    set textContent(text) {
        this.ownText = text;
        this.children = [];
    }

    get textContent() {
        return this.ownText + this.children.map((child) => ('string' === typeof child ? child : child.textContent)).join('');
    }

    querySelector(tag) {
        for (const child of this.children) {
            if ('string' === typeof child) {
                continue;
            }
            if (child.tag === tag) {
                return child;
            }
            const found = child.querySelector(tag);
            if (null !== found) {
                return found;
            }
        }

        return null;
    }

    cloneNode() {
        const copy = new Node(this.tag);
        copy.children = this.children.map((child) => ('string' === typeof child ? child : child.cloneNode()));

        return copy;
    }
}

function page(answer) {
    globalThis.document = { createElement: (tag) => new Node(tag) };
    const Controller = new Function('Controller', 'writeBody', 't', 'api', body)(class {}, writeBody, t, async (path, data, method) => {
        assert.deepEqual([path, data, method], ['dcx', undefined, 'GET']);
        if (answer instanceof Error) {
            throw answer;
        }

        return answer;
    });
    const controller = new Controller();
    const setupCells = ['output_config', 'stereolink'].map((key) => Object.assign(new Node('td'), { dataset: { key } }));
    const fold = (table) => {
        const template = new Node('template');
        template.dataset.table = table;
        const content = new Node('table');
        content.append(new Node('thead'), new Node('tbody'));
        template.content = content;

        return template;
    };
    Object.assign(controller, {
        readTarget: { disabled: false },
        statusTarget: new Node('p'),
        groupTargets: [new Node('section'), new Node('section'), new Node('section')].map((group) => Object.assign(group, { hidden: true })),
        setupTarget: { querySelectorAll: () => setupCells },
        inputsTarget: new Node('tbody'),
        outputsTarget: new Node('tbody'),
        foldTargets: [fold('delay'), fold('eq'), fold('dynamic_eq')],
    });

    return { controller, setupCells };
}

const SHEET = {
    setup: { output_config: 'lhlhlh', stereolink: 'on' },
    inputs: [{ input: 'In A', gain: '+0.0 dB', mute: '', eq: { summary: 'off × 0', table: 'eq', rows: [] } }],
    outputs: [{
        output: 'Out2',
        name: 'Left Hi',
        limiter: 'on · -10.3 dB · 119 ms',
        eq: { summary: 'off × 1', table: 'eq', rows: [['1', 'Bandpass', '3850 Hz', '-3.0 dB', '1', '12dB']] },
    }],
};

test('a readback fills the setup, both tables and opens folds into their template table', async () => {
    const { controller, setupCells } = page({ port: '/dev/ttyUSB0', sha256: 'b67b82c578718956286f', sheet: SHEET });
    try {
        await controller.read();

        assert.deepEqual(setupCells.map((cell) => cell.textContent), ['lhlhlh', 'on']);
        assert.equal(controller.statusTarget.textContent, '/dev/ttyUSB0 · sha256 b67b82c57871');
        assert.ok(controller.groupTargets.every((group) => !group.hidden));
        assert.equal(controller.readTarget.disabled, false);

        const [input] = controller.inputsTarget.children;
        assert.deepEqual(input.children.map((td) => td.textContent), ['In A', '+0.0 dB', '', 'off × 0']);
        assert.equal(input.children[3].children[0], 'off × 0', 'a fold without rows is its summary alone');

        const [output] = controller.outputsTarget.children;
        assert.deepEqual(output.children.slice(0, 3).map((td) => td.textContent), ['Out2', 'Left Hi', 'on · -10.3 dB · 119 ms']);
        const details = output.children[3].children[0];
        assert.equal(details.tag, 'details');
        assert.equal(details.children[0].tag, 'summary');
        assert.equal(details.children[0].textContent, 'off × 1');
        const band = details.querySelector('tbody').children[0];
        assert.deepEqual(band.children.map((td) => td.textContent), ['1', 'Bandpass', '3850 Hz', '-3.0 dB', '1', '12dB']);
    } finally {
        delete globalThis.document;
    }
});

test('a device that does not answer shows the error and leaves the tables hidden', async () => {
    const { controller } = page(new Error('No stable readback'));
    try {
        await controller.read();

        assert.equal(controller.statusTarget.textContent, 'No stable readback');
        assert.ok(controller.groupTargets.every((group) => group.hidden));
        assert.equal(controller.readTarget.disabled, false);
    } finally {
        delete globalThis.document;
    }
});

test('a preview takes a file by name or pairs, never both', () => {
    assert.deepEqual(writeBody('preset:2026-12-18-hall-tuned', false, ' '), { preset: '2026-12-18-hall-tuned' });
    assert.deepEqual(writeBody('backup:before-1.json', true, ''), { backup: 'before-1.json', any_target: true });
    assert.deepEqual(writeBody('', false, ' out1.mute=on  out2.gain=-3 '), { values: ['out1.mute=on', 'out2.gain=-3'] });
    assert.throws(() => writeBody('preset:a', false, 'out1.mute=on'), /not both/);
    assert.throws(() => writeBody('', false, ''), /first/);
});

/** The Write card with a scripted API; calls lists every request. */
function writeCard(answers, confirmed = true) {
    globalThis.document = { createElement: (tag) => new Node(tag) };
    globalThis.window = {
        confirm: (question) => { calls.push(question); return confirmed; },
        dispatchEvent: (event) => { calls.push(event.type); },
    };
    const calls = [];
    const Controller = new Function('Controller', 'writeBody', 't', 'clock', 'api', body)(class {}, writeBody, t, () => '18:05', async (path, data) => {
        calls.push([path, data]);
        const answer = answers[path];
        if (answer instanceof Error) {
            throw answer;
        }

        return answer;
    });
    const groups = { preset: new Node('optgroup'), backup: new Node('optgroup') };
    const controller = Object.assign(new Controller(), {
        readTarget: { disabled: false },
        previewTarget: { disabled: false },
        writeTarget: { disabled: true },
        saveTarget: { disabled: false },
        statusTarget: new Node('p'),
        resultTarget: new Node('p'),
        changesTarget: { hidden: true },
        rowsTarget: new Node('tbody'),
        sourceTarget: { value: '', querySelector: (selector) => groups[selector.match(/"(\w+)"/)[1]] },
        anyTargetTarget: { checked: false },
        valuesTarget: { value: 'out6.mute=on' },
        nameTarget: { value: ' show ' },
        show: () => calls.push('sheet'),
    });

    return { controller, calls, groups };
}

const FILES = { presets: ['hall'], backups: ['before-1.json'] };

test('only a preview with changes unlocks the write, and any edit locks it again', async () => {
    const { controller, groups } = writeCard({ 'dcx/files': FILES, 'dcx/preview': { sha256: 'aa', changes: [{ path: 'out6.mute', now: 'false', write: 'true' }], links: [] } });
    try {
        await controller.connect();
        assert.equal(groups.preset.children[0].value, 'preset:hall');
        assert.equal(groups.backup.children[0].textContent, 'before-1.json');

        await controller.preview();
        assert.equal(controller.writeTarget.disabled, false);
        assert.equal(controller.changesTarget.hidden, false);
        assert.deepEqual(controller.rowsTarget.children[0].children.map((td) => td.textContent), ['out6.mute', 'false', 'true']);

        controller.changed();
        assert.equal(controller.writeTarget.disabled, true);
        assert.equal(controller.changesTarget.hidden, true);
    } finally {
        delete globalThis.document;
        delete globalThis.window;
    }
});

test('a write asks with the count, sends the previewed state and names the backup', async () => {
    const { controller, calls } = writeCard({
        'dcx/files': FILES,
        'dcx/preview': { sha256: 'aa', changes: [{ path: 'out6.mute', now: 'false', write: 'true' }], links: [] },
        'dcx/write': { sha256: 'b67b82c578718956', sheet: {}, backup: 'before-2.json', changes: [{}] },
    });
    try {
        await controller.connect();
        await controller.preview();
        calls.length = 0;
        await controller.write();

        assert.match(calls[0], /Write 1 values .* muted for ca\. 5 s/);
        assert.deepEqual(calls[1], ['dcx/write', { values: ['out6.mute=on'], sha256: 'aa', time: '18:05' }]);
        assert.equal(calls[2], 'sheet');
        assert.equal(calls[3], 'event:logged');
        assert.match(controller.resultTarget.textContent, /before-2\.json/);
        assert.equal(controller.writeTarget.disabled, true);
    } finally {
        delete globalThis.document;
        delete globalThis.window;
    }
});

test('nothing is written without a yes, and an error shows its text', async () => {
    const { controller, calls } = writeCard({ 'dcx/files': FILES, 'dcx/preview': { sha256: 'aa', changes: [{ path: 'a', now: '1', write: '2' }], links: [] } }, false);
    try {
        await controller.connect();
        await controller.preview();
        await controller.write();
        assert.ok(!calls.some(([path]) => 'dcx/write' === path));

        controller.valuesTarget.value = '';
        await controller.preview();
        assert.match(controller.resultTarget.textContent, /first/);
        assert.equal(controller.previewTarget.disabled, false);
        assert.equal(controller.writeTarget.disabled, true);
    } finally {
        delete globalThis.document;
        delete globalThis.window;
    }
});
