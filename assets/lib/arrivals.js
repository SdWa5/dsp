import { t } from './i18n.js';
// The Event page's comparison of the arrivals with the taped distances.

const ms = (value, sign = false) => {
    if (null === value) {
        return '–';
    }

    return `${value < 0 ? '−' : sign ? '+' : ''}${Math.abs(value).toFixed(2)} ms`;
};

/** Rows of the table: input, distance, taped time, arrival, error and verdict. */
export function arrivalRows({ mics }) {
    return Object.entries(mics).map(([input, mic]) => [
        `IN${input}`,
        `${mic.distance_cm} cm`,
        ms(mic.taped_ms),
        ms(mic.measured_ms),
        ms(mic.error_ms, true),
        mic.unclear ? t("unclear") : mic.ok ? '✓' : '✗',
    ]);
}

/** What the table means for the setup, one line each. */
export function arrivalText({ mics, offset_ms: offset, ok }) {
    const all = Object.values(mics);

    return [
        ...(ok ? [t("Every mic stands where its distance says.")] : []),
        ...(all.some((mic) => !mic.ok && !mic.unclear) ? [t("A mic stands elsewhere, or two cables are swapped.")] : []),
        ...(all.some((mic) => mic.unclear) ? [t("The arrival at a mic is unclear. Take a set of one top alone.")] : []),
        ...(null === offset ? [] : [t("Delay of the DSP and the interface: %ms%.", { ms: ms(offset) })]),
    ];
}
