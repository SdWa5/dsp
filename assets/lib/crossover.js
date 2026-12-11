/**
 * Crossover pairs between outputs: the LowPass of the "low" output and the HighPass of the "high" output share
 * their frequency, and with "slope" also their slope (filter type and order), so both sides of a crossover stay
 * matched. Not a link group: every other setting stays each output's own. Pairs are 0-based output indices,
 * kept per browser (pref "crossover-pairs").
 */

/** The partner filter of output `index`'s `kind` filter: {index, kind, slope}, or null. */
export function partnerOf(pairs, index, kind) {
    for (const pair of pairs ?? []) {
        if ('lpf' === kind && pair.low === index) {
            return { index: pair.high, kind: 'hpf', slope: Boolean(pair.slope) };
        }
        if ('hpf' === kind && pair.high === index) {
            return { index: pair.low, kind: 'lpf', slope: Boolean(pair.slope) };
        }
    }
    return null;
}

/**
 * The pairs with output `index`'s `kind` filter paired to output `partner` (null: unpaired). One filter has one
 * partner, so a pair that held either filter before is dropped.
 */
export function setPartner(pairs, index, kind, partner, slope = false) {
    const pair = 'lpf' === kind ? { low: index, high: partner } : { low: partner, high: index };
    const rest = (pairs ?? []).filter((p) => p.low !== pair.low && p.high !== pair.high);
    if (null === partner || partner === index) {
        const own = 'lpf' === kind ? (p) => p.low === index : (p) => p.high === index;
        return (pairs ?? []).filter((p) => !own(p));
    }
    return [...rest, { ...pair, slope: Boolean(slope) }];
}

/**
 * What a change of `filter` ({freq, slope}) on the `kind` filter of the outputs `indices` (the edited output and
 * its link group) sets on their partners: [{index, kind, freq, slope?}]. A partner inside `indices` is left out,
 * since the link group writes it already, and each partner comes once.
 */
export function crossoverChanges(pairs, indices, kind, filter) {
    const changes = new Map();
    for (const index of indices) {
        const partner = partnerOf(pairs, index, kind);
        if (!partner || indices.includes(partner.index) || changes.has(partner.index)) {
            continue;
        }
        changes.set(partner.index, { index: partner.index, kind: partner.kind, freq: filter.freq, ...(partner.slope ? { slope: filter.slope } : {}) });
    }
    return [...changes.values()];
}
