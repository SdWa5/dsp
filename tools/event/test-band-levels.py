"""Run the band-level self-check with python3 -I tools/event/test-band-levels.py."""

import json
import math
import subprocess
import sys
import tempfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
import band_levels  # noqa: E402

SCRIPT = Path(__file__).parent / 'band_levels.py'
#: Band centres as the takes store them: exact values, such as 794.3 for the 800 Hz band
BANDS = {100.0: '100Hz', 794.3: '800Hz', 1000.0: '1kHz', 1995.3: '2kHz', 3981.1: '4kHz', 5011.9: '5kHz'}
#: A mic-match file as mic-match writes it, with both comment styles and an extra column
CALIBRATION = '* match of IN2\n# hz db\n\n100 2.0\n1000 -1.0 0.3\n'


def check(condition, message):
    if not condition:
        raise SystemExit(f'FAIL: {message}')


def close(value, expected, tolerance=1e-6):
    return abs(value - expected) <= tolerance


def exit_message(function, *arguments):
    """The message band_levels exits with, or None when the call returns."""
    try:
        function(*arguments)
    except SystemExit as stop:
        return str(stop.code)

    return None


def default_options(**changes):
    """The options of a plain command line, with changes."""
    _, _, options = band_levels.parse_options(['take-dir', 'set'])
    options.update(changes)

    return options


def write_take(directory, name, channels, calibration=None):
    """A take JSON as measure writes it. channels maps an input to {hz: dB or None}; IN6 is the reference input.
    IN2 names the calibration file when the take applied one."""
    stored = {
        channel: {
            'bands': [{'hz': hz, 'label': BANDS[hz], 'db': db} for hz, db in levels.items()],
            'calibration': calibration if channel == '2' else None,
        }
        for channel, levels in channels.items()
    }
    stored['6'] = {'bands': [{'hz': hz, 'label': label, 'db': 0.0} for hz, label in BANDS.items()], 'calibration': None}
    Path(directory, f'{name}.json').write_text(json.dumps({'reference_input': 6, 'channels': stored}), encoding='utf-8')


def flat(db, changes=None):
    """Every band at db, with the bands in changes ({hz: dB or None}) changed."""
    levels = dict.fromkeys(BANDS, db)
    levels.update(changes or {})

    return levels


def check_options():
    _, _, options = band_levels.parse_options([
        'venue', 'stack-ear',
        '--cal=2:in2.txt', '--cal=3:in3.txt',
        '--skip=flexy-before-r2,,flexy-before-r3',
        '--pair=1:1,2:3,3:2',
        '--compare=/media/a:b/hall:stack-final',
        '--from=40', '--to=125', '--ref-from=500', '--ref-to=2000',
        '--ref-set=tops-before', '--compare-ref-set=tops-final',
        '--absolute',
    ])
    check(options['cal'] == {'2': 'in2.txt', '3': 'in3.txt'}, f"cal {options['cal']}")
    check(options['skip'] == {'flexy-before-r2', 'flexy-before-r3'}, f"skip {options['skip']}")
    check(options['pair'] == {'1': '1', '2': '3', '3': '2'}, f"pair {options['pair']}")
    check(options['compare'] == ('/media/a:b/hall', 'stack-final'), f"compare {options['compare']}")
    check((options['from'], options['to'], options['ref_from'], options['ref_to']) == (40.0, 125.0, 500.0, 2000.0), 'ranges')
    check((options['ref_set'], options['compare_ref_set']) == ('tops-before', 'tops-final'), 'reference sets')
    check(options['absolute'], 'absolute')
    check(default_options()['ref_from'] == 1000.0 and default_options()['ref_to'] == 4000.0, 'default reference range')

    unknown = exit_message(band_levels.parse_options, ['venue', 'set', '--bogus=1'])
    check(unknown is not None and unknown.startswith('unknown option --bogus'), f'unknown option: {unknown}')
    check(exit_message(band_levels.parse_options, ['venue']) is not None, 'one positional argument accepted')
    print('parse_options: every option, a directory with a colon in --compare, exit on an unknown option or one argument')


def check_take_files(directory):
    for name in ('noise-r1', 'noise-r2', 'noise-r10', 'noise-rx', 'noise-extra-r1', 'a[b]-r1'):
        write_take(directory, name, {'1': flat(-10)})
    globbed = Path(directory, 'takes[1]')
    globbed.mkdir()
    write_take(globbed, 'noise-r1', {'1': flat(-10)})

    def names(paths):
        return [Path(path).name for path in paths]

    found = names(band_levels.take_files(directory, 'noise', set()))
    check(found == ['noise-r1.json', 'noise-r2.json', 'noise-r10.json'], f'take order {found}')
    skipped = names(band_levels.take_files(directory, 'noise', {'noise-r2'}))
    check(skipped == ['noise-r1.json', 'noise-r10.json'], f'skip {skipped}')
    check(names(band_levels.take_files(directory, 'a[b]', set())) == ['a[b]-r1.json'], 'set name with [ ]')
    check(names(band_levels.take_files(str(globbed), 'noise', set())) == ['noise-r1.json'], 'take dir with [ ]')
    missing = exit_message(band_levels.take_files, directory, 'nothing', set())
    check(missing is not None and missing.startswith('no takes nothing-r<N>.json'), f'no takes: {missing}')
    print('take_files: numeric take order, --skip, glob characters in set and dir, exit without takes')


def check_calibration(directory):
    path = Path(directory, 'match.txt')
    path.write_text(CALIBRATION, encoding='utf-8')
    points = band_levels.read_calibration(path)
    check(points == [(2.0, 2.0), (3.0, -1.0)], f'points {points}')
    check(band_levels.interpolate(points, 50) == 2.0, 'held flat below the first point')
    check(band_levels.interpolate(points, 2000) == -1.0, 'held flat above the last point')
    check(close(band_levels.interpolate(points, 10 ** 2.5), 0.5), 'linear over log frequency')

    empty = Path(directory, 'empty.txt')
    empty.write_text('* nothing\n', encoding='utf-8')
    message = exit_message(band_levels.read_calibration, empty)
    check(message is not None and message.startswith('no points in'), f'empty file: {message}')
    print('read_calibration and interpolate: comments skipped, linear over log frequency, flat beyond the ends')


def check_set_levels(directory):
    Path(directory, 'match.txt').write_text(CALIBRATION, encoding='utf-8')
    write_take(directory, 'mix-r1', {'1': flat(-10), '2': flat(-16, {100.0: -14})})
    write_take(directory, 'mix-r2', {'1': flat(-10, {1000.0: -20, 5011.9: None}), '2': flat(-16, {100.0: -14})})
    write_take(directory, 'applied-r1', {'1': flat(-10), '2': flat(-14)}, calibration='files/calibration/match-r1-in2.txt')
    options = default_options(cal={'2': str(Path(directory, 'match.txt'))})

    names, levels = band_levels.set_levels(directory, 'mix', options)
    check(names == ['mix-r1', 'mix-r2'], f'names {names}')
    check(sorted(levels) == ['1', '2'], f'inputs {sorted(levels)}: the reference input is left out')
    label, level, spread, count, values = levels['1'][1000.0]
    check(label == '1kHz' and close(level, 10 * math.log10((0.1 + 0.01) / 2)), f'power mean {level}')
    check(close(spread, 10.0) and count == 2, f'spread {spread}, count {count}')
    check(values == (-10.0, -20.0), f'values in take order: {values}')
    _, level, spread, count, values = levels['1'][5011.9]
    check(close(level, -10.0) and spread == 0.0 and count == 1, f'a band without dB is left out: {level}, {count}')
    check(values == (-10.0,), f'the value of the one take with the band: {values}')
    check(close(band_levels.deviation((-12.0, -10.0, -5.0)), math.sqrt(13)), 'sample standard deviation, n - 1')
    check(band_levels.deviation((-10.0,)) == 0.0, 'no deviation from one take')
    check(close(levels['2'][100.0][1], -16.0), f'calibration subtracted at 100 Hz: {levels["2"][100.0]}')
    check(close(levels['2'][1995.3][1], -15.0), f'calibration held flat above 1 kHz: {levels["2"][1995.3]}')

    _, applied = band_levels.set_levels(directory, 'applied', options)
    check(close(applied['2'][100.0][1], -14.0), 'no second calibration on a take that applied one')
    print('set_levels: power mean, spread, count, values and deviation over the takes, the calibration only where a take had none')
    return levels


def check_normalise(levels):
    options = default_options()
    normalised = band_levels.normalise(levels, options)
    reference = (levels['1'][1000.0][1] + levels['1'][1995.3][1] + levels['1'][3981.1][1]) / 3
    check(close(normalised['1'][100.0][1], -10.0 - reference), 'offset from 1, 2 and 4 kHz')
    check(close(normalised['2'][3981.1][1], 0.0), 'flat input at 0 dB')
    check(normalised['1'][1000.0][2:] == levels['1'][1000.0][2:], 'spread, count and values stay')
    check(band_levels.in_range(3981.1, 1000, 4000) and not band_levels.in_range(5011.9, 1000, 4000), '4 kHz in, 5 kHz out')
    check(band_levels.in_range(39.8, 40, 125) and not band_levels.in_range(158.5, 40, 125), 'nominal limits keep their band')
    check(not band_levels.in_range(794.3, 1000, 4000), '800 Hz out')

    tops = {channel: {hz: (label, level + 6, *rest) for hz, (label, level, *rest) in bands.items()}
            for channel, bands in levels.items()}
    from_tops = band_levels.normalise(levels, options, tops)
    check(close(from_tops['1'][100.0][1], -10.0 - reference - 6), 'offset from the --ref-set levels')
    check(band_levels.normalise(levels, default_options(absolute=True)) is levels, '--absolute leaves the levels')

    narrow = default_options(ref_from=200.0, ref_to=300.0)
    message = exit_message(band_levels.normalise, levels, narrow)
    check(message == 'input 1: no band in the reference range', f'empty reference range: {message}')
    print('normalise: mean over the reference range with 1/12 octave room, --ref-set, --absolute, exit without bands')


def check_main(directory):
    result = subprocess.run(
        [
            sys.executable, '-I', str(SCRIPT), directory, 'mix',
            f'--compare={directory}:applied',
            '--absolute', '--from=1000', '--to=1000',
        ],
        capture_output=True,
        text=True,
        check=False,
    )
    check(result.returncode == 0, f'exit {result.returncode}: {result.stderr}')
    lines = result.stdout.splitlines()
    check(lines[0].startswith('mix (mix-r1, mix-r2) in '), f'first line {lines[0]}')
    rows = [line for line in lines if line.startswith('1kHz')]
    check(len(rows) == 1 and len(lines) == 4, f'one band row in 1 kHz to 1 kHz: {lines}')
    first = 10 * math.log10((0.1 + 0.01) / 2)
    expected = ((first - -10.0) + (-16.0 - -14.0)) / 2
    check(close(float(rows[0].split()[-1]), expected, 0.051), f'mean difference {rows[0]}, expected {expected:+.1f}')
    print('main: a compared set, dBFS, one band, the mean difference of the paired inputs')


def main():
    with tempfile.TemporaryDirectory() as directory:
        check_options()
        check_take_files(directory)
    with tempfile.TemporaryDirectory() as directory:
        check_calibration(directory)
        check_normalise(check_set_levels(directory))
        check_main(directory)
    print('OK')


if __name__ == '__main__':
    main()
