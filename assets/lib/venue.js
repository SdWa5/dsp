import { t } from './i18n.js';
// The Event page's comparison of the venue with a reference: the pairs, the request and the table.

/** Which mic of the hall stood at the spot of mic 1, 2 and 3 of the event (docs/event-runbook.md). */
export const HALL_PAIRS = '1:1, 2:3, 3:2';
export const SAME_PAIRS = '1:1, 2:2, 3:3';

/** "1:1, 2:3" as {1: 1, 2: 3}. */
export function pairs(text) {
    return Object.fromEntries(text.split(',').map((pair) => pair.split(':').map(Number)));
}

/** The first of the wanted names a list holds, else ''. */
export function preferred(names, wanted) {
    return wanted.find((name) => names.includes(name)) ?? '';
}

/** The newest session of a hall, else the event itself. sessions are newest first. */
export function referenceSession(sessions, event) {
    return sessions.find((name) => name !== event && name.includes('hall')) ?? event ?? '';
}

/** What compare and target send; a calibration only where one is chosen. */
export function venueBody(fields, cal) {
    const { set, ref_set, session, compare, compare_ref_set } = fields;
    const chosen = Object.entries(cal).filter(([, file]) => '' !== file);

    return { set, ref_set, session, compare, compare_ref_set, pairs: pairs(fields.pairs), ...(chosen.length > 0 ? { cal: Object.fromEntries(chosen) } : {}) };
}

function signed(db) {
    if (null === db) {
        return '–';
    }
    const text = Math.abs(db).toFixed(1);

    return '0.0' === text ? text : `${db < 0 ? '−' : '+'}${text}`;
}
const spot = ({ venue, reference, difference }) => `${signed(difference)} (${signed(venue)} / ${signed(reference)})`;

/** Head and rows of the table: a row per band from 40 Hz with the difference of every spot, then the sub ratio. */
export function venueTable({ bands, sub, pairs: partners }) {
    const inputs = Object.keys(partners);
    const differences = inputs.map((input) => sub[input].difference).filter((db) => null !== db);
    const mean = 0 === differences.length ? null : differences.reduce((sum, db) => sum + db, 0) / differences.length;

    return {
        head: [t("Band"), ...inputs.map((input) => (Number(input) === partners[input] ? `IN${input}` : `IN${input} / IN${partners[input]}`)), t("Mean")],
        rows: [
            ...bands.filter(({ hz }) => hz > 37).map(({ label, spots, mean: db }) => [label, ...inputs.map((input) => spot(spots[input])), signed(db)]),
            [t("Subs over 1 to 4 kHz"), ...inputs.map((input) => spot(sub[input])), signed(mean)],
        ],
    };
}
