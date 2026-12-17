import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';

/**
 * The DCX2496 page: reads the device once per click through GET /api/dcx and shows its setup, inputs and outputs.
 * Read only. The server formats every value (App\Dcx\DcxSheet, "sheet" of the answer); a cell is a string or a fold
 * {summary, table, rows} that opens into a table cloned from the fold <template> of that name.
 */
export default class extends Controller {
    static targets = ['read', 'status', 'group', 'setup', 'inputs', 'outputs', 'fold'];

    async read() {
        this.readTarget.disabled = true;
        this.statusTarget.textContent = '…';
        try {
            const { port, sha256, sheet } = await api('dcx', undefined, 'GET');
            this.show(sheet);
            this.statusTarget.textContent = `${port} · sha256 ${sha256.slice(0, 12)}`;
        } catch (error) {
            this.statusTarget.textContent = error.message;
        } finally {
            this.readTarget.disabled = false;
        }
    }

    show(sheet) {
        for (const cell of this.setupTarget.querySelectorAll('[data-key]')) {
            cell.textContent = sheet.setup[cell.dataset.key] ?? '';
        }
        this.inputsTarget.replaceChildren(...sheet.inputs.map((cells) => this.row(Object.values(cells))));
        this.outputsTarget.replaceChildren(...sheet.outputs.map((cells) => this.row(Object.values(cells))));
        for (const group of this.groupTargets) {
            group.hidden = false;
        }
    }

    row(cells) {
        const tr = document.createElement('tr');
        for (const cell of cells) {
            const td = document.createElement('td');
            td.append('string' === typeof cell ? cell : this.fold(cell));
            tr.append(td);
        }

        return tr;
    }

    /**
     * A fold without rows, such as an EQ with no band in use, is its summary alone.
     */
    fold({ summary, table, rows }) {
        const template = this.foldTargets.find((candidate) => candidate.dataset.table === table);
        if (0 === rows.length || undefined === template) {
            return summary;
        }
        const details = document.createElement('details');
        const head = document.createElement('summary');
        head.textContent = summary;
        const content = template.content.cloneNode(true);
        content.querySelector('tbody').replaceChildren(...rows.map((cells) => this.row(cells)));
        details.append(head, content);

        return details;
    }
}
