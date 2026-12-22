"""Run the self-check of the Krampustek page's chart helpers with python3 -I tools/event/test-krampustek-page.py from
the checkout's root. Needs NumPy and SciPy, like krampustek_page.py itself."""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
import krampustek_page  # noqa: E402

#: A model grid cut down to its ends and a few points between
DATA = {'hz': [10.0, 20.0, 100.0, 1000.0, 20000.0]}
#: The Flexy path of the final state, rows as the Stack model writes them: crossover, two EQ bells, a total row
FLEXY = {'rows': [
    {'stage': '8x8 OUT4', 'hpf': 'LK -24 at 35.1 Hz', 'lpf': 'LK -24 at 185.1 Hz',
     'eq': 'Peak at 103.9 Hz, -6 dB, Q 1.42 · Peak at 161.2 Hz, -4 dB, Q 1.01'},
    {'stage': 'Total', 'gain': '0 dB'},
]}
#: The two ways of a top: the 8x8 passes them unfiltered with an EQ cut, the DCX splits them at 184 and 2510 Hz
TOP_LOW = {'rows': [
    {'stage': '8x8 OUT5', 'hpf': 'Bypass', 'lpf': 'Bypass', 'eq': 'Peak at 396.9 Hz, -6 dB, Q 0.90'},
    {'stage': 'DCX input A', 'hpf': '—', 'lpf': '—'},
    {'stage': 'DCX output 3', 'hpf': 'lr24 at 184 Hz', 'lpf': 'lr24 at 2510 Hz'},
    {'stage': 'Total', 'gain': '3 dB'},
]}
TOP_HIGH = {'rows': [
    {'stage': '8x8 OUT5', 'hpf': 'Bypass', 'lpf': 'Bypass'},
    {'stage': 'DCX output 4', 'hpf': 'lr24 at 2510 Hz', 'lpf': 'off'},
]}


def check(condition, message):
    if not condition:
        raise SystemExit(f'FAIL: {message}')


def check_corner_span():
    span = krampustek_page.corner_span
    check(span(DATA, [FLEXY]) == (35.1, 185.1),
          f'Flexy plays between its corners, its EQ cuts left out: {span(DATA, [FLEXY])}')
    check(span(DATA, [TOP_LOW]) == (184.0, 2510.0),
          f'the low way plays between the DCX corners, bypassed stages left out: {span(DATA, [TOP_LOW])}')
    check(span(DATA, [TOP_HIGH]) == (2510.0, 20000.0),
          f'a way without a low-pass plays up to the end of the grid: {span(DATA, [TOP_HIGH])}')
    check(span(DATA, [TOP_LOW, TOP_HIGH]) == (184.0, 20000.0),
          f'a group plays over all its paths: {span(DATA, [TOP_LOW, TOP_HIGH])}')
    unfiltered = {'rows': [{'stage': '8x8 OUT1', 'hpf': 'Bypass', 'lpf': 'Bypass'}, {'stage': 'Total'}]}
    check(span(DATA, [unfiltered]) == (10.0, 20000.0),
          f'a path without corners plays over the whole grid: {span(DATA, [unfiltered])}')
    stacked = {'rows': [
        {'stage': '8x8 OUT3', 'hpf': 'LK -24 at 30 Hz', 'lpf': 'LK -24 at 200 Hz'},
        {'stage': 'DCX output 1', 'hpf': 'lr24 at 40 Hz', 'lpf': 'lr24 at 150 Hz'},
    ]}
    check(span(DATA, [stacked]) == (40.0, 150.0),
          f'filters in series: the highest high-pass and the lowest low-pass: {span(DATA, [stacked])}')


def check_roll_off_text():
    text = krampustek_page.roll_off_text
    check(text(DATA, (35.1, 185.1)) == 'below 35 and above 185 Hz',
          f'both sides roll off: {text(DATA, (35.1, 185.1))!r}')
    check(text(DATA, (184.0, 20000.0)) == 'below 184 Hz',
          f'only the low side rolls off: {text(DATA, (184.0, 20000.0))!r}')


def main():
    check_corner_span()
    check_roll_off_text()
    print('OK')


if __name__ == '__main__':
    main()
