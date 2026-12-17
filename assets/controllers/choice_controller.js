import BoundController from '../lib/bound_controller.js';

/** A <select> or a group of radio buttons for an integer. */
export default class extends BoundController {
    change(event) {
        this.commit(Number(event.target.value));
    }

    /** The label of the option, else the value as it is. */
    valueText(value) {
        const option = this.element.querySelector(`option[value="${value}"], input[type=radio][value="${value}"]`);
        return (option?.matches('input') ? option.closest('label') : option)?.textContent.trim() || super.valueText(value);
    }

    render(value) {
        const select = this.element.matches('select') ? this.element : null;
        if (select) {
            select.value = null === value ? '' : String(value);
            return;
        }
        for (const radio of this.element.querySelectorAll('input[type=radio]')) {
            radio.checked = null !== value && Number(radio.value) === value;
        }
    }
}
