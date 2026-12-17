import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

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
    const Controller = new Function('Controller', 'api', body)(class {}, async (path, data, method) => {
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
