#!/usr/bin/env python3
"""Pink-noise band levels of a take set per mic, relative to each mic's mean over a reference range.

In a reverberant venue the transfer functions of tools/hall/ lose coherence (Krampustek 2026-12-19: gamma^2 0.6 to
0.8 for subs and tops alike, against 0.9 in the hall), while the band levels of the same takes repeat within ca. 1 dB.
This compares the band levels instead: per band the power mean over the takes of a set, with the mic calibration
subtracted where a take did not apply it (as `measure --cal` does), relative to the mic's mean level over the
reference range. A second set, such as the hall's, prints beside it with the difference, paired by spot.

Usage:
  python3 -I tools/event/band_levels.py <take dir> <set> [options]

Options:
  --compare=<take dir>:<set>     second set, printed beside the first, and the difference first minus second
  --pair=1:1,2:3,3:2             input of the second set at the spot of each input of the first (default: the same)
  --cal=<input>:<file>           mic-match file of that input, for takes recorded without --cal; once per input
  --skip=<take>[,<take>]         takes left out, e.g. flexy-before-r2
  --from=20 --to=20000           printed band range in Hz
  --ref-from=1000 --ref-to=4000  reference range in Hz
  --ref-set=<set>                take the reference of each mic from this set in the first take dir, such as the tops
                                 set for a sub set that has no level in the reference range
  --compare-ref-set=<set>        the same for the second take dir
  --absolute                     dBFS, without the reference
"""

import glob
import json
import math
import os
import re
import statistics
import sys


def parse_options(arguments):
    """Return the take dir, the set name and the options; exit with the usage on a mistake."""
    positional = []
    options = {
        'cal': {},
        'skip': set(),
        'pair': {},
        'compare': None,
        'from': 20.0,
        'to': 20000.0,
        'ref_from': 1000.0,
        'ref_to': 4000.0,
        'ref_set': None,
        'compare_ref_set': None,
        'absolute': False,
    }
    for argument in arguments:
        if not argument.startswith('--'):
            positional.append(argument)
            continue
        name, _, value = argument[2:].partition('=')
        if name == 'cal':
            channel, _, path = value.partition(':')
            options['cal'][channel] = path
        elif name == 'skip':
            options['skip'].update(part for part in value.split(',') if part)
        elif name == 'pair':
            for mapping in value.split(','):
                first, _, second = mapping.partition(':')
                options['pair'][first] = second
        elif name == 'compare':
            directory, _, set_name = value.rpartition(':')
            options['compare'] = (directory, set_name)
        elif name in ('from', 'to', 'ref-from', 'ref-to'):
            options[name.replace('-', '_')] = float(value)
        elif name in ('ref-set', 'compare-ref-set'):
            options[name.replace('-', '_')] = value
        elif name == 'absolute':
            options['absolute'] = True
        else:
            sys.exit(f'unknown option --{name}\n{__doc__}')
    if len(positional) != 2:
        sys.exit(__doc__)

    return positional[0], positional[1], options


def in_range(hz, low, high):
    """Whether a band lies in low..high Hz; takes store exact centres (39.8 for 40 Hz, 158.5 for 160 Hz), so the
    limits get 1/12 octave of room and nominal limits keep their own band."""
    return low / 1.06 <= hz <= high * 1.06


def take_files(directory, set_name, skip):
    """The JSON files <set>-r<N>.json in take order, without the skipped takes."""
    pattern = re.compile(re.escape(set_name) + r'-r(\d+)\.json$')
    found = []
    for path in glob.glob(os.path.join(glob.escape(directory), glob.escape(set_name) + '-r*.json')):
        name = os.path.basename(path)
        match = pattern.fullmatch(name)
        if match and name[:-len('.json')] not in skip:
            found.append((int(match.group(1)), path))
    if not found:
        sys.exit(f'no takes {set_name}-r<N>.json in {directory}')

    return [path for _, path in sorted(found)]


def read_calibration(path):
    """The points of a mic-match file as (log10 Hz, dB), sorted; lines starting with * or # are comments."""
    points = []
    with open(path, encoding='utf-8') as handle:
        for line in handle:
            line = line.strip()
            if not line or line.startswith(('*', '#')):
                continue
            hz, db = line.split()[:2]
            points.append((math.log10(float(hz)), float(db)))
    if not points:
        sys.exit(f'no points in {path}')

    return sorted(points)


def interpolate(points, hz):
    """The calibration at hz, linear over log frequency, held flat beyond the first and last point."""
    position = math.log10(hz)
    if position <= points[0][0]:
        return points[0][1]
    if position >= points[-1][0]:
        return points[-1][1]
    for (low_x, low_y), (high_x, high_y) in zip(points, points[1:]):
        if low_x <= position <= high_x:
            return low_y + (high_y - low_y) * (position - low_x) / (high_x - low_x)

    return points[-1][1]


def set_levels(directory, set_name, options):
    """The take names, and per input {hz: (label, power-mean dB, spread dB, takes, values)} over the takes of the set:
    spread is max - min, values the dB of each take in take order."""
    paths = take_files(directory, set_name, options['skip'])
    takes = []
    for path in paths:
        with open(path, encoding='utf-8') as handle:
            takes.append(json.load(handle))
    calibrations = {channel: read_calibration(path) for channel, path in options['cal'].items()}
    reference = str(takes[0].get('reference_input'))

    result = {}
    for channel in takes[0]['channels']:
        if channel == reference:
            continue
        values_by_band = {}
        for take in takes:
            entry = take['channels'][channel]
            correction = calibrations.get(channel) if entry.get('calibration') is None else None
            for band in entry['bands']:
                if band.get('db') is None:
                    continue
                level = band['db'] - (interpolate(correction, band['hz']) if correction else 0.0)
                values_by_band.setdefault(band['hz'], (band['label'], []))[1].append(level)
        result[channel] = {
            hz: (
                label,
                10 * math.log10(sum(10 ** (value / 10) for value in values) / len(values)),
                max(values) - min(values),
                len(values),
                tuple(values),
            )
            for hz, (label, values) in values_by_band.items()
        }

    return [os.path.basename(path)[:-len('.json')] for path in paths], result


def deviation(values):
    """Sample standard deviation (n - 1) of the takes' values, 0.0 for one take."""
    return statistics.stdev(values) if len(values) > 1 else 0.0


def normalise(levels, options, reference_levels=None):
    """Subtract each input's mean over the reference range, taken from reference_levels when given (--ref-set),
    unless --absolute."""
    if options['absolute']:
        return levels
    normalised = {}
    for channel, bands in levels.items():
        source = (reference_levels or levels).get(channel, {})
        reference_bands = [level for hz, (_, level, *_) in source.items() if in_range(hz, options['ref_from'], options['ref_to'])]
        if not reference_bands:
            sys.exit(f'input {channel}: no band in the reference range')
        offset = sum(reference_bands) / len(reference_bands)
        normalised[channel] = {hz: (label, level - offset, *rest) for hz, (label, level, *rest) in bands.items()}

    return normalised


def reference_levels(directory, set_name, options):
    """The band levels of the --ref-set, or None without one."""
    if set_name is None:
        return None

    return set_levels(directory, set_name, options)[1]


def main():
    directory, set_name, options = parse_options(sys.argv[1:])
    names, levels = set_levels(directory, set_name, options)
    levels = normalise(levels, options, reference_levels(directory, options['ref_set'], options))
    channels = sorted(levels, key=int)

    compared = None
    if options['compare']:
        compare_dir, compare_set = options['compare']
        compare_names, compare_levels = set_levels(compare_dir, compare_set, options)
        compared = normalise(compare_levels, options, reference_levels(compare_dir, options['compare_ref_set'], options))
        pairs = {channel: options['pair'].get(channel, channel) for channel in channels}

    scale = 'dBFS' if options['absolute'] else f"dB relative to each mic's mean over {options['ref_from']:g} to {options['ref_to']:g} Hz"
    if options['ref_set'] or options['compare_ref_set']:
        scale += f" of {options['ref_set'] or set_name} / {options['compare_ref_set'] or 'the second set'}"
    print(f'{set_name} ({", ".join(names)}) in {directory}, {scale}; (spread over the takes)')
    header = 'band     ' + ''.join(f'  IN{channel:<11}' for channel in channels)
    if compared is not None:
        print(f'second: {compare_set} ({", ".join(compare_names)}) in {compare_dir}, paired '
              + ', '.join(f'IN{channel} with IN{pairs[channel]}' for channel in channels))
        header += '  |' + ''.join(f'  2nd IN{pairs[channel]:<4}' for channel in channels)
        header += '  |' + ''.join(f'  diff IN{channel:<2}' for channel in channels) + '  mean diff'
    print(header)

    for hz in sorted(levels[channels[0]]):
        if not in_range(hz, options['from'], options['to']):
            continue
        label = levels[channels[0]][hz][0]
        row = f'{label:<9}'
        for channel in channels:
            _, level, spread, *_ = levels[channel].get(hz, ('', float('nan'), float('nan')))
            row += f'  {level:+6.1f} ({spread:3.1f})'
        if compared is not None:
            differences = []
            second_row = ''
            for channel in channels:
                second = compared.get(pairs[channel], {}).get(hz)
                second_level = second[1] if second else float('nan')
                second_row += f'  {second_level:+10.1f}'
                differences.append(levels[channel].get(hz, ('', float('nan')))[1] - second_level)
            row += '  |' + second_row + '  |' + ''.join(f'  {difference:+8.1f}' for difference in differences)
            valid = [difference for difference in differences if not math.isnan(difference)]
            row += f'  {sum(valid) / len(valid):+8.1f}' if valid else '       nan'
        print(row)


if __name__ == '__main__':
    main()
