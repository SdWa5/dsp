import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';
import { writeBody } from '../lib/dcx.js';
import { clock } from '../lib/event.js';
import { t } from '../lib/i18n.js';

/**
 * The DCX2496 page: reads the device once per click through GET /api/dcx and shows its setup, inputs and outputs.
 * The Write card previews a file or single values, writes what the preview showed and saves the state as a preset; any
 * change of its fields asks for a new preview. The server formats every value (App\Dcx\DcxSheet, "sheet" of the answer); a cell is a string or a fold
 * {summary, table, rows} that opens into a table cloned from the fold <template> of that name.
 */
export default class extends Controller {
    static targets = ['read', 'status', 'group', 'setup', 'inputs', 'outputs', 'fold',
        'source', 'anyTarget', 'values', 'preview', 'write', 'changes', 'rows', 'result', 'name', 'save'];

    async connect() {
        this.previewed = null;
        await this.files();
    }

    async files() {
        try {
            const { presets, backups } = await api('dcx/files', undefined, 'GET');
            const chosen = this.sourceTarget.value;
            for (const [kind, names] of [['preset', presets], ['backup', backups]]) {
                const group = this.sourceTarget.querySelector(`optgroup[data-kind="${kind}"]`);
                group.replaceChildren(...names.map((name) => {
                    const option = document.createElement('option');
                    option.value = `${kind}:${name}`;
                    option.textContent = name;

                    return option;
                }));
            }
            this.sourceTarget.value = chosen;
        } catch (error) {
            this.resultTarget.textContent = error.message;
        }
    }

    /** The shown preview belongs to other fields now. */
    changed() {
        this.previewed = null;
        this.writeTarget.disabled = true;
        this.changesTarget.hidden = true;
    }

    async preview() {
        this.changed();
        await this.run(async () => {
            const body = writeBody(this.sourceTarget.value, this.anyTargetTarget.checked, this.valuesTarget.value);
            const { sha256, changes, links } = await api('dcx/preview', body);
            this.rowsTarget.replaceChildren(...changes.map(({ path, now, write }) => this.row([path, now, write])));
            this.changesTarget.hidden = 0 === changes.length;
            if (0 === changes.length) {
                return t("The DCX2496 already holds that state.");
            }
            this.previewed = { body: { ...body, sha256 }, count: changes.length };

            return links.length > 0 ? t("On: %links%. Linked ways get the same value.", { links: links.join(', ') }) : '';
        });
    }

    async write() {
        const previewed = this.previewed;
        if (null === previewed || !window.confirm(t("Write %count% values to the DCX2496? Every playing output is muted for ca. 5 s.", { count: previewed.count }))) {
            return;
        }
        this.changed();
        await this.run(async () => {
            const { sha256, sheet, backup, changes, log_error: logError } = await api('dcx/write', { ...previewed.body, time: clock() });
            this.show(sheet);
            this.statusTarget.textContent = `sha256 ${sha256.slice(0, 12)}`;

            window.dispatchEvent(new CustomEvent('event:logged'));
            const written = t("Wrote %count% values. The state before is the backup %backup%.", { count: changes.length, backup });

            return undefined === logError ? written : `${written} ${t("The event log failed: %error%", { error: logError })}`;
        });
        // Also a failed write leaves a backup behind, the way back
        await this.files();
    }

    async save() {
        await this.run(async () => {
            const { name, sha256 } = await api('dcx/save', { name: this.nameTarget.value.trim() });

            return t("Saved as %name%, sha256 %sha256%.", { name, sha256: sha256.slice(0, 12) });
        });
        await this.files();
    }

    /** Runs one call with the buttons off and shows the text it returns, or its error. */
    async run(call) {
        const buttons = [this.previewTarget, this.saveTarget, this.readTarget];
        buttons.forEach((button) => { button.disabled = true; });
        this.writeTarget.disabled = true;
        this.resultTarget.textContent = '…';
        try {
            this.resultTarget.textContent = await call();
        } catch (error) {
            this.resultTarget.textContent = error.message;
        } finally {
            buttons.forEach((button) => { button.disabled = false; });
            this.writeTarget.disabled = null === this.previewed;
        }
    }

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
