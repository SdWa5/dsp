"""Run the self-check of the Krampustek page's chart helpers with python3 -I tools/event/test-krampustek-page.py from
the checkout's root. Needs NumPy and SciPy, like krampustek_page.py itself."""

import sys
from pathlib import Path

import numpy as np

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


def check_legend():
    series = [
        ('P1', 'P1 (M1), 5 m', {50.0: ('50Hz', 1.0, False), 63.0: ('63Hz', 2.0, True)}),
        ('skram', 'SKRAM', {50.0: ('50Hz', 1.0, 'rolling off'), 63.0: ('63Hz', 2.0, 'rolling off')}),
    ]
    reasons = krampustek_page.weak_reasons(series, 20, 200)
    check(reasons == ['low phase consistency', 'rolling off'], f'each reason for a faint line once: {reasons}')
    reasons = krampustek_page.weak_reasons(series, 20, 50)
    check(reasons == ['rolling off'], f'only reasons inside the plotted range: {reasons}')
    text = krampustek_page.legend(series, 20, 200)
    check(text.count('Faint: rolling off</li>') == 1, f'the legend names why a line is faint: {text}')
    solid = krampustek_page.legend([('P1', 'P1 (M1), 5 m', {50.0: ('50Hz', 1.0, False)})], 20, 200)
    check('Faint' not in solid, f'no key without a faint line: {solid}')


def check_delay_chart():
    """A loss with its minimum at a change of -1.3 ms, on the axis of a delay"""
    page = krampustek_page
    changes = page.DELAY_CHANGES
    result = {'curves': [np.abs(changes + 1.3)], 'scatter': [np.full(len(changes), 0.1)]}
    series = page.loss_series('P1', 'P1 (M1), 5 m', result, 0)
    labels = {ms: point[0] for ms, point in series[2].items() if point[0] is not None}
    check(list(labels) == [half / 2 for half in range(-14, 7)], f'a label every half ms: {list(labels)}')
    check(labels[-1.5] == '\u22121.50 ms' and labels[0.0] == '0 ms', f'a change carries its sign: {labels}')

    marks = [(-1.3, 'best', 'end'), (0.0, 'as played', 'start')]
    picture = page.figure([series], -7, 3, 0, 4, 1, 'Loss', unit='dB loss', axis=page.DELAY, marks=marks)
    ticks = ['\u22127', '\u22121', '0', '+3']
    check(all(f'>{tick}</text>' in picture for tick in ticks), f'the axis counts whole ms with their sign: {ticks}')
    check('>ms</text>' in picture and '>Hz</text>' not in picture, 'the axis names its unit')
    check('<th>Change</th>' in picture and '<td>\u22121.50 ms</td><td>0.2</td>' in picture, 'the table lists a loss without a plus')
    left, plot_width = 52, 758
    for value, text, _ in marks:
        place = f'<line x1="{left + (value + 7) / 10 * plot_width:.1f}"'
        check(place in picture and f'>{text}</text>' in picture, f'the mark {text!r} stands at its change')


def check_order():
    sections = {section_id: section_id for section_id in reversed(krampustek_page.ORDER)}
    check(krampustek_page.in_order(sections) == list(krampustek_page.ORDER), 'the sections come in ORDER')
    try:
        krampustek_page.in_order({**sections, 'new': 'new'})
    except SystemExit as stop:
        check("['new']" in str(stop), f'the stop names the section: {stop}')
    else:
        check(False, 'a section that is missing in ORDER stops the page')


def check_stacked():
    head = ''.join(f'<th>{name}</th>' for name in ('A', 'B <code>b</code>', 'C', 'D', 'E'))
    wide = f'<table><thead><tr>{head}</tr></thead><tbody><tr><td>1</td><td>2</td><td>3</td><td>4</td><td>5</td></tr></tbody></table>'
    narrow = '<table><thead><tr><th>A</th><th>B</th></tr></thead><tbody><tr><td>1</td><td>2</td></tr></tbody></table>'
    page = krampustek_page.stacked(narrow + wide)
    check(page.startswith(narrow), 'a narrow table stays as it is')
    check('<table class="stack">' in page and '<td data-l="B b">2</td>' in page and '<td data-l="E">5</td>' in page,
          f'every cell of a wide table names its column: {page}')


def main():
    check_corner_span()
    check_roll_off_text()
    check_legend()
    check_delay_chart()
    check_order()
    check_stacked()
    print('OK')


if __name__ == '__main__':
    main()
