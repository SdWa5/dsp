// What the DCX2496 page sends: a file by name or path=value pairs.
import { t } from './i18n.js';

/**
 * The body of a preview. source is the select's value: "preset:<name>", "backup:<name>" or "" for the pairs.
 */
export function writeBody(source, anyTarget, pairs) {
    const values = pairs.trim().split(/\s+/).filter((pair) => '' !== pair);
    if ('' !== source && values.length > 0) {
        throw new Error(t("Choose a file or enter values, not both."));
    }
    if (values.length > 0) {
        return { values };
    }
    if ('' === source) {
        throw new Error(t("Choose a file or enter values first."));
    }
    const [kind, ...name] = source.split(':');

    return { [kind]: name.join(':'), ...(anyTarget ? { any_target: true } : {}) };
}
