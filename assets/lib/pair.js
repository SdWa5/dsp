/** The preset files of an event for download, each pair with the 8x8 first. A half pair shows the half there is. */
export function pairFiles({ matrix, dcx }, event) {
    const own = (name) => name === event || name.startsWith(`${event}-`);
    const names = [...new Set([...matrix, ...dcx])].filter(own).sort();

    return names.flatMap((name) => [
        ...(matrix.includes(name) ? [`${name}.bin`] : []),
        ...(dcx.includes(name) ? [`${name}.dcx.json`] : []),
    ]);
}
