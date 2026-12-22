// The Event page's requests: the browser's time of day, the name of an event and the mic places.

const two = (number) => String(number).padStart(2, '0');

/** The time a log row carries, from the browser because the board's clock may be wrong at a venue. */
export function clock(date = new Date()) {
    return `${two(date.getHours())}:${two(date.getMinutes())}`;
}

/** The directory name of a new event: its day and the name in lower case, letters, digits and hyphens only. */
export function slug(name, date = new Date()) {
    const plain = name.toLowerCase()
        .replaceAll('ß', 'ss').replaceAll('ä', 'ae').replaceAll('ö', 'oe').replaceAll('ü', 'ue')
        .normalize('NFD').replace(/\p{M}/gu, '')
        .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');

    return '' === plain ? '' : `${date.getFullYear()}-${two(date.getMonth() + 1)}-${two(date.getDate())}-${plain}`;
}

/** A number field's value, null while it is empty. */
const number = (text) => ('' === text.trim() ? null : Number(text));

/**
 * The body that stores the mic places. rows are {input, mic, spot, distance_cm, height_cm} as the fields hold them;
 * inputs of the stored places without a row stay as they are.
 */
export function spotsBody(temperature, rows, stored = {}, date = new Date()) {
    const inputs = { ...stored };
    for (const { input, mic, spot, distance_cm, height_cm } of rows) {
        inputs[input] = { mic: mic.trim(), spot: spot.trim(), distance_cm: number(distance_cm), height_cm: number(height_cm) };
    }

    return { time: clock(date), temperature_c: number(temperature), inputs };
}
