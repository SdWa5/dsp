import { Controller } from '@hotwired/stimulus';
import { arrivalRows, arrivalText } from '../lib/arrivals.js';
import { api } from '../lib/device.js';

/**
 * The Event page's card "Arrivals": holds the arrivals of a take set against the taped distances of the open event.
 */
export default class extends Controller {
    static targets = ['set', 'rows', 'result', 'button'];

    /** Also after every logged step, since a take set logs itself. */
    async changed({ detail: { current } }) {
        this.buttonTarget.disabled = true;
        if (null === current) {
            this.setTarget.replaceChildren();
            return;
        }
        try {
            const { sets } = await api('event/venue', undefined, 'GET');
            const former = this.setTarget.value;
            this.setTarget.replaceChildren(...sets.map((name) => new Option(name, name)));
            this.setTarget.value = sets.includes(former) ? former : sets.find((name) => name.startsWith('top')) ?? sets[0] ?? '';
            this.buttonTarget.disabled = 0 === sets.length;
        } catch (error) {
            this.resultTarget.textContent = error.message;
        }
    }

    async compare(event) {
        event.preventDefault();
        this.buttonTarget.disabled = true;
        this.rowsTarget.replaceChildren();
        this.resultTarget.textContent = '…';
        try {
            const answer = await api('event/arrivals', { set: this.setTarget.value });
            this.rowsTarget.replaceChildren(...arrivalRows(answer).map((cells) => {
                const tr = document.createElement('tr');
                tr.append(...cells.map((text) => Object.assign(document.createElement('td'), { textContent: text })));

                return tr;
            }));
            this.resultTarget.textContent = arrivalText(answer).join('\n');
        } catch (error) {
            this.resultTarget.textContent = error.message;
        } finally {
            this.buttonTarget.disabled = false;
        }
    }
}
