import { Controller } from '@hotwired/stimulus';
import { api } from '../lib/device.js';
import { clock, spotsBody } from '../lib/event.js';
import { t } from '../lib/i18n.js';

/**
 * The log and the mic places of the open event. The rows come from "event:changed" of the event controller and from
 * the answer of every own call.
 */
export default class extends Controller {
    static targets = ['rows', 'step', 'note', 'temperature', 'spot', 'result', 'spotResult', 'button'];

    initialize() {
        this.shown = null;
        this.stored = {};
    }

    changed({ detail }) {
        this.show(detail);
    }

    show({ current, rows, spots }) {
        this.buttonTargets.forEach((button) => { button.disabled = null === current; });
        this.rowsTarget.replaceChildren(...rows.toReversed().map(({ time, step, note }) => {
            const tr = document.createElement('tr');
            for (const text of [time, step, note]) {
                const td = document.createElement('td');
                td.textContent = text;
                tr.append(td);
            }

            return tr;
        }));
        // A new log row must not undo what is being typed into the places
        const places = JSON.stringify([current, spots]);
        if (null !== spots && places !== this.shown) {
            this.fill(spots);
        }
        this.shown = places;
    }

    fill({ temperature_c, inputs }) {
        this.stored = inputs;
        this.temperatureTarget.value = temperature_c;
        for (const row of this.spotTargets) {
            const spot = inputs[row.dataset.input];
            for (const field of row.querySelectorAll('input')) {
                field.value = undefined === spot ? field.defaultValue : spot[field.name] ?? '';
            }
        }
    }

    async log(event) {
        event.preventDefault();
        await this.run(this.resultTarget, async () => {
            const data = await api('event/log', { time: clock(), step: this.stepTarget.value, note: this.noteTarget.value });
            this.noteTarget.value = '';

            return data;
        });
    }

    async save(event) {
        event.preventDefault();
        await this.run(this.spotResultTarget, () => {
            const rows = this.spotTargets.map((row) => ({
                input: row.dataset.input,
                ...Object.fromEntries([...row.querySelectorAll('input')].map((field) => [field.name, field.value])),
            }));

            return api('event/spots', spotsBody(this.temperatureTarget.value, rows, this.stored));
        });
    }

    async run(result, call) {
        this.buttonTargets.forEach((button) => { button.disabled = true; });
        result.textContent = '…';
        try {
            this.show(await call());
            result.textContent = t("Logged.");
        } catch (error) {
            result.textContent = error.message;
            this.buttonTargets.forEach((button) => { button.disabled = false; });
        }
    }
}
