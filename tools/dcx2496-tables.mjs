// Regenerates src/Dcx/Tables.php from the DuinoDCX and dcx-ui sources. It reads them as text, never executes them,
// and cross-checks the parameter locations of both.
//
// Usage: node tools/dcx2496-tables.mjs <DuinoDCX/DuinoDCX dir> <dcx-ui dir> > src/Dcx/Tables.php

import {readFileSync} from 'node:fs';

const [duinoDir, uiDir] = process.argv.slice(2);
const cpp = readFileSync(`${duinoDir}/Ultradrive.cpp`, 'utf8');
const commandsJs = readFileSync(`${uiDir}/src/dcx2496/commands.js`, 'utf8');
const constantsJs = readFileSync(`${uiDir}/src/dcx2496/constants.js`, 'utf8');

// --- Ultradrive.cpp location tables -------------------------------------------------------------------------

function cppTable(name) {
    const start = cpp.indexOf(`DataLocation Ultradrive::${name}`);
    const end = cpp.indexOf('};', start);
    const body = cpp.slice(start, end);
    const pattern = /\{\{\s*(-?\d+),\s*(-?\d+)\},\s*\{\s*(-?\d+),\s*(-?\d+),\s*(-?\d+)\},\s*\{\s*(-?\d+),\s*(-?\d+)\}\}/g;
    const entries = [];
    for (const match of body.matchAll(pattern)) {
        entries.push(match.slice(1).map(Number));
    }

    return entries;
}

const setup = cppTable('setupLocations');
const inputs = cppTable('inputLocations');
const outputs = cppTable('outputLocations');

if (setup.length !== 15 || inputs.length !== 4 * 62 || outputs.length !== 6 * 74) {
    throw new Error(`unexpected table sizes ${setup.length} ${inputs.length} ${outputs.length}`);
}

// (channel, param) => [lowPart, lowByte, midPart, midByte, midBit, highPart, highByte]
const cppLocations = new Map();
setup.forEach((entry, index) => cppLocations.set(`0:${index + (index <= 9 ? 2 : 10)}`, entry));
inputs.forEach((entry, i) => cppLocations.set(`${Math.floor(i / 62) + 1}:${(i % 62) + 2}`, entry));
outputs.forEach((entry, i) => cppLocations.set(`${Math.floor(i / 74) + 5}:${(i % 74) + 2}`, entry));

// --- dcx-ui command definitions -----------------------------------------------------------------------------

function jsBlock(source, name) {
    const start = source.indexOf(`const ${name} = [`);
    let depth = 0;
    for (let i = source.indexOf('[', start); i < source.length; i++) {
        if (source[i] === '[') depth++;
        if (source[i] === ']') depth--;
        if (depth === 0) return source.slice(start, i + 1);
    }
    throw new Error(`no block ${name}`);
}

// Splits a command array literal into its top-level objects.
function topObjects(block) {
    const objects = [];
    let depth = 0;
    let start = -1;
    for (let i = block.indexOf('[') + 1; i < block.length; i++) {
        if (block[i] === '{') {
            if (depth === 0) start = i;
            depth++;
        }
        if (block[i] === '}') {
            depth--;
            if (depth === 0) objects.push(block.slice(start, i + 1));
        }
    }

    return objects;
}

function syncLocations(object) {
    const pattern = /bits6:\s*\{\s*part:\s*(\d+),\s*index:\s*(\d+)\s*\}(?:,\s*bit7:\s*\{\s*part:\s*(\d+),\s*index:\s*(\d+),\s*bit:\s*(\d+)\s*\})?(?:,\s*bits8:\s*\{\s*part:\s*(\d+),\s*index:\s*(\d+)\s*\})?/g;

    return [...object.matchAll(pattern)].map((m) => [
        +m[1], +m[2],
        m[3] === undefined ? -1 : +m[3], m[4] === undefined ? -1 : +m[4], m[5] === undefined ? -1 : +m[5],
        m[6] === undefined ? -1 : +m[6], m[7] === undefined ? -1 : +m[7],
    ]);
}

function describe(object) {
    const field = (key) => (object.match(new RegExp(`\\n    ${key}: ([^\\n]+?),?\\n`)) || [])[1];

    return {
        name: JSON.parse(field('name').replace(/'/g, '"')),
        type: JSON.parse(field('type').replace(/'/g, '"')),
        values: field('values') ? field('values').replace('constants.', '') : null,
        min: field('min') === undefined ? null : Number(field('min')),
        max: field('max') === undefined ? null : Number(field('max')),
        step: field('step') === undefined ? null : Number(field('step')),
    };
}

const uiLocations = new Map();
const parameters = [];

topObjects(jsBlock(commandsJs, 'setupCommands')).forEach((object, index) => {
    const param = index + (index > 9 ? 10 : 2);
    parameters.push({group: 'setup', param, ...describe(object)});
    uiLocations.set(`0:${param}`, syncLocations(object)[0]);
});

topObjects(jsBlock(commandsJs, 'inputOutputCommands')).forEach((object, index) => {
    const param = index + 2;
    parameters.push({group: 'channel', param, ...describe(object)});
    syncLocations(object).forEach((location, channelIndex) => uiLocations.set(`${channelIndex + 1}:${param}`, location));
});

topObjects(jsBlock(commandsJs, 'eqCommands')).forEach((object, index) => {
    parameters.push({group: 'eq', param: index + 19, ...describe(object)});
    syncLocations(object).forEach((location, k) => {
        const channel = Math.floor(k / 9) + 1;
        const eq = (k % 9) + 1;
        uiLocations.set(`${channel}:${index + (eq - 1) * 5 + 19}`, location);
    });
});

topObjects(jsBlock(commandsJs, 'outputCommands')).forEach((object, index) => {
    const param = index + 64;
    parameters.push({group: 'output', param, ...describe(object)});
    syncLocations(object).forEach((location, outputIndex) => uiLocations.set(`${outputIndex + 5}:${param}`, location));
});

// --- cross-check ----------------------------------------------------------------------------------------------

const normalise = (entry) => entry.map((v) => (v < 0 ? -1 : v)).join(',');
let compared = 0;
const mismatches = [];
for (const [key, uiEntry] of uiLocations) {
    const cppEntry = cppLocations.get(key);
    if (!cppEntry) {
        mismatches.push(`${key}: only in dcx-ui`);
        continue;
    }
    compared++;
    if (normalise(cppEntry) !== normalise(uiEntry)) {
        mismatches.push(`${key}: cpp ${normalise(cppEntry)} ui ${normalise(uiEntry)}`);
    }
}
for (const key of cppLocations.keys()) {
    if (!uiLocations.has(key)) mismatches.push(`${key}: only in Ultradrive.cpp`);
}
process.stderr.write(`compared ${compared} locations, ${mismatches.length} mismatches\n`);
mismatches.slice(0, 40).forEach((line) => process.stderr.write(`  ${line}\n`));

// --- value lists ------------------------------------------------------------------------------------------------

function constantList(name) {
    const block = jsBlock(constantsJs, name);
    const items = block.slice(block.indexOf('[') + 1, -1).split(',').map((s) => s.trim()).filter((s) => s !== '');

    return items.map((s) => JSON.parse(s.replace(/'/g, '"')));
}

const listNames = [...new Set(parameters.map((p) => p.values).filter(Boolean))];
const lists = Object.fromEntries(listNames.map((name) => [name, constantList(name)]));

// --- PHP output -------------------------------------------------------------------------------------------------

const php = (value) => {
    if (value === null) return 'null';
    if (typeof value === 'string') return `'${value.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`;
    if (Array.isArray(value)) return `[${value.map(php).join(', ')}]`;

    return String(value);
};

const out = [];
out.push('<?php');
out.push('');
out.push('namespace App\\Dcx;');
out.push('');
out.push('/**');
out.push(' * Generated data of the DCX2496 protocol, do not edit by hand.');
out.push(' *');
out.push(' * LOCATIONS: DuinoDCX DuinoDCX/Ultradrive.cpp lines 310-1036 (setupLocations, inputLocations, outputLocations),');
out.push(' * commit 00b9d70d6192e993f31ec94ff0bc20e6e2265b2c, MIT, Copyright (c) 2018 Lasse Lukkari. Checked equal to the');
out.push(` * syncResponses of dcx-ui src/dcx2496/commands.js (${compared} locations, ${mismatches.length} mismatches).`);
out.push(' * PARAMETERS and LISTS: dcx-ui src/dcx2496/commands.js and constants.js, commit');
out.push(' * ea2e3bd6555278fcf5aed1cc719f22945be76c43, MIT. Parameter numbers as in dcx-ui src/dcx2496/parser.js.');
out.push(' */');
out.push('final class Tables');
out.push('{');
out.push('    /**');
out.push('     * "channel:param" => [low part, low byte, MSB part, MSB byte, MSB bit, high part, high byte], -1 = none.');
out.push('     * Channel 0 setup, 1..4 inputs A, B, C, Sum, 5..10 outputs 1..6.');
out.push('     *');
out.push('     * @var array<string, array{int, int, int, int, int, int, int}>');
out.push('     */');
out.push('    public const LOCATIONS = [');
for (const [key, entry] of cppLocations) {
    out.push(`        '${key}' => ${php(entry.map((v) => (v < 0 ? -1 : v)))},`);
}
out.push('    ];');
out.push('');
out.push('    /**');
out.push('     * Parameter number => definition. Group setup (channel 0), channel (inputs and outputs), eq (first of five per');
out.push('     * EQ, EQ n adds 5 (n - 1)), output (outputs only). A number is min + step * raw, an enum indexes its list.');
out.push('     *');
out.push('     * @var array<string, array{group: string, param: int, name: string, type: string, values: ?string, min: int|float|null, max: int|float|null, step: int|float|null}>');
out.push('     */');
out.push('    public const PARAMETERS = [');
for (const p of parameters) {
    const key = `${p.group}:${p.param}`;
    out.push(`        '${key}' => ['group' => ${php(p.group)}, 'param' => ${p.param}, 'name' => ${php(p.name)}, 'type' => ${php(p.type)}, 'values' => ${php(p.values)}, 'min' => ${php(p.min)}, 'max' => ${php(p.max)}, 'step' => ${php(p.step)}],`);
}
out.push('    ];');
out.push('');
out.push('    /**');
out.push('     * @var array<string, list<string>>');
out.push('     */');
out.push('    public const LISTS = [');
for (const [name, values] of Object.entries(lists)) {
    out.push(`        '${name}' => ${php(values.map(String))},`);
}
out.push('    ];');
out.push('}');

process.stdout.write(out.join('\n') + '\n');
