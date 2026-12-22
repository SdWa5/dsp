import { Controller } from '@hotwired/stimulus';
import { writeBody } from '../lib/dcx.js';
import { api, history } from '../lib/device.js';
import { clock } from '../lib/event.js';
import { t } from '../lib/i18n.js';

/**
 * The Event page's card "Show base": one block per device ("matrix" for the 8x8, "dcx") with a file of the server,
 * Compare and Apply. Apply writes what the last comparison showed, so any change of the fields asks for a new one.
 */
export default class extends Controller {
    static targets = ['device', 'button'];

    connect() {
        this.compared = new Map();
        this.files();
    }

    /** Fills both selects and leaves the text of the last call alone. */
    async files() {
        await Promise.all([['matrix', 'presets', 'matrix'], ['dcx', 'dcx/files', 'presets']].map(async ([device, path, key]) => {
            const block = this.block(device);
            try {
                const data = await api(path, undefined, 'GET');
                this.fill(block, data[key], data.backups);
            } catch (error) {
                this.status(block).textContent = error.message;
            }
        }));
    }

    fill(block, presets, backups) {
        const select = block.querySelector('select');
        const chosen = select.value;
        for (const [kind, names] of [['preset', presets], ['backup', backups]]) {
            select.querySelector(`optgroup[data-kind="${kind}"]`).replaceChildren(...names.map((name) => new Option(name, `${kind}:${name}`)));
        }
        select.value = chosen;
    }

    /** The comparison belongs to another file now. */
    changed({ target }) {
        this.forget(target.closest('[data-device]'));
    }

    forget(block) {
        this.compared.delete(block.dataset.device);
        this.list(block, []);
        this.enable();
    }

    async compare({ params: { device } }) {
        const block = this.block(device);
        this.forget(block);
        await this.run(block, async () => {
            const body = writeBody(block.querySelector('select').value, block.querySelector('[type=checkbox]')?.checked ?? false, '');
            const { sha256, lines } = 'dcx' === device ? await this.compareDcx(body) : await this.compareMatrix(body);
            this.list(block, lines);
            if (0 === lines.length) {
                return t("The device already holds that state.");
            }
            this.compared.set(device, { ...body, ...(undefined === sha256 ? {} : { sha256 }) });

            return t("%count% settings differ.", { count: lines.length });
        });
    }

    async compareMatrix(body) {
        const { differences } = await api('presets/preview', body);

        return { lines: differences };
    }

    async compareDcx(body) {
        const { sha256, changes } = await api('dcx/preview', body);

        return { sha256, lines: changes.map(({ path, now, write }) => `${path}: ${now} → ${write}`) };
    }

    async apply({ params: { device } }) {
        const block = this.block(device);
        const body = this.compared.get(device);
        if (undefined === body || !window.confirm(t("Write %file%? All outputs of the device are muted while it writes.", { file: body.preset ?? body.backup }))) {
            return;
        }
        this.forget(block);
        await this.run(block, async () => {
            const timed = { ...body, time: clock() };
            let answer;
            if ('dcx' === device) {
                answer = await api('dcx/write', timed);
            } else {
                await history.run('Apply preset file', async () => { answer = await api('presets/apply', timed); });
            }
            window.dispatchEvent(new CustomEvent('event:logged'));
            const left = answer.differences ?? [];
            this.list(block, left);
            const text = left.length > 0
                ? t("The device did not take everything, outputs may stay muted. Still different:")
                : t("Written and read back. The state before is the backup %backup%.", { backup: answer.backup });

            return undefined === answer.log_error ? text : `${text} ${t("The event log failed: %error%", { error: answer.log_error })}`;
        });
        // Also a failed write leaves a backup behind, the way back
        await this.files();
    }

    /** Runs one call with every button off and shows the text it returns, or its error. */
    async run(block, call) {
        this.busy = true;
        this.enable();
        this.status(block).textContent = '…';
        try {
            this.status(block).textContent = await call();
        } catch (error) {
            this.status(block).textContent = error.message;
        } finally {
            this.busy = false;
            this.enable();
        }
    }

    enable() {
        for (const button of this.buttonTargets) {
            const { showbaseActionParam: needsComparison, showbaseDeviceParam: device } = button.dataset;
            button.disabled = this.busy || ('apply' === needsComparison && !this.compared.has(device));
        }
    }

    list(block, lines) {
        block.querySelector('ul').replaceChildren(...lines.map((line) => {
            const item = document.createElement('li');
            item.textContent = line;

            return item;
        }));
    }

    block(device) {
        return this.deviceTargets.find((block) => block.dataset.device === device);
    }

    status(block) {
        return block.querySelector('[role=status]');
    }
}
