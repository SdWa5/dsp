/**
 * One select per mic input with the calibration files to choose from. A choice stays when the inputs change and is
 * dropped when its file or input is gone.
 *
 * @param {Element}  target  holds the selects
 * @param {number[]} inputs  mic inputs
 * @param {Array<[string, string]>} files value and name of every file
 * @param {(input: number) => string} label
 */
export function calibrationFields(target, inputs, files, label) {
    const chosen = chosenCalibrations(target);
    target.replaceChildren(...inputs.filter(Number.isInteger).map((input) => {
        const field = document.createElement('label');
        const select = document.createElement('select');
        select.dataset.input = input;
        select.append(new Option('–', ''), ...files.map(([value, name]) => new Option(name, value)));
        select.value = files.some(([value]) => value === chosen[input]) ? chosen[input] : '';
        field.append(label(input), ' ', select);

        return field;
    }));
}

/** The chosen file by input, '' for none. */
export function chosenCalibrations(target) {
    return Object.fromEntries([...target.querySelectorAll('select')].map((select) => [select.dataset.input, select.value]));
}
