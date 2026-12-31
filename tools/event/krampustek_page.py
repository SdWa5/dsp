#!/usr/bin/env python3
"""Krampustek measurements: docs/krampustek-sessions.html with the band-level charts of the takes of 2026-12-19, the
applied filters of every speaker group, the measured phase between the groups and the settings the session ended with.

Usage, from the sdwa5-dsp checkout that holds the git-ignored takes of both folders below:
  python3 -I tools/event/krampustek_page.py [<output html, default docs/krampustek-sessions.html>]
The page comes without menu, section and figure numbers; tools/render-docs.sh runs this script and adds them.

Band levels come from tools/event/band_levels.py: power mean over the repeats of a set, the hall mic-match cal for
IN2 and IN3 where a take has none, each mic relative to its own 1-4 kHz mean unless a chart says absolute. The applied
filters come from applied-response-trim1.json and -trim2.json in the take folder, exported with the Stack model
(StackCharts::load, StackPath::db and ::degrees) from 8x8-trim1.bin or 8x8-trim2.bin and dcx-center-muted-2.json.
Measured phase between two sets comes from the WAVs through set_transfer of tools/hall/sum_check.py, and the tops
delay that would have summed best from tools/hall/sub_top_gated.py.
Self-check of the chart helpers: python3 -I tools/event/test-krampustek-page.py.
"""

import glob
import html
import json
import math
import os
import re
import sys
from collections.abc import Callable
from typing import NamedTuple

import numpy as np
from scipy import signal

REPO = os.getcwd()
sys.path.insert(0, os.path.join(REPO, 'tools', 'event'))
sys.path.insert(0, os.path.join(REPO, 'tools', 'hall'))
import band_levels  # noqa: E402
import sub_top_gated  # noqa: E402
import sum_check  # noqa: E402

VENUE = 'files/measurements/2026-12-19-krampustek'
HALL = 'files/measurements/2026-12-16-egitlweg-6-hall'
CAL = {'2': 'files/calibration/match-r1-in2.txt', '3': 'files/calibration/match-r1-in3.txt'}
#: The tweeter band of tools/hall/arrivals.py: 4th-order Butterworth band-pass, run forwards and backwards
HF_BAND = signal.butter(4, [3000, 12000], btype='bandpass', fs=48000, output='sos')
#: Stack geometry in cm (x right as seen from the mics, y ahead of the front line, z up) for the path lag of the
#: tops behind the subs: the tops' low way at the joined LF mouth centre, 36 above the base, at the front face;
#: the subs at their mouth centres. Venue as built (docs/krampustek-rig.html), its mics where the two tops' own
#: arrivals put them with the hall latency at 340 m/s (venue log, 2026-12-22); the hall stack of
#: docs/hall-rig.html with the spots fitted in arrivals-2026-12-19.md.
GEOMETRY = {
    'venue': {
        'mics': {'P1': (-21.5, 493.8, 160.0), 'P2': (214.3, 438.2, 130.0), 'P3': (-23.1, 900.5, 160.0)},
        'tops': [(-155.4, -2.3, 213.3), (155.4, -2.3, 213.3)],
        'subs': {'Flexy': [(-108.8, 0.0, 88.6), (108.8, 0.0, 88.6)], 'SKRAM': [(0.0, 0.0, 19.0), (0.0, 0.0, 110.4)]},
    },
    'hall': {
        'mics': {'P1': (3.4, 519.4, 160.0), 'P2': (-282.3, 396.8, 160.0), 'P3': (0.0, 994.7, 160.0)},
        'tops': [(-25.0, 0.0, 156.1), (25.0, 0.0, 156.1)],
        'subs': {'Flexy': [(0.0, 0.0, 90.6)], 'SKRAM': [(0.0, 0.0, 30.5)]},
    },
}
# Spot: (venue input, hall input). The hall had M3 at P2 and M2 at P3, so venue and hall pair by spot.
SPOTS = {'P1': ('1', '1'), 'P2': ('2', '3'), 'P3': ('3', '2')}
SPOT_NAMES = {
    'P1': 'P1 (M1), 5 m on the axis',
    'P2': 'P2 (M2), 5 m off axis to the right',
    'P3': 'P3 (M3), 9 m on the axis',
    'mean': 'Mean of the three spots',
}
# Blue, orange and green mean SKRAM, Flexy and tops on every page; the spots have colours of their own
STYLE = {
    'P1': ('var(--p1)', 2, ''),
    'P2': ('var(--p2)', 2, '7 5'),
    'P3': ('var(--p3)', 2, '2 4'),
    'mean': ('var(--ink)', 3.5, ''),
    'final': ('var(--ink)', 3.5, ''),
    'after': ('var(--mute)', 2, '7 5'),
    'before': ('var(--mute)', 2, '2 4'),
    'skram': ('var(--s1)', 2.5, ''),
    'flexy': ('var(--s2)', 2.5, '7 5'),
    'tops': ('var(--s3)', 2.5, '2 4'),
    'hall': ('var(--mute)', 2.5, '7 5'),
}
GROUP_LEGEND = {'tops': 'Tops L and R, low and high way, split on the DCX'}
TICKS = [(20, '20'), (50, '50'), (100, '100'), (200, '200'), (500, '500'), (1000, '1k'), (2000, '2k'), (5000, '5k'),
         (10000, '10k'), (20000, '20k')]
# The sections of the page in the order a reader needs them: results, then what to do next, then the method
ORDER = ('top', 'final-settings', 'balance', 'sub-groups', 'tops', 'centre-top', 'next-steps', 'applied-filters', 'takes')
# Nominal third-octave names from 20 Hz; step k of the grid 1000 * 2 ** (k / 24) is band k / 8 + 17 when k % 8 == 0
THIRD_OCTAVES = ['20', '25', '31.5', '40', '50', '63', '80', '100', '125', '160', '200', '250', '315', '400', '500',
                 '630', '800', '1k', '1.25k', '1.6k', '2k', '2.5k', '3.15k', '4k', '5k', '6.3k', '8k', '10k', '12.5k',
                 '16k', '20k']
GRID_FIRST_STEP = -136
# A group plays between the corners of its high-pass and low-pass (corner_span) and rolls off beyond; phase is drawn
# down to ROLL_OFF_DB below the maximum, and phase between two groups where both reach that far
ROLL_OFF_DB = 24
# A filter cell of the Stack model that has a corner, such as 'LK -24 at 185.1 Hz' or 'lr24 at 184 Hz'
CORNER = re.compile(r'\bat ([0-9.]+) Hz')
CHART_IDS = iter(range(1, 1000))
#: Changes of the tops delay in the graph of the level lost, in ms: down to the cycle before the set one
DELAY_CHANGES = np.round(np.arange(-7.0, 3.0001, 0.05), 2)


class Axis(NamedTuple):
    """The x axis of a chart: the position of a value, both edges of the plot for a range, whether a value lies in
    the range, the ticks, the unit, and the head of the first column in the table of values."""

    position: Callable
    edges: Callable
    holds: Callable
    ticks: list
    unit: str
    head: str


FREQUENCY = Axis(math.log10, lambda low, high: (math.log10(low / 1.12), math.log10(high * 1.12)), band_levels.in_range,
                 TICKS, 'Hz', 'Band')
#: A change of a delay, linear
DELAY = Axis(float, lambda low, high: (low, high), lambda value, low, high: low <= value <= high,
             [(ms, f'{ms:+d}'.replace('-', '\u2212') if ms else '0') for ms in range(-10, 11)], 'ms', 'Change')


def options(absolute=False, skip=(), ref=(1000.0, 4000.0)):
    return {
        'cal': dict(CAL), 'skip': set(skip), 'pair': {}, 'compare': None, 'from': 20.0, 'to': 20000.0,
        'ref_from': ref[0], 'ref_to': ref[1], 'ref_set': None, 'compare_ref_set': None, 'absolute': absolute,
    }


def levels(directory, set_name, absolute=False, ref_set=None, skip=(), ref=(1000.0, 4000.0)):
    """Per input {hz: (label, dB, values)}: absolute dBFS, or relative to the mean over ref (1-4 kHz by default) of
    ref_set (the set itself by default); values are the dBFS of each take, for the scatter."""
    opts = options(absolute, skip, ref)
    raw = band_levels.set_levels(directory, set_name, opts)[1]
    reference = band_levels.set_levels(directory, ref_set, opts)[1] if ref_set else None
    normalised = band_levels.normalise(raw, opts, reference)

    return {channel: {hz: (label, level, values) for hz, (label, level, _, _, values) in bands.items()}
            for channel, bands in normalised.items()}


def mean_deviation(input_levels, side, hz):
    """Scatter of the mean of the spots: the three mics averaged within each take, then the deviation over the takes;
    side picks the inputs in SPOTS, 0 at the venue and 1 in the hall. Fails when a take lacks the band at one mic."""
    by_input = [input_levels[inputs[side]][hz][2] for inputs in SPOTS.values()]

    return band_levels.deviation([sum(take) / len(take) for take in zip(*by_input, strict=True)])


def by_spot(first, second, hall):
    """{spot: {hz: (label, first - second, False, s)}} plus the mean of the spots, as chart points; hall pairs the
    second set by spot. s is the sample standard deviation over the takes, for the mean that of its value per take,
    since a disturbed take shows at all three mics; a difference carries the root of the summed squares of both sets."""
    spots = {}
    side = 1 if hall else 0
    for spot, (venue_input, hall_input) in SPOTS.items():
        a = first[venue_input]
        b = second[hall_input if hall else venue_input]
        spots[spot] = {hz: (a[hz][0], a[hz][1] - b[hz][1], False,
                            math.hypot(band_levels.deviation(a[hz][2]), band_levels.deviation(b[hz][2])))
                       for hz in a if hz in b}
    common = set.intersection(*(set(values) for values in spots.values()))
    spots['mean'] = {hz: (spots['P1'][hz][0], sum(spots[s][hz][1] for s in SPOTS) / len(SPOTS), False,
                          math.hypot(mean_deviation(first, 0, hz), mean_deviation(second, side, hz)))
                     for hz in common}

    return spots


def pair_gain(directory, pair_set, single_sets, inputs):
    """{spot: dB} of a pair of tops over one top alone at the same drive: the mean over 1-4 kHz of the absolute band
    levels, several single sets averaged; inputs maps each spot to its input in that take folder."""
    pair = levels(directory, pair_set, absolute=True)
    singles = [levels(directory, name, absolute=True) for name in single_sets]
    result = {}
    for spot in SPOTS:
        channel = inputs[spot]
        gains = []
        for single in singles:
            values = [pair[channel][hz][1] - single[channel][hz][1] for hz in pair[channel]
                      if hz in single[channel] and band_levels.in_range(hz, 1000, 4000)]
            gains.append(sum(values) / len(values))
        result[spot] = sum(gains) / len(gains)

    return result


def direct_treble(directory, set_name, channel):
    """{hz: dB} of the direct sound in third octaves 2-10 kHz, relative to its 2.5-4 kHz mean, with the mic match of
    the input subtracted: the impulse (irfft of sum_check.set_transfer) from 1.0 ms before to 2.5 ms after its
    3-12 kHz envelope peak, half-Hann edges of 0.3 ms. That keeps the floor bounce out at P1 (venue +3.4 ms, hall
    +2.6 ms), not at P3 (+1.8 and +1.4 ms)."""
    rate = 48000
    _, response, _ = sum_check.set_transfer(sum_check.takes_of(directory, set_name), int(channel) - 1)
    impulse = np.fft.irfft(response)[:rate // 10]
    envelope = np.abs(signal.hilbert(signal.sosfiltfilt(HF_BAND, impulse)))
    peak = int(np.argmax(envelope))
    start = peak - rate // 1000
    stop = peak + rate * 25 // 10000
    edge = rate * 3 // 10000
    window = np.ones(stop - start)
    taper = np.hanning(2 * edge)
    window[:edge] = taper[:edge]
    window[-edge:] = taper[edge:]
    direct = np.zeros_like(impulse)
    direct[start:stop] = impulse[start:stop] * window
    power = np.abs(np.fft.rfft(direct, n=1 << 16)) ** 2
    frequencies = np.fft.rfftfreq(1 << 16, 1 / rate)
    correction = band_levels.read_calibration(CAL[channel]) if channel in CAL else None
    result = {}
    for centre in (2000, 2500, 3150, 4000, 5000, 6300, 8000, 10000):
        pick = (frequencies >= centre / 2 ** (1 / 6)) & (frequencies < centre * 2 ** (1 / 6))
        level = 10 * math.log10(power[pick].mean())
        result[centre] = level - (band_levels.interpolate(correction, centre) if correction else 0.0)
    reference = (result[2500] + result[3150] + result[4000]) / 3

    return {hz: db - reference for hz, db in result.items()}


def stack_lag_ms(spot):
    """(low, high) ms by which the venue stack puts the tops further behind the subs than the hall stack at a spot:
    the mean path of the two tops minus the mean path of one sub group, Flexy or SKRAM, venue minus hall, at
    340 m/s."""
    lags = []
    for group in ('Flexy', 'SKRAM'):
        deltas = []
        for place in ('venue', 'hall'):
            rig = GEOMETRY[place]
            mic = rig['mics'][spot]
            tops = sum(math.dist(mic, top) for top in rig['tops']) / len(rig['tops'])
            subs = sum(math.dist(mic, sub) for sub in rig['subs'][group]) / len(rig['subs'][group])
            deltas.append(tops - subs)
        lags.append((deltas[0] - deltas[1]) / 34.0)

    return min(lags), max(lags)


def pair_text(first, second):
    """'a and b dB' of two levels, or 'a dB at both' when they round alike."""
    if f'{first:.1f}' == f'{second:.1f}':
        return f'{first:.1f} dB at both'

    return f'{first:.1f} and {second:.1f} dB'


def range_text(values, unit=''):
    """'a to b' of a list of numbers, one value alone, or 'no consistent band'."""
    if not values:
        return 'no consistent band'
    if max(values) - min(values) < 0.05:
        return f'{sum(values) / len(values):.1f}{unit}'

    return f'{min(values):.1f} to {max(values):.1f}{unit}'


def spread_text(values):
    """'a to b dB by spot, c dB in the mean' of {spot: dB}, signed."""
    mean = sum(values.values()) / len(values)

    return f'{minus(min(values.values()))} to {minus(max(values.values()))} dB by spot, {minus(mean)} dB in the mean'


def minus(value, unit=''):
    """One decimal with a real minus sign, and a plus sign except on milliseconds and on a loss, which are no
    difference here."""
    return f'{value:{"" if unit in ("ms", "dB loss") else "+"}.1f}'.replace('-', '\u2212')


def chart(series, low_hz, high_hz, y_low, y_high, y_step, reference=None, label='', unit='dB', clip=False,
          wrap=False, gap=None, axis=FREQUENCY, marks=()):
    """Inline SVG: one line per series over log frequency or another axis, a dashed reference line, hover titles on
    the points that have a band label, and the series names at the line ends or centred above the point nearest a
    label frequency.
    series: list of (key, name, {hz: (band label or None, value[, weak[, s]])}[, label hz]); every stretch of a line
    that touches a weak point draws faint, weak being True (low phase consistency) or the reason for the hover title, such
    as 'rolling off'. Points with s get a band value ± s behind all lines. clip cuts the lines at the plot edges
    instead of pinning values there; wrap breaks a line where it jumps by more than 180 (wrapped phase); gap breaks it
    where the next point lies more than that frequency ratio away (bands left out). marks: (x, text, text-anchor),
    each a dashed upright line with its text above."""
    width, height = 960, 360
    left, right, top, bottom = 52, 150, 28, 36
    plot_w, plot_h = width - left - right, height - top - bottom
    x_low, x_high = axis.edges(low_hz, high_hz)
    chart_id = next(CHART_IDS)

    def x(hz):
        return left + (axis.position(hz) - x_low) / (x_high - x_low) * plot_w

    def y(value):
        return top + (y_high - (value if clip else min(max(value, y_low), y_high))) / (y_high - y_low) * plot_h

    def inside(value):
        return not clip or y_low <= value <= y_high

    parts = [f'<svg viewBox="0 0 {width} {height}" role="img" aria-label="{html.escape(re.sub(r"<[^>]+>", "", label))}" '
             f'font-size="13" font-family="Inter,system-ui,sans-serif">']
    if clip:
        parts.append(f'<clipPath id="plot-{chart_id}"><rect x="{left}" y="{top}" width="{plot_w}" height="{plot_h}"/>'
                     f'</clipPath>')
    for value in range(y_low, y_high + 1, y_step):
        parts.append(f'<line x1="{left}" x2="{left + plot_w}" y1="{y(value):.1f}" y2="{y(value):.1f}" '
                     f'style="stroke:var(--fill)" stroke-width="1"/>')
        text = '0' if value == 0 else minus(value, unit).replace('.0', '')
        parts.append(f'<text x="{left - 8}" y="{y(value) + 4:.1f}" text-anchor="end" style="fill:var(--mute)">'
                     f'{text}</text>')
    for hz, text in axis.ticks:
        if low_hz <= hz <= high_hz:
            parts.append(f'<line x1="{x(hz):.1f}" x2="{x(hz):.1f}" y1="{top}" y2="{top + plot_h}" '
                         f'style="stroke:var(--fill)" stroke-width="1"/>')
            parts.append(f'<text x="{x(hz):.1f}" y="{top + plot_h + 18}" text-anchor="middle" '
                         f'style="fill:var(--mute)">{text}</text>')
    parts.append(f'<text x="{left + plot_w}" y="{top + plot_h + 34}" text-anchor="end" style="fill:var(--mute)">'
                 f'{axis.unit}</text>')
    parts.append(f'<text x="{left - 8}" y="{top - 14}" text-anchor="end" style="fill:var(--mute)">'
                 f'{unit.split()[0]}</text>')
    for value, text, anchor in marks:
        beside = {'start': 5, 'end': -5}.get(anchor, 0)
        parts.append(f'<line x1="{x(value):.1f}" x2="{x(value):.1f}" y1="{top - 14}" y2="{top + plot_h}" '
                     f'style="stroke:var(--ink)" stroke-width="1.5" stroke-dasharray="4 4"/>')
        parts.append(f'<text x="{x(value) + beside:.1f}" y="{top - 8}" text-anchor="{anchor}">{html.escape(text)}</text>')
    if reference is not None:
        value, text = reference
        parts.append(f'<line x1="{left}" x2="{left + plot_w}" y1="{y(value):.1f}" y2="{y(value):.1f}" '
                     f'style="stroke:var(--mute)" stroke-width="1.5" stroke-dasharray="4 4"/>')

    labels = []
    areas_at = len(parts)
    for entry in series:
        key, name, values = entry[:3]
        label_hz = entry[3] if len(entry) > 3 else None
        colour, stroke, dash = STYLE[key]
        points = [(hz, values[hz]) for hz in sorted(values) if axis.holds(hz, low_hz, high_hz)]
        if not points:
            continue
        # Runs split at wraps and gaps; inside a run, every stretch that touches a weak point draws faint
        runs = []
        previous = None
        for hz, point in points:
            value = point[1]
            jump = previous is not None and (
                (wrap and abs(value - previous[1]) > 180) or (gap is not None and hz / previous[0] > gap))
            if previous is None or jump:
                runs.append([])
            edges = (y(value + point[3]), y(value - point[3])) if len(point) > 3 else None
            runs[-1].append((x(hz), y(value), len(point) > 2 and point[2], edges))
            previous = (hz, value)
        strong, faint = [], []
        for run in runs:
            if len(run) == 1:
                continue
            kind, line = None, []
            for first, second in zip(run, run[1:]):
                weak = first[2] or second[2]
                if weak != kind:
                    if line:
                        (faint if kind else strong).append(line)
                    kind, line = weak, [first]
                line.append(second)
            (faint if kind else strong).append(line)
        dash_attribute = f' stroke-dasharray="{dash}"' if dash else ''
        clip_attribute = f' clip-path="url(#plot-{chart_id})"' if clip else ''
        # The scatter band of every stretch: its upper edge forwards, its lower edge back, behind the lines of all series
        for lines, opacity in ((strong, '0.3'), (faint, '0.1')):
            outlines = []
            for line in lines:
                if line[0][3] is not None:
                    corners = [(px, edges[0]) for px, _, _, edges in line]
                    corners += [(px, edges[1]) for px, _, _, edges in reversed(line)]
                    outlines.append('M' + ' L'.join(f'{px:.1f},{py:.1f}' for px, py in corners) + ' Z')
            if outlines:
                parts.insert(areas_at, f'<path d="{" ".join(outlines)}" style="fill:{colour}" fill-opacity="{opacity}"'
                                       f'{clip_attribute}/>')
        for lines, opacity in ((strong, ''), (faint, ' stroke-opacity="0.35"')):
            if lines:
                commands = ' '.join(f'{"M" if i == 0 else "L"}{px:.1f},{py:.1f}'
                                    for line in lines for i, (px, py, *_) in enumerate(line))
                parts.append(f'<path d="{commands}" fill="none" style="stroke:{colour}" stroke-width="{stroke}" '
                             f'stroke-linejoin="round" stroke-linecap="round"{dash_attribute}{clip_attribute}{opacity}/>')
        # A point whose neighbours are left out draws no line, so it gets a dot
        for run in runs:
            if len(run) == 1 and (not clip or top <= run[0][1] <= top + plot_h):
                opacity = ' fill-opacity="0.35"' if run[0][2] else ''
                parts.append(f'<circle cx="{run[0][0]:.1f}" cy="{run[0][1]:.1f}" r="3.5" style="fill:{colour}"{opacity}/>')
        for hz, point in points:
            band, value = point[0], point[1]
            reason = point[2] if len(point) > 2 and isinstance(point[2], str) else 'low phase consistency'
            note = f' ({reason})' if len(point) > 2 and point[2] else ''
            scatter = f' ± {point[3]:.1f}' if len(point) > 3 else ''
            if band is not None and inside(value):
                parts.append(f'<circle cx="{x(hz):.1f}" cy="{y(value):.1f}" r="7" style="fill:transparent">'
                             f'<title>{html.escape(name)} · {html.escape(band)}: {minus(value, unit)}{scatter} {unit}{note}</title>'
                             f'</circle>')
        visible = [(hz, point[1]) for hz, point in points if inside(point[1])]
        if not visible:
            continue
        text = name.split(',')[0]
        if label_hz is None:
            last_hz, last_value = visible[-1]
            labels.append({'y': y(last_value) + 4, 'x': x(last_hz) + 10, 'text': text, 'anchor': 'start', 'kind': 'end'})
            continue
        # Beside the point nearest the label frequency: centred above where the line runs flat, otherwise on the
        # side the line leaves free (upper right of a falling line, upper left of a rising one)
        index = min(range(len(visible)), key=lambda i: abs(axis.position(visible[i][0]) - axis.position(label_hz)))
        near_hz, near_value = visible[index]
        before, after = visible[max(index - 1, 0)], visible[min(index + 1, len(visible) - 1)]
        slope = 0.0
        if after[0] != before[0] and abs(after[1] - before[1]) <= 180:
            slope = (y(after[1]) - y(before[1])) / (x(after[0]) - x(before[0]))
        if abs(slope) < 0.3:
            labels.append({'y': y(near_value) - 9, 'x': x(near_hz), 'text': text, 'anchor': 'middle', 'kind': 'point'})
        elif slope > 0:
            labels.append({'y': y(near_value) - 6, 'x': x(near_hz) + 8, 'text': text, 'anchor': 'start', 'kind': 'point'})
        else:
            labels.append({'y': y(near_value) - 6, 'x': x(near_hz) - 8, 'text': text, 'anchor': 'end', 'kind': 'point'})

    def box(item):
        """Horizontal extent of a label at 7.2 px per character of 13 px text."""
        width = 7.2 * len(item['text'])
        if item['anchor'] == 'middle':
            return item['x'] - width / 2, item['x'] + width / 2
        if item['anchor'] == 'start':
            return item['x'], item['x'] + width
        return item['x'] - width, item['x']

    # Labels in the text ink, pushed apart so that none overlaps: end labels downwards in their column, point labels
    # upwards wherever two would share a line of text
    ends = sorted((item for item in labels if item['kind'] == 'end'), key=lambda item: item['y'])
    for i in range(1, len(ends)):
        ends[i]['y'] = max(ends[i]['y'], ends[i - 1]['y'] + 15)
    beside = sorted((item for item in labels if item['kind'] == 'point'), key=lambda item: -item['y'])
    for i, item in enumerate(beside):
        for other in beside[:i]:
            (a_low, a_high), (b_low, b_high) = box(item), box(other)
            if a_low < b_high and b_low < a_high and item['y'] > other['y'] - 15:
                item['y'] = other['y'] - 15
    for item in ends + beside:
        parts.append(f'<text x="{item["x"]:.1f}" y="{item["y"]:.1f}" text-anchor="{item["anchor"]}">'
                     f'{html.escape(item["text"])}</text>')
    parts.append('</svg>')

    return '\n'.join(parts)


def weak_reasons(series, low_hz, high_hz):
    """Why points of the series between both frequencies are weak, each reason once: 'low phase consistency' for True,
    else the given one."""
    reasons = {point[2] if isinstance(point[2], str) else 'low phase consistency'
               for entry in series for hz, point in entry[2].items()
               if len(point) > 2 and point[2] and band_levels.in_range(hz, low_hz, high_hz)}

    return sorted(reasons)


def legend(series, low_hz, high_hz, reference=None, names=None):
    """One entry per style key, so the two ways of the tops share one, then the scatter band, the reason of
    stretches that draw faint between both frequencies and the reference line where the chart has them; names
    replaces an entry's text per key."""
    items = []
    seen = set()
    for entry in series:
        key, name = entry[0], entry[1]
        if key in seen:
            continue
        seen.add(key)
        name = (names or {}).get(key, name)
        colour, _, dash = STYLE[key]
        kind = ' dashed' if dash == '7 5' else (' dotted' if dash == '2 4' else '')
        bold = ' bold' if key in ('mean', 'final') else ''
        items.append(f'<li><span class="sw{kind}{bold}" style="--c:{colour}"></span>{html.escape(name)}</li>')
    if any(len(point) > 3 for entry in series for point in entry[2].values()):
        items.append('<li><span class="sw range" style="--c:var(--mute)"></span>Mean ± s over the takes</li>')
    for reason in weak_reasons(series, low_hz, high_hz):
        items.append(f'<li><span class="sw faint" style="--c:var(--ink)"></span>Faint: {html.escape(reason)}</li>')
    if reference is not None:
        items.append(f'<li><span class="sw dash" style="--c:var(--mute)"></span>{html.escape(reference[1])}</li>')

    return '<ul class="legend">' + ''.join(items) + '</ul>'


def table_cell(point, unit):
    """A value with one decimal, in brackets when weak (low phase consistency or rolling off); — when the series has no
    such band."""
    if point is None:
        return '—'
    text = minus(point[1], unit)

    return f'({text})' if len(point) > 2 and point[2] else text


def table(series, low_hz, high_hz, unit='dB', axis=FREQUENCY):
    """Values per labelled band; points without a band label (the fine model grid between bands) stay out."""
    bands = sorted({hz for entry in series for hz, point in entry[2].items()
                    if point[0] is not None and axis.holds(hz, low_hz, high_hz)})
    head = ''.join(f'<th>{html.escape(entry[1].split(",")[0])}</th>' for entry in series)
    rows = []
    for hz in bands:
        label = next(entry[2][hz][0] for entry in series if hz in entry[2])
        cells = ''.join(f'<td>{table_cell(entry[2].get(hz), unit)}</td>' for entry in series)
        rows.append(f'<tr><td>{html.escape(label)}</td>{cells}</tr>')
    summary = 'Values in ' + {'°': 'degrees'}.get(unit, unit)

    return (f'<details><summary>{summary}</summary><table><thead><tr><th>{axis.head}</th>{head}</tr></thead>'
            f'<tbody>{"".join(rows)}</tbody></table></details>')


def figure(series, low_hz, high_hz, y_low, y_high, y_step, caption, reference=None, unit='dB', names=None,
           axis=FREQUENCY, **options):
    return (f'<figure>{legend(series, low_hz, high_hz, reference, names)}'
            f'{chart(series, low_hz, high_hz, y_low, y_high, y_step, reference, caption, unit, axis=axis, **options)}'
            f'<figcaption>{caption}</figcaption>{table(series, low_hz, high_hz, unit, axis)}</figure>')


def drive_db(directory, set_name, output):
    """The gain of output during the first take of the set in dB: 'to' of the take JSON's gains."""
    path = band_levels.take_files(directory, set_name, set())[0]
    with open(path, encoding='utf-8') as handle:
        return json.load(handle)['gains'][output]['to']


def gain_match(venue_set, venue_output, hall_sets, low_hz, high_hz):
    """{spot: dB} of a venue set over hall sets per dB of drive: the mean over low_hz to high_hz of the absolute
    band levels, paired by spot, minus the drive difference; hall_sets is [(set, output)], averaged. Equal
    amplifier gains read about 0 dB, give or take the rooms and the box positions."""
    venue = levels(VENUE, venue_set, absolute=True)
    venue_drive = drive_db(VENUE, venue_set, venue_output)
    found = {spot: [] for spot in SPOTS}
    for hall_set, hall_output in hall_sets:
        spots = by_spot(venue, levels(HALL, hall_set, absolute=True), hall=True)
        offset = venue_drive - drive_db(HALL, hall_set, hall_output)
        for spot in SPOTS:
            found[spot].append(mean_in(spots[spot], low_hz, high_hz) - offset)

    return {spot: sum(values) / len(values) for spot, values in found.items()}


def spots_series(spots, keys=('P1', 'P2', 'P3', 'mean')):
    return [(key, SPOT_NAMES[key], spots[key]) for key in keys]


def mean_in(values, low_hz, high_hz):
    selected = [db for hz, (_, db, *_) in values.items() if band_levels.in_range(hz, low_hz, high_hz)]

    return sum(selected) / len(selected)


def takes(set_name):
    paths = sorted(glob.glob(os.path.join(VENUE, glob.escape(set_name) + '-r*.json')))
    single = os.path.join(VENUE, set_name + '.json')
    if not paths and os.path.exists(single):
        paths = [single]
    result = []
    for path in paths:
        with open(path, encoding='utf-8') as handle:
            result.append(json.load(handle))

    return result


def rms(set_name, channel):
    values = [take['channels'][channel]['levels']['rms'] for take in takes(set_name)]

    return 10 * math.log10(sum(10 ** (value / 10) for value in values) / len(values))


def delay(set_name, channel):
    values = [take['channels'][channel]['transfer']['delay_ms'] for take in takes(set_name)]

    return sum(values) / len(values)


def set_row(set_name, played, note):
    found = takes(set_name)
    trims = sorted({gain['to'] for take in found for gain in (take.get('gains') or {}).values()})
    trim = ', '.join(minus(value).replace('.0', '') for value in trims) or '—'
    seconds = found[0].get('seconds', '—')

    return (f'<tr><td><code>{set_name}</code></td><td>{played}</td><td>{trim}</td><td>{len(found)} × {seconds} s</td>'
            f'<td>{note}</td></tr>')


def band_name(step):
    """Band name in the take files' style (31.5Hz, 1.25kHz) for step k of the grid 1000 * 2 ** (k / 24), None
    between third-octave centres."""
    if step % 8:
        return None
    name = THIRD_OCTAVES[step // 8 + 17]

    return name[:-1] + 'kHz' if name.endswith('k') else name + 'Hz'


def sixth_name(step):
    """Name of the 1/6-octave band 1000 * 2 ** (step / 6): the nominal third-octave name on even steps."""
    if step % 2 == 0:
        return band_name(step * 4)

    return f'{1000 * 2 ** (step / 6):.0f}Hz'


def applied(state):
    """Model export of one 8x8 state (trim1, trim2): the 1/24-octave grid in 'hz' and one entry per speaker path."""
    with open(os.path.join(VENUE, f'applied-response-{state}.json'), encoding='utf-8') as handle:
        return json.load(handle)


def applied_groups(data):
    """SKRAM, Flexy and the tops' low and high way, each way as (Top L, Top R); stops when L and R differ."""
    paths = data['paths']
    if [path['label'] for path in paths[:2]] != ['SKRAM', 'Flexy']:
        sys.exit('STOP: the model export does not start with SKRAM and Flexy')
    lows = [path for path in paths if path['label'].startswith('Top') and path['label'].endswith('Low')]
    highs = [path for path in paths if path['label'].startswith('Top') and path['label'].endswith('Hi')]
    for pair in (lows, highs):
        if len(pair) != 2 or pair[0]['db'] != pair[1]['db'] or pair[0]['degrees'] != pair[1]['degrees']:
            sys.exit('STOP: Top L and Top R differ in the model export')

    return paths[0], paths[1], lows, highs


def passband_centre(hz, db, within=1.0):
    """Geometric mean of the frequencies within `within` dB of a path's maximum: where its chart label goes."""
    peak = max(db)
    picked = [math.log(f) for f, value in zip(hz, db) if value >= peak - within]

    return math.exp(sum(picked) / len(picked))


def response_series(data, field, floor=None):
    """Chart series per group from a model export: field 'db' (magnitude with gains), 'degrees' (phase without the
    path's delay), 'delayed' (phase with it, see delayed_points) or 'group_delay' (in ms, see group_delay_ms).
    Points outside the path's filter corners (corner_span) are weak ('rolling off') and draw faint; floor drops the
    points outside its span within that many dB of the maximum."""
    skram, flexy, lows, highs = applied_groups(data)
    entries = [
        ('skram', 'SKRAM, 8x8 Out3', skram),
        ('flexy', 'Flexy, 8x8 Out4, inverted', flexy),
        ('tops', 'Tops low way', lows[0]),
        ('tops', 'Tops high way', highs[0]),
    ]
    series = []
    for key, name, path in entries:
        points = list(zip(range(GRID_FIRST_STEP, GRID_FIRST_STEP + len(data['hz'])), data['hz'], path['db'],
                          path['degrees']))
        if field == 'delayed':
            points = delayed_points(points, path['delay_ms'])
        elif field == 'group_delay':
            points = [(*point[:3], ms) for point, ms in zip(points, group_delay_ms(data['hz'], path))]
        low, high = corner_span(data, [path])
        floor_low, floor_high = (0, math.inf) if floor is None else played_span(data, [path], floor)
        values = {}
        for step, hz, db, value in points:
            if floor_low <= hz <= floor_high:
                values[hz] = (None if step is None else band_name(step), db if field == 'db' else value,
                              False if low <= hz <= high else 'rolling off')
        series.append((key, name, values, passband_centre(data['hz'], path['db'])))

    return series


def played_span(data, paths, within):
    """Lowest and highest frequency of the model grid where a group lies within `within` dB of its own maximum by
    the model of its set filters, over all its paths (a group's boxes, the ways of a top): how far it reaches. An
    EQ notch inside the span counts."""
    inside = [hz for path in paths for hz, db in zip(data['hz'], path['db']) if db >= max(path['db']) - within]

    return min(inside), max(inside)


def corner_span(data, paths):
    """Lowest and highest frequency a group plays by its crossover filters: from the highest high-pass corner to the
    lowest low-pass corner over the stages of each path, the ends of the model grid where a path has none, and over
    all its paths (a group's boxes, the ways of a top). The corner of a Linkwitz-Riley filter is its -6 dB point. EQ
    is left out, so a cut shows as a dip in the line and never as a range the group does not play."""
    lows, highs = [], []
    for path in paths:
        corners = {kind: [float(match[1]) for row in path['rows'] if (match := CORNER.search(str(row.get(kind, ''))))]
                   for kind in ('hpf', 'lpf')}
        lows.append(max(corners['hpf'], default=data['hz'][0]))
        highs.append(min(corners['lpf'], default=data['hz'][-1]))

    return min(lows), max(highs)


def roll_off_text(data, span):
    """Where a group rolls off by its filters, as text such as 'below 30 and above 118 Hz'."""
    parts = []
    if span[0] > data['hz'][0]:
        parts.append(f'below {span[0]:.0f}')
    if span[1] < data['hz'][-1]:
        parts.append(f'above {span[1]:.0f}')

    return ' and '.join(parts) + ' Hz'


def roll_off_marks(series, span):
    """Chart series of one group with every band outside its filter corners (corner_span) marked weak ('rolling
    off'); weak marks already there stay."""
    low, high = span
    marked = []
    for entry in series:
        values = {hz: point if (len(point) > 2 and point[2]) or low <= hz <= high
                  else (point[0], point[1], 'rolling off', *point[3:])
                  for hz, point in entry[2].items()}
        marked.append((entry[0], entry[1], values, *entry[3:]))

    return marked


def both_contribute(spots, span_a, span_b):
    """Spots of a phase between two groups, {key: {hz: point}} without 'raw', kept only inside both groups'
    spans within ROLL_OFF_DB of their maxima (played_span with within=ROLL_OFF_DB): where both add to the sum."""
    low, high = max(span_a[0], span_b[0]), min(span_a[1], span_b[1])

    return {key: {hz: point for hz, point in values.items() if low <= hz <= high}
            for key, values in spots.items() if key != 'raw'}


def delayed_points(points, delay_ms):
    """Grid points (step, hz, dB, degrees without the delay) with the delay put back, wrapped to ±180°. Wherever the
    delay turns the phase by more than 22.5° between neighbours, points are added, evenly spaced in frequency, with
    the magnitude and the unwrapped delay-free phase interpolated over log frequency: 16 points per turn, so a long
    delay draws each turn to within 22.5° of the ±180° edges instead of aliasing on the coarse grid; added points
    have step None and stay out of the tables."""
    turn_hz = 62.5 / delay_ms if delay_ms > 0 else math.inf
    unwrapped = np.degrees(np.unwrap(np.radians([degrees for _, _, _, degrees in points])))
    dense = []
    for index, (step, hz, db, _) in enumerate(points):
        dense.append((step, hz, db, unwrapped[index]))
        if index + 1 == len(points):
            break
        next_hz, next_db = points[index + 1][1], points[index + 1][2]
        count = math.ceil((next_hz - hz) / turn_hz) - 1
        for extra in range(1, count + 1):
            extra_hz = hz + extra / (count + 1) * (next_hz - hz)
            weight = math.log(extra_hz / hz) / math.log(next_hz / hz)
            dense.append((None, extra_hz, db + weight * (next_db - db),
                          unwrapped[index] + weight * (unwrapped[index + 1] - unwrapped[index])))

    return [(step, hz, db, (degrees - 360 * hz * delay_ms / 1000 + 180) % 360 - 180)
            for step, hz, db, degrees in dense]


def group_delay_ms(hz, path):
    """Group delay of a path in ms per grid point: its delay setting plus what its filters hold back there, the slope
    of their unwrapped phase over frequency."""
    unwrapped = np.unwrap(np.radians(path['degrees']))

    return path['delay_ms'] - np.gradient(unwrapped, np.array(hz)) / (2 * math.pi) * 1000


def filter_rows(data):
    """Table rows of every filter stage per group as the Stack model reads them; the tops name both sides."""
    skram, flexy, lows, highs = applied_groups(data)
    rows = []
    for group, path, partner in (('SKRAM', skram, None), ('Flexy', flexy, None), ('Tops low way', lows[0], lows[1]),
                                 ('Tops high way', highs[0], highs[1])):
        for index, row in enumerate(path['rows']):
            trivial = all(row[field] == '—' for field in ('hpf', 'lpf', 'eq')) and row['gain'] == '0 dB'
            if row['stage'].startswith('DCX input') and trivial:
                continue
            stage = row['stage']
            if partner is not None and partner['rows'][index]['stage'] != stage:
                stage = f'{stage} (L) and {partner["rows"][index]["stage"].split()[-1]} (R)'
            cells = [group, stage, row['hpf'], row['lpf'], row['eq'], row['gain'], row['delay'], row['polarity']]
            cells = [html.escape(re.sub(r'-(?=\d)', '\u2212', str(cell))) for cell in cells]
            rows.append('<tr>' + ''.join(f'<td>{cell}</td>' for cell in cells) + '</tr>')

    return ''.join(rows)


def bell_effect(before, after, step):
    """Model change of the SKRAM path between two exports at the 1/6-octave centre 1000 * 2 ** (step / 6): (dB,
    degrees). Between trim1 and trim2 that is the 161 Hz bell of the ear trim alone."""
    index = step * 4 - GRID_FIRST_STEP
    db = after['paths'][0]['db'][index] - before['paths'][0]['db'][index]
    degrees = after['paths'][0]['degrees'][index] - before['paths'][0]['degrees'][index]

    return db, (degrees + 180) % 360 - 180


def relative_phase(set_a, set_b, mic, steps, skip=(), directory=VENUE):
    """Measured phase of set_a against set_b at one mic (0-2 for IN1-IN3) per 1/6-octave band 1000 * 2 ** (k / 6):
    {k: (degrees, consistency, level dB)}. H of each set is the complex mean over its repeats against the reference
    loopback (sum_check.set_transfer); the band phase is the angle of the summed cross term H_a * conj(H_b), the
    consistency its length over the summed magnitudes (1 = one phase across the band), the level a minus b."""
    paths_a = [path for path in sum_check.takes_of(directory, set_a) if os.path.basename(path) not in skip]
    paths_b = [path for path in sum_check.takes_of(directory, set_b) if os.path.basename(path) not in skip]
    frequencies, response_a, _ = sum_check.set_transfer(paths_a, mic)
    _, response_b, _ = sum_check.set_transfer(paths_b, mic)
    result = {}
    for step in steps:
        centre = 1000 * 2 ** (step / 6)
        pick = (frequencies >= centre / 2 ** (1 / 12)) & (frequencies < centre * 2 ** (1 / 12))
        cross = response_a[pick] * np.conj(response_b[pick])
        total = cross.sum()
        level = sum_check.band_db(response_a, pick) - sum_check.band_db(response_b, pick)
        result[step] = (float(np.degrees(np.angle(total))), float(abs(total) / np.abs(cross).sum()), float(level))

    return result


def phase_spots(set_a, set_b, steps, skip=(), gate=0.7, hall=False):
    """{spot: {hz: (band name, degrees, weak)}} for every band, weak where the consistency stays below the gate; the
    circular mean of the three spots under 'mean', weak where any spot is; the per-mic results of relative_phase
    under 'raw'. hall reads both sets from the hall's takes, each spot on its hall input."""
    raw = {spot: relative_phase(set_a, set_b, int(hall_input if hall else venue_input) - 1, steps, skip,
                                directory=HALL if hall else VENUE)
           for spot, (venue_input, hall_input) in SPOTS.items()}
    spots = {}
    for spot in SPOTS:
        spots[spot] = {1000 * 2 ** (step / 6): (sixth_name(step), phase, consistency < gate)
                       for step, (phase, consistency, _) in raw[spot].items()}
    spots['mean'] = {}
    for step in steps:
        vector = sum(np.exp(1j * np.radians(raw[spot][step][0])) for spot in SPOTS)
        weak = any(raw[spot][step][1] < gate for spot in SPOTS)
        spots['mean'][1000 * 2 ** (step / 6)] = (sixth_name(step), float(np.degrees(np.angle(vector))), weak)
    spots['raw'] = raw

    return spots


def equal_level_hz(raw_spot, steps, offset_db):
    """Frequency where the level of a against b, plus offset_db, crosses 0 dB, log-interpolated between neighbouring
    1/6-octave bands; None when it does not cross."""
    for first, second in zip(steps, steps[1:]):
        low = raw_spot[first][2] + offset_db
        high = raw_spot[second][2] + offset_db
        if (low < 0 <= high) or (low > 0 >= high):
            fraction = low / (low - high)
            return 1000 * 2 ** ((first + fraction * (second - first)) / 6)

    return None


def delay_result(directory, subs_set, tops_set):
    """The check of the tops delay two sets were recorded with (sub_top_gated.py): 'rows' as best_delays() gives them
    per input and last for their mean, 'repeats' the best change for the mean from every take alone in ms, 'curves'
    the loss over DELAY_CHANGES in the order of rows, and 'scatter' its standard deviation over the takes."""
    subs, tops = (sub_top_gated.al.set_paths(directory, name) for name in (subs_set, tops_set))
    curves = sub_top_gated.loss_curves(subs, tops, DELAY_CHANGES)
    alone = [sub_top_gated.loss_curves([one], [other], DELAY_CHANGES) for one, other in zip(subs, tops)]

    return {'rows': sub_top_gated.best_delays(curves, DELAY_CHANGES), 'curves': curves,
            'repeats': [sub_top_gated.best_delays(take, DELAY_CHANGES)[-1][0] for take in alone],
            'scatter': np.std(alone, axis=0, ddof=1)}


def change_text(ms):
    """A change of a delay with two decimals and a real minus sign."""
    return f'{ms:+.2f}'.replace('-', '\u2212') if ms else '0'


def loss_series(key, name, result, row):
    """One row of a delay_result() as a series over the change of the delay, with a label every half ms."""
    points = {}
    for ms, loss, scatter in zip(DELAY_CHANGES, result['curves'][row], result['scatter'][row]):
        label = f'{change_text(ms)} ms' if abs(ms * 2 - round(ms * 2)) < 0.001 else None
        points[float(ms)] = (label, float(loss), False, float(scatter))

    return key, name, points


def degrees_text(value):
    return f'{value:+.0f}'.replace('-', '\u2212')


def in_order(sections):
    """The sections of {id: HTML} as a list in ORDER; stops when one of them is missing there or in the page."""
    if set(sections) != set(ORDER):
        sys.exit(f'STOP: sections and ORDER differ: {sorted(set(sections) ^ set(ORDER))}')

    return [sections[section_id] for section_id in ORDER]


def stacked(page):
    """Every table of 5 columns or more with the class and the labels docs.css needs to show its rows as cards on a phone."""
    def labelled(match):
        table = match[0]
        heads = [html.escape(html.unescape(re.sub('<[^>]+>', '', head)))
                 for head in re.findall(r'<th>(.*?)</th>', table.split('</thead>')[0], re.S)]
        if len(heads) < 5:
            return table

        def row(cells):
            labels = iter(heads)

            return re.sub('<td>', lambda cell: f'<td data-l="{next(labels)}">', cells[0])

        return re.sub(r'<tr><td>.*?</tr>', row, table, flags=re.S).replace('<table>', '<table class="stack">', 1)

    return re.sub(r'<table>.*?</table>', labelled, page, flags=re.S)


def main():
    out = sys.argv[1] if len(sys.argv) > 1 else 'docs/krampustek-sessions.html'

    hall_stack = levels(HALL, 'stack-final')
    stack_before = by_spot(levels(VENUE, 'stack-before'), hall_stack, hall=True)
    stack_after = by_spot(levels(VENUE, 'stack-after'), hall_stack, hall=True)
    stack_show = by_spot(levels(VENUE, 'stack-show'), hall_stack, hall=True)
    stack_ear = by_spot(levels(VENUE, 'stack-ear'), hall_stack, hall=True)
    ear_change = by_spot(levels(VENUE, 'stack-ear'), levels(VENUE, 'stack-show'), hall=False)
    skram = by_spot(levels(VENUE, 'skram-before', ref_set='tops-before'),
                    levels(HALL, 'skram-now-2', ref_set='tops-final'), hall=True)
    flexy = by_spot(levels(VENUE, 'flexy-before', ref_set='tops-before', skip=['flexy-before-r2']),
                    levels(HALL, 'flexy-now-3', ref_set='tops-final'), hall=True)
    tops = by_spot(levels(VENUE, 'tops-after', absolute=True), levels(VENUE, 'tops-before', absolute=True), hall=False)
    centre = by_spot(levels(VENUE, 'center-2', absolute=True), levels(VENUE, 'top-l', absolute=True), hall=False)

    lead_before = mean_in(stack_before['mean'], 40, 125)
    lead_after = mean_in(stack_after['mean'], 40, 125)
    lead_show = mean_in(stack_show['mean'], 40, 125)
    lead_ear = mean_in(stack_ear['mean'], 40, 125)
    show_160 = mean_in(stack_show['mean'], 160, 160)
    show_100_125 = mean_in(stack_show['mean'], 100, 125)
    ear_low = [db for hz, (_, db, *_) in ear_change['mean'].items() if band_levels.in_range(hz, 25, 80)]
    ear_high = [db for hz, (_, db, *_) in ear_change['mean'].items() if band_levels.in_range(hz, 125, 200)]
    centre_low = mean_in(centre['mean'], 160, 1600)
    centre_high = mean_in(centre['mean'], 5000, 16000)
    tops_low = min(db for hz, (_, db, *_) in tops['mean'].items() if band_levels.in_range(hz, 200, 20000))
    tops_high = max(db for hz, (_, db, *_) in tops['mean'].items() if band_levels.in_range(hz, 200, 20000))
    sub_bands = [hz for hz in stack_ear['mean'] if band_levels.in_range(hz, 25, 200)]
    spot_spread = max(max(stack_ear[s][hz][1] for s in SPOTS) - min(stack_ear[s][hz][1] for s in SPOTS) for hz in sub_bands)

    balance = [
        ('final', 'Final: tops +3 dB, 161 Hz cut on the subs, mean of the three spots', stack_ear['mean']),
        ('after', 'After: tops +6 dB, mean of the three spots', stack_after['mean']),
        ('before', 'Before: hall preset, mean of the three spots', stack_before['mean']),
    ]
    groups = [
        ('skram', 'SKRAM, 2 boxes in both rooms, mean of the spots', skram['mean']),
        ('flexy', 'Flexy, 12 boxes here against 2 in the hall, mean of the spots', flexy['mean']),
    ]

    # The venue's tops stood 3.1 m apart and reached P1 and P3 0.2 to 0.4 ms apart, so their pair adds less over
    # one top there than the hall's pair 50 cm apart: the groups against one top instead of the pair
    venue_pair_gain = pair_gain(VENUE, 'tops-after', ['top-l'], {spot: inputs[0] for spot, inputs in SPOTS.items()})
    tops_match = gain_match('top-l', 'Out5', [('tec-1-solo', 'Out5'), ('tec-2-solo', 'Out6')], 1000, 4000)
    skram_match = gain_match('skram-before', 'Out3', [('skram-now-2', 'Out3')], 50, 100)
    hall_pair_gain = pair_gain(HALL, 'tops-final', ['tec-1-solo', 'tec-2-solo'],
                               {spot: inputs[1] for spot, inputs in SPOTS.items()})
    reference_shift = sum(venue_pair_gain[spot] - hall_pair_gain[spot] for spot in SPOTS) / len(SPOTS)
    skram_gain = mean_in(skram['mean'], 31.5, 125)
    flexy_gain = mean_in(flexy['mean'], 40, 125)

    # Applied filters of the final state, from the Stack model
    now = applied('trim2')
    trim1 = applied('trim1')
    response = response_series(now, 'db')
    phase = response_series(now, 'degrees', floor=ROLL_OFF_DB)
    group_delay = response_series(now, 'group_delay', floor=ROLL_OFF_DB)
    phase_delayed = [entry for entry in response_series(now, 'delayed', floor=ROLL_OFF_DB)
                     if any(20 <= hz <= 500 for hz in entry[2])]
    skram_path, flexy_path, low_paths, high_paths = applied_groups(now)
    top_paths = [low_paths[0], high_paths[0]]
    group_paths = {'skram': [skram_path], 'flexy': [flexy_path], 'subs': [skram_path, flexy_path],
                   'tops': top_paths, 'low': [low_paths[0]], 'high': [high_paths[0]]}
    plays = {name: corner_span(now, paths) for name, paths in group_paths.items()}
    reach = {name: played_span(now, paths, ROLL_OFF_DB) for name, paths in group_paths.items()}
    groups = roll_off_marks(groups[:1], plays['skram']) + roll_off_marks(groups[1:], plays['flexy'])
    delays_text = (f'SKRAM {skram_path["delay_ms"]:.2f} ms, Flexy {flexy_path["delay_ms"]:.2f} ms, tops '
                   f'{low_paths[0]["delay_ms"]:.2f} ms')
    response_caption = ("Magnitude with the gains. The subs end at the 185 Hz low-pass of the 8x8, the tops split at "
                        "184 and 2510 Hz on the DCX. Both subs carry the 161 Hz cut of the ear trim, Flexy also the "
                        "hall's 104 Hz cut and its 35 Hz high-pass; the tops carry +3 dB and the hall's 397 Hz cut.")
    phase_caption = (f"Phase with each group's own delay taken out ({delays_text}) and its polarity kept, so the "
                     f"lines show the filters alone, drawn down to {ROLL_OFF_DB} dB below each group's maximum. The two ways of "
                     f"the tops overlap around 2510 Hz, since Linkwitz-Riley ways stay in phase. The next two charts "
                     f"add the delays, as group delay and as phase.").replace(' -', ' \u2212').replace('(-', '(\u2212')
    tops_delay = low_paths[0]['delay_ms']
    group_delay_caption = (f'Group delay: the delay setting of each group plus what its filters hold back at each '
                           f'frequency. The tops lie at their {tops_delay:.0f} ms above 500 Hz and higher toward their '
                           f'high-pass, the subs rise toward theirs. Where two groups overlap, equal values mean that '
                           f'they leave the processing together. Electrical only: the boxes\' own delays from horn path '
                           f'and driver position, which these settings make up for, are not in it, so a gap between '
                           f'the lines is not what the room hears. How the groups meet in the room is measured under '
                           f'Sub groups and Tops.')
    phase_delayed_caption = ('Phase with the delays kept, 20–500 Hz, where the groups overlap; above that only the tops '
                             'play, both ways on the same delay.')

    # Measured phase of SKRAM against Flexy; the 161 Hz cut since sits on both, so the angle still holds
    sub_steps = list(range(-30, -14))
    sub_phase = phase_spots('skram-before', 'flexy-before', sub_steps, skip=('flexy-before-r2.wav',))
    sub_angles = []
    sub_possible = []
    flexy_louder = []
    for spot in SPOTS:
        for step, (angle, consistency, level) in sub_phase['raw'][spot].items():
            if consistency < 0.7 or not band_levels.in_range(1000 * 2 ** (step / 6), 50, 100):
                continue
            ratio = 10 ** (level / 20)
            sub_angles.append(angle)
            flexy_louder.append(-level)
            sub_possible.append(20 * math.log10(1 + ratio)
                                - 20 * math.log10(abs(1 + ratio * np.exp(1j * math.radians(angle)))))
    if min(sub_angles) >= 0:
        sub_angle_text = f'SKRAM is {min(sub_angles):.0f} to {max(sub_angles):.0f}° ahead of Flexy at all three spots'
    else:
        sub_angle_text = f'SKRAM lies between {degrees_text(min(sub_angles))} and {degrees_text(max(sub_angles))}° against Flexy'
    sub_phase_caption = (f'SKRAM minus Flexy, measured (<code>skram-before</code>, <code>flexy-before</code>; the 161 Hz '
                         f'cut since sits on both, so the angle still holds). Bands with a phase consistency below 0.7 '
                         f'are drawn faint and bracketed in the table. From 50 to 100 Hz {sub_angle_text}. With the 12 Flexy {min(flexy_louder):.0f} '
                         f'to {max(flexy_louder):.0f} dB louder, a perfect phase match would add at most '
                         f'{max(sub_possible):.1f} dB there, and no delay gets near it (table).')

    # Measured phase of the tops against the subs around the acoustic crossover (after block, before the ear trim)
    cross_steps = list(range(-16, -8))
    hall_cross = {spot: relative_phase('tops-final', 'subs-final', int(hall_input) - 1, cross_steps, directory=HALL)
                  for spot, (_, hall_input) in SPOTS.items()}
    cross = {spot: relative_phase('tops-after', 'subs-after', int(venue_input) - 1, cross_steps)
             for spot, (venue_input, _) in SPOTS.items()}
    # The takes ran the tops at -8 and the subs at -14 dB; the show runs them at +3 and 0 dB
    show_offset = (3 - (-8)) - (0 - (-14))
    equal = {spot: equal_level_hz(cross[spot], cross_steps, show_offset) for spot in SPOTS}
    table_steps = [-14, -13, -12, -11]
    names = [sixth_name(step)[:-2] for step in table_steps]
    table_names = ', '.join(names[:-1]) + ' and ' + names[-1] + ' Hz'
    consistent = [(spot, step, cross[spot][step][0]) for spot in SPOTS for step in table_steps[1:]
                  if cross[spot][step][1] >= 0.5]
    behind = [(spot, step, angle) for spot, step, angle in consistent if angle < 0]
    ahead = [(spot, step, angle) for spot, step, angle in consistent if angle >= 0]
    behind_ms = [-angle / 360 / (1000 * 2 ** (step / 6)) * 1000 for _, step, angle in behind]
    behind_spots = sorted({spot for spot, _, _ in behind})
    behind_text = (f'{" and ".join(behind_spots)} show the tops {min(-a for _, _, a in behind):.0f} to '
                   f'{max(-a for _, _, a in behind):.0f}° behind the subs at {names[1]}–{names[-1]} Hz, about '
                   f'{min(behind_ms):.1f} to {max(behind_ms):.1f} ms')
    behind_text += ''.join(f'; {spot} shows {degrees_text(angle)}° at {sixth_name(step)[:-2]} Hz'
                           for spot, step, angle in ahead)
    # The tops delay that would have summed best, from the parts of both blocks, with the hall as the control, whose
    # delay was set there, and the change of the stack at 250 Hz
    delays = {'before': delay_result(VENUE, 'subs-before', 'tops-before'),
              'after': delay_result(VENUE, 'subs-after', 'tops-after'),
              'hall': delay_result(HALL, 'subs-now', 'tops-now')}
    venue_takes = sub_top_gated.al.Takes(VENUE)
    delay_gains = {spot: [] for spot in SPOTS}
    for block in ('before', 'after'):
        for spot, (venue_input, _) in SPOTS.items():
            change = sub_top_gated.stack_change(venue_takes, f'subs-{block}', f'tops-{block}', int(venue_input) - 1,
                                                delays[block]['rows'][-1][0])
            delay_gains[spot].append(dict(change)[250.0])
    early_ms = sorted(-delays[block]['rows'][-1][0] for block in ('before', 'after'))
    early_samples = [384 - round(ms * 48) for ms in early_ms]
    # The best delay of the cycle before the set one
    cycle = np.flatnonzero(DELAY_CHANGES < -4)
    cycle_at = {block: cycle[np.argmin(delays[block]['curves'][-1][cycle])] for block in ('before', 'after')}
    cycle_ms = sorted({f'{-DELAY_CHANGES[at]:.1f}' for at in cycle_at.values()})
    delay_text = (
        'How much earlier the tops should have played follows from the direct sound of the takes '
        f'(<code>sub_top_gated.py</code>, table and graph below): {early_ms[0]:.2f} to {early_ms[1]:.2f} ms earlier, the '
        'crossover loses least. The hall is the control: its delay was set there, and the same check keeps it. One cycle '
        f'earlier, about {" to ".join(cycle_ms)} ms, subs and tops add up as well ('
        + ' and '.join(f"{delays[block]['curves'][-1][at]:.2f}" for block, at in cycle_at.items())
        + ' dB lost), so the takes cannot choose between the two, and a stack take has to confirm the new delay.')

    def delay_row(name, block, side):
        rows = delays[block]['rows']
        mean = rows[-1]
        worth = '' if mean[1] - mean[2] >= sub_top_gated.WORTH_SETTING else ', too little for a change'
        cells = [change_text(rows[int(inputs[side]) - 1][0]) for inputs in SPOTS.values()]
        cells += [change_text(mean[0]), ', '.join(change_text(ms) for ms in delays[block]['repeats']),
                  f'{mean[1]:.2f} dB', f'{mean[2]:.2f} dB{worth}']
        return f'<tr><td>{name}</td>{"".join(f"<td>{cell}</td>" for cell in cells)}</tr>'

    delay_table = (
        '<table><thead><tr><th>Change of the tops\' 8.00 ms with the least loss, in ms</th><th>P1</th><th>P2</th>'
        '<th>P3</th><th>Mean of the spots</th><th>Each repeat alone</th><th>Loss as played</th><th>Loss then</th></tr>'
        '</thead><tbody>'
        + delay_row('Before block (<code>subs-before</code>, <code>tops-before</code>)', 'before', 0)
        + delay_row('After block (<code>subs-after</code>, <code>tops-after</code>)', 'after', 0)
        + delay_row('Hall as the control (<code>subs-now</code>, <code>tops-now</code>)', 'hall', 1)
        + '</tbody></table>')
    # The lines run up to the edge of the plot, where the full name of the mean does not fit
    loss_lines = [loss_series(key, 'Mean' if key == 'mean' else SPOT_NAMES[key], delays['after'], row)
                  for row, key in enumerate(('P1', 'P2', 'P3', 'mean'))]
    loss_lines.append(loss_series('hall', 'Hall, mean of its three spots (control)', delays['hall'], -1))
    hall_mean = delays['hall']['rows'][-1]
    loss_caption = (
        f'Level lost at the crossover because subs and tops do not arrive in step, over a change of the tops\' delay: '
        f'computed from both recorded alone (after block), direct sound, 100–350 Hz. Lower is better. All three spots '
        f'want the tops earlier, while the hall lies within {round(hall_mean[1], 2) - round(hall_mean[2], 2):.2f} dB of '
        f'its best. The dips left of −4 ms are the cycle before.')
    best_after = delays['after']['rows'][-1][0]
    loss_marks = [(best_after, f'best, {8 + best_after:.2f} ms', 'end'), (0.0, 'as played, 8.00 ms', 'start')]
    bells = [bell_effect(trim1, now, step) for step in table_steps]
    hall_p1 = [hall_cross['P1'][step][0] for step in table_steps[1:]]
    venue_minus_hall = {
        spot: [-((cross[spot][step][0] - hall_cross[spot][step][0] + 180) % 360 - 180) / 360
               / (1000 * 2 ** (step / 6)) * 1000
               for step in table_steps[1:]
               if cross[spot][step][1] >= 0.5 and hall_cross[spot][step][1] >= 0.5]
        for spot in SPOTS}
    lag_p1 = stack_lag_ms('P1')
    lag_p3 = stack_lag_ms('P3')
    hall_text = (f'In the hall the same sets (<code>tops-final</code>, <code>subs-final</code>) read '
                 f'{degrees_text(min(hall_p1))} to {degrees_text(max(hall_p1))}° at P1 there, so the venue puts the '
                 f"tops {range_text(venue_minus_hall['P1'])} ms further behind at P1 and "
                 f"{range_text(venue_minus_hall['P3'])} ms at P3, where both are consistent. The stack's layout accounts "
                 f'for about {lag_p1[0]:.1f} to {lag_p1[1]:.1f} ms of it at P1 and {lag_p3[0]:.1f} to {lag_p3[1]:.1f} ms '
                 f'at P3: the tops stood 1.55 m out from the axis and 57 cm higher than in the hall, the Flexy in two '
                 f'blocks 1.09 m out (path lengths, against Flexy or SKRAM). P2 hears both tops and both Flexy blocks at '
                 f'other spacings, so its band phase is no single delay.')
    bell_text = (f'The ear trim lowers the tops by 3 dB and the subs there by {-max(db for db, _ in bells):.1f} to '
                 f'{-min(db for db, _ in bells):.1f} dB, and shifts the phase of the subs by '
                 f'{degrees_text(min(d for _, d in bells))} to {degrees_text(max(d for _, d in bells))}° (model); the '
                 f'table is from before it.')

    # Measured phase across both crossovers, each upper group against the lower one: the tops against the subs here,
    # the horn way of Tecnare 1 against its low way from the hall's way takes in the stack (none of single ways here)
    tops_subs = phase_spots('tops-after', 'subs-after', list(range(-20, -7)), gate=0.5)
    ways = phase_spots('tec-1-stack-hf', 'tec-1-stack-lf', list(range(2, 15)), gate=0.5, hall=True)
    tops_subs = both_contribute(tops_subs, reach['tops'], reach['subs'])
    ways_shown = both_contribute(ways, reach['high'], reach['low'])
    crossovers = {key: {**tops_subs[key], **ways_shown[key]} for key in ('P1', 'P2', 'P3', 'mean')}
    split = {spot: ways['raw'][spot][8][0] for spot in ('P1', 'P3')}
    crossover_caption = (
        'Measured phase across both crossovers: each upper group minus the lower one, 0° in phase. Around 185 Hz '
        'the tops against the subs here (<code>tops-after</code>, '
        '<code>subs-after</code>, before the ear trim like the table). Around 2510 Hz the high way of Tecnare 1 '
        "against its low way, from the hall's way takes in the stack (<code>tec-1-stack-hf</code>, "
        '<code>tec-1-stack-lf</code>, 2026-12-19; P2 stood left of the axis there, with M3, and P3 had M2) with the same DCX crossover, '
        'since Krampustek has no takes of '
        f"single ways; at 2.5 kHz the high way reads {degrees_text(split['P1'])}° at P1 and "
        f"{degrees_text(split['P3'])}° at P3, on the axis. Faint where the band's phase consistency stays below "
        f'0.5, as in the table; shown only where both groups lie within {ROLL_OFF_DB} dB of their maxima by their '
        'filters.'
    )

    def cross_cells(spot):
        cells = []
        for step in table_steps:
            angle, consistency, _ = cross[spot][step]
            cells.append(degrees_text(angle) if consistency >= 0.5 else '—')
        return ' / '.join(cells) + '°'

    equal_values = [value for value in equal.values() if value is not None]

    sections = {}
    sections['top'] = f'''<section class="band top" id="top">
<h1>Krampustek measurements</h1>
<p>Krampustek on 19 December 2026 at Gasthof Gut Staudham: the rig of the hall preset <code>2026-12-18-hall-tuned</code> with 12 Flexy and 2 SKRAM instead of
2 and 2. The subs stay at full, the tops follow them: +6 dB by measurement, then −3 dB and a 160 Hz cut on the subs by
ear with music. The centre top Tecnare 3 stays muted, since its horn way plays nothing.</p>
<p>In the charts a group plays between the corners of its high-pass and low-pass and draws faint outside them, where
its filters roll it off; an EQ cut only shows as a dip. The phase between two groups is drawn only where both lie
within {ROLL_OFF_DB} dB of their maxima. P1 to P3 are the <a href="krampustek-rig.html#mic-key">mic spots</a>.</p>
<table><thead><tr><th>Result</th><th>Value</th></tr></thead><tbody>
<tr><td>Subs ahead of the hall balance, 40–125 Hz, mean of the spots, hall preset</td><td>{minus(lead_before)} dB</td></tr>
<tr><td>The same with the tops +6 dB (<code>stack-after</code>, <code>stack-show</code>)</td><td>{minus(lead_after)} and {minus(lead_show)} dB</td></tr>
<tr><td>The same after the ear trim, tops +3 dB and the 161 Hz cut on the subs (<code>stack-ear</code>)</td><td>{minus(lead_ear)} dB</td></tr>
<tr><td>Tops at trim −14 against −20 plus 6 dB gain, 200 Hz–20 kHz (expected +12)</td><td>{minus(tops_low)} to {minus(tops_high)} dB</td></tr>
<tr><td>Centre against one Tecnare at the same drive, 160 Hz–1.6 kHz and 5–16 kHz</td><td>{minus(centre_low)} and {minus(centre_high)} dB</td></tr>
</tbody></table>
</section>'''

    sections['final-settings'] = f'''<section class="band" id="final-settings">
<h2>Final settings against the hall preset</h2>
<p>Everything not listed is as in <code>2026-12-18-hall-tuned</code>: sub gains 0 dB, SKRAM delay 302, tops delay 384,
Flexy inverted, crossovers 185 Hz on the 8x8 and 184 Hz and 2510 Hz on the DCX, all limiters, no room EQ.</p>
<table><thead><tr><th>Device</th><th>Setting</th><th>Hall preset</th><th>Now</th><th>Why</th><th>Decided by</th></tr></thead><tbody>
<tr><td>8x8</td><td>Out5/Out6 Top L/R gain</td><td>0 dB (raw 280)</td><td>+3 dB (raw 310)</td><td>The subs at full led the hall balance by {lead_before:.1f} dB. +6 dB first brought that to {lead_after:.1f} to {lead_show:.1f} dB; with music the tops were a bit too loud, so −3 dB.</td><td>Owner, +6 dB measured, −3 dB by ear</td></tr>
<tr><td>8x8</td><td>Out5/Out6 compressor</td><td>1:1.0, threshold 0 dB</td><td>Limit, threshold +20 dB</td><td>A gain other than 0 dB at 1:1.0 acts more strongly than set and adds a mirror image above 4 kHz; Limit at +20 dB never acts (<a href="measurements.html">Measurements</a>).</td><td>Rule</td></tr>
<tr><td>8x8</td><td>Out3 SKRAM and Out4 Flexy PEQ 4</td><td>flat</td><td>161 Hz, −4 dB, Q 1.0</td><td>With music the bass above 100 Hz was too loud. Measured, 160 Hz led the hall balance by {show_160:.1f} dB against {show_100_125:.1f} dB at 100 and 125 Hz. The same cut on both keeps their phase.</td><td>Owner by ear, frequency by measurement</td></tr>
<tr><td>8x8</td><td>In3/In4 mixer</td><td>muted</td><td>on</td><td>Music</td><td>Owner</td></tr>
<tr><td>8x8</td><td>Boot slot</td><td>U02 "MARK show base" active</td><td>U03 "Krampustek" stored and active</td><td>The 8x8 boots its last slot; after a power cut it brings back the show, not the MARK state.</td><td>Plan</td></tr>
<tr><td>DCX</td><td>Out1/Out2 and Out3/Out4 source</td><td>A and B</td><td>B and A</td><td>The tops stood mirrored: Out1/Out2 played the physically right top.</td><td>Owner</td></tr>
<tr><td>DCX</td><td>Sum input, Out5/Out6</td><td>Sum off, Out5/Out6 from A, muted</td><td>Sum A+B at −6 dB each, Out5/Out6 from Sum, muted</td><td>Centre top prepared: mono reaches it at the level of one side, never above. It stays muted until its horn way works and its level is set.</td><td>Owner</td></tr>
</tbody></table>
</section>'''

    sections['applied-filters'] = f'''<section class="band" id="applied-filters">
<h2>Applied filters</h2>
<p>What the 8x8 and the DCX apply to each speaker group in the final state (U03 "Krampustek", saved as
<code>8x8-trim2.bin</code> with <code>dcx-center-muted-2.json</code>), computed with the model of the
<a href="stack.html">Settings</a> page: crossovers, EQ, gains and polarity, electrical, without speakers and room. Top L and
Top R are identical, so each way of the tops is one line; the muted centre top is left out. A group plays between
the corners of its high-pass and low-pass, where these Linkwitz-Riley filters are 6 dB down: SKRAM up to
{plays['skram'][1]:.0f} Hz, Flexy {plays['flexy'][0]:.0f}–{plays['flexy'][1]:.0f} Hz, the low way of the tops
{plays['low'][0]:.0f}–{plays['low'][1]:.0f} Hz and their high way from {plays['high'][0]:.0f} Hz.</p>
{figure(response, 20, 20000, -30, 6, 6, response_caption, None, 'dB', GROUP_LEGEND, clip=True)}
{figure(phase, 20, 20000, -180, 180, 90, phase_caption, None, '°', GROUP_LEGEND, wrap=True)}
{figure(group_delay, 20, 20000, 0, 35, 5, group_delay_caption, None, 'ms', GROUP_LEGEND)}
{figure(phase_delayed, 20, 500, -180, 180, 90, phase_delayed_caption, None, '°', GROUP_LEGEND, wrap=True)}
<table><thead><tr><th>Group</th><th>Stage</th><th>High-pass</th><th>Low-pass</th><th>EQ</th><th>Gain</th><th>Delay</th><th>Polarity</th></tr></thead><tbody>
{filter_rows(now)}
</tbody></table>
</section>'''

    sections['balance'] = f'''<section class="band" id="balance">
<h2>Balance against the hall</h2>
<p>Each mic relative to its own 1–4 kHz mean, the venue minus the hall's <code>stack-final</code> spot by spot, so
0 dB is the hall balance. Above 0 the venue has more than the hall in that band. The venue's tops stood 3.1 m apart
and reached P1 and P3 0.2 to 0.4 ms apart, so their pair added only
{pair_text(venue_pair_gain['P1'], venue_pair_gain['P3'])} over one top at 1–4 kHz there, against
{pair_text(hall_pair_gain['P1'], hall_pair_gain['P3'])} in the hall: about {-reference_shift:.1f} dB of the lead in the mean of the spots is the
tops adding less at these spots, not more subs. The bands on this page's level charts are mean ± s over the takes of a
set, s the sample standard deviation (n − 1), for the mean of the spots that of its value per take; a difference of two
sets carries √(s₁² + s₂²).</p>
{figure(balance, 25, 20000, -10, 20, 5, f'The +6 dB on the tops lowered the whole sub range against the 1–4 kHz reference by {lead_before - lead_after:.1f} dB, as predicted. The ear trim then raised 25–80 Hz by {min(ear_low):.1f} to {max(ear_low):.1f} dB and changed 125–200 Hz by {minus(min(ear_high))} to {minus(max(ear_high))} dB against <code>stack-show</code>: the tops −3 dB lift everything below against the reference, the 161 Hz cut takes it back above 100 Hz.', (0, 'hall balance'))}
{figure(spots_series(stack_ear), 25, 20000, -15, 25, 5, f'Final measured state (<code>stack-ear</code>, after the ear trim), spot by spot. The spots differ by up to {spot_spread:.0f} dB in the sub range, which is the room; their mean steers.', (0, 'hall balance'))}
</section>'''

    sections['sub-groups'] = f'''<section class="band" id="sub-groups">
<h2>Sub groups</h2>
<p>Each group against the tops of its own session (venue <code>tops-before</code>, hall <code>tops-final</code>), venue
minus hall. Against the pair SKRAM gains {skram_gain:.1f} dB at 31.5–125 Hz and the 12 Flexy {flexy_gain:.1f} dB at
40–125 Hz. Against one top (<code>top-l</code>; <code>tec-1-solo</code> and <code>tec-2-solo</code>) both lie
{-reference_shift:.1f} dB lower in the mean of the spots, since the venue's pair added less (Balance against the hall):
SKRAM gains about {skram_gain + reference_shift:.1f} dB from room and stack (here upright with both mouths down, in the
hall on their sides with the mouths together), and the 12 Flexy add about {flexy_gain + reference_shift:.1f} dB,
between the 7.8 dB of a power sum and the 15.6 dB that six times the boxes give coherently.</p>
{figure(groups, 25, 200, -10, 30, 5, f"Both groups stay at full by the owner's choice. <code>flexy-before-r2</code> is left out (a thump at 20–25 Hz). "
f"Faint where a group rolls off: SKRAM {roll_off_text(now, plays['skram'])}, Flexy {roll_off_text(now, plays['flexy'])}.", (0, 'hall'))}
{figure(spots_series(both_contribute(sub_phase, reach['skram'], reach['flexy'])), 31.5, 180, -180, 180, 90, sub_phase_caption, (0, 'in phase'), '°', wrap=True)}
<table><thead><tr><th>SKRAM against Flexy, 40–160 Hz (<code>pair_align.py</code>)</th><th>P1</th><th>P2</th><th>P3</th></tr></thead><tbody>
<tr><td>Sum below the power sum now</td><td>0.84 dB</td><td>0.40 dB</td><td>0.48 dB</td></tr>
<tr><td>Best SKRAM delay change, same polarity</td><td>+0.15 ms, 0.01 dB better</td><td>+0.15 ms, 0.00 dB</td><td>+0.75 ms, 0.13 dB</td></tr>
<tr><td>Best with SKRAM inverted</td><td>−4.05 ms, 0.12 dB better</td><td>−4.45 ms, 0.24 dB better</td><td>−12.2 ms, worse</td></tr>
</tbody></table>
<p>The hall alignment stays: the best candidate gains 0.24 dB at one spot, and the spots disagree.</p>
</section>'''

    sections['tops'] = f'''<section class="band" id="tops">
<h2>Tops</h2>
{figure(roll_off_marks(spots_series(tops), plays['tops']), 200, 20000, 4, 16, 2, f'Tops at trim −14 with +6 dB gain against trim −20 with 0 dB, absolute. The mean of the spots rises by {minus(tops_low)} to {minus(tops_high)} dB in every band, so no limiter acted. Below 200 Hz the tops roll off (DCX high-pass 184 Hz).', (12, 'expected +12 dB'))}
<table><thead><tr><th>Crossover, after block (<code>sum_check.py stack-after subs-after tops-after</code>, band phase from the same WAVs)</th><th>P1</th><th>P2</th><th>P3</th></tr></thead><tbody>
<tr><td>Largest gap measured against the complex sum</td><td>0.94 dB at 200 Hz</td><td>1.14 dB</td><td>1.28 dB at 80 Hz, 8 of 25 bins coherent</td></tr>
<tr><td>160 Hz measured against the power sum</td><td>−0.7 dB</td><td>−1.2 dB</td><td>no coherent bins</td></tr>
<tr><td>200 Hz measured against the power sum</td><td>+2.0 dB</td><td>+1.0 dB</td><td>+2.1 dB, 1 of 63 bins</td></tr>
<tr><td>250 Hz measured against the power sum</td><td>−0.3 dB</td><td>−1.6 dB</td><td>+1.0 dB, 4 of 79 bins</td></tr>
<tr><td>Tops and subs at equal level, show gains</td>{''.join(f'<td>{equal[spot]:.0f} Hz</td>' if equal[spot] else '<td>—</td>' for spot in SPOTS)}</tr>
<tr><td>Phase of the tops against the subs at {table_names}; — where the band's phase consistency is below 0.5</td>{''.join(f'<td>{cross_cells(spot)}</td>' for spot in SPOTS)}</tr>
</tbody></table>
<p>Subs and tops add as modelled. With 12 Flexy they reach equal level at about {min(equal_values):.0f} to
{max(equal_values):.0f} Hz instead of near the 185 Hz crossover. Where the phase is consistent, {behind_text}.
{hall_text} The stack adds about like a power sum there instead of in phase. {bell_text}</p>
<p>{delay_text}</p>
{delay_table}
{figure(loss_lines, -7, 3, 0, 4, 1, loss_caption, unit='dB loss', names={'mean': SPOT_NAMES['mean']}, axis=DELAY, clip=True, marks=loss_marks)}
{figure(spots_series(crossovers), 80, 6300, -180, 180, 90, crossover_caption, (0, 'in phase'), '°', wrap=True, gap=1.5)}
</section>'''

    arrivals = ''.join(
        f'<tr><td>{SPOT_NAMES[spot].split(",")[0]}</td><td>{delay("tops-after", channel):.2f} ms</td>'
        f'<td>{delay("top-l", channel):.2f} ms</td><td>{delay("center-2", channel):.2f} ms</td>'
        f'<td>{minus(rms("top-l", channel))[1:] if rms("top-l", channel) >= 0 else minus(rms("top-l", channel))}</td>'
        f'<td>{minus(rms("center-2", channel))}</td></tr>'
        for spot, (channel, _) in SPOTS.items()
    )
    sections['centre-top'] = f'''<section class="band" id="centre-top">
<h2>Centre top</h2>
<p>Tecnare 3 on DCX Out5/Out6 through the GISEN M60D, fed from the Sum of A and B at −6 dB each, so it gets the drive
of one side for the mono test signal. Measured alone against one Tecnare alone (<code>top-l</code>, DCX Out1/Out2,
which played the physically right top).</p>
{figure(roll_off_marks(spots_series(centre), plays['tops']), 125, 20000, -45, 15, 5, f"Centre minus one Tecnare at the same drive, absolute. The low way is about 10 dB louder, probably the higher gain of the M60D, whose knobs stood fully up like those of the TIP10000q; from 5 kHz up only the noise floor remains, so the horn way plays nothing. Faint below {plays['tops'][0]:.0f} Hz, "
f"where the filters of the tops, the same on DCX Out5 and Out6, roll off. The retake after the owner's check (<code>center-2</code>) shows the same.", (0, 'one Tecnare'))}
<table><thead><tr><th>Spot</th><th>Arrival, both tops</th><th>One Tecnare</th><th>Centre</th><th>RMS one Tecnare, dBFS</th><th>RMS centre, dBFS</th></tr></thead><tbody>
{arrivals}
</tbody></table>
<p>Its low way reached P1 0.26 ms after the first side top, although the centre stood about 20 cm nearer to P1 than
either side top, so its path lags by about 0.8 to 0.9 ms, cause open (the M60D or the self-build's low way); its
delay is decided once the horn way plays. Its output gain, polarity and limiter
are stereo-linked with Out1–Out4 on the DCX; only mute, name and source are free. Before it plays: the horn way must
work, and its level must come down by about 10 dB, either at the M60D or on the DCX with the stereo link off and gain
and limiter of Out5/Out6 lowered together.</p>
</section>'''

    rows = ''.join([
        set_row('silence-before', '—', 'noise floor'),
        set_row('skram-before', 'Out3', 'hall preset'),
        set_row('flexy-before', 'Out4', 'r2 left out: thump'),
        set_row('subs-before', 'Out3, Out4', ''),
        set_row('tops-before', 'Out5, Out6', ''),
        set_row('stack-before', 'all', 'hall preset'),
        set_row('silence-after', '—', 'noise floor'),
        set_row('subs-after', 'Out3, Out4', 'tops +6 dB from here on'),
        set_row('tops-after', 'Out5, Out6', ''),
        set_row('stack-after', 'all', ''),
        set_row('top-l', 'Out5, Out6', 'DCX Out1/Out2 only'),
        set_row('center', 'Out5, Out6', 'DCX Out5/Out6 only'),
        set_row('center-2', 'Out5, Out6', 'retake after the owner\'s check'),
        set_row('stack-show', 'all', 'L/R source swap, centre muted'),
        set_row('stack-ear', 'all', 'after the ear trim: tops +3 dB, 161 Hz cut on the subs'),
    ])
    sections['takes'] = f'''<section class="band" id="takes">
<h2>Takes and method</h2>
<p>Pink noise from the 8x8 on the played outputs, Out7 as the reference into UMC input 6, three mics: M1 ECM8000 at P1
(5 m, 1.60 m high), M2 ECM8000 at P2 (5 m, right of the axis, 1.30 m high), M3 Superlux ECM999 at P3 (9 m). By the two
tops' own arrivals at 340 m/s P1 stood ca. 4.95 m out and 9 to 22 cm left of the axis, P2 ca. 4.9 m out at 26 to 27°
right, P3 ca. 9.0 m out (venue log, 2026-12-22). The wall ahead stood ca. 12.9 m from the stack and the
ceiling hung ca. 3.9 m high, both by their echoes in these takes (<code>tools/event/krampustek_room.py</code>). The left
wall stood ca. 0.6 m beside the stack, the room was ca. 13.4 m wide, and a railing with two passages crossed its middle
between P1 and P3 (<a href="krampustek-rig.html#room">plan of the room</a>). IN2 and
IN3 use the hall's mic match (<code>files/calibration/match-r1-in2.txt</code>, <code>-in3.txt</code>). The room's
reverb kept the coherence at 0.6 to 0.8, so the transfer gates of <code>take-ways.sh</code> refused every set; the
analysis uses third-octave band levels instead, which repeat within 1 dB except at 31.5 Hz and 20 kHz
(<code>tools/event/band_levels.py</code>). Every amplifier's gain knobs stood fully up (owner, 2026-12-22). Per dB
of drive against the hall, one Tecnare read {spread_text(tops_match)} at 1–4 kHz; two SKRAM read
{spread_text(skram_match)} at 50–100 Hz. So the amplifier gains matched the hall's within the scatter of the
rooms, and the comparisons with the hall stand.</p>
<table><thead><tr><th>Set</th><th>8x8 outputs played</th><th>Output gain while playing, dB</th><th>Takes</th><th>Note</th></tr></thead><tbody>
{rows}
</tbody></table>
<h3>Rehearsal in the hall, 2026-12-18</h3>
<p>The wizard of the event runbook as timed the day before, as the setup budget for the event.</p>
<table><thead><tr><th>Step</th><th>Start</th><th>End</th><th>Minutes</th><th>Note</th></tr></thead><tbody>
<tr><td>Restore the show base</td><td>–</td><td>–</td><td>0</td><td>the board already held the pair (lines 4 and 5 of the pre-event check)</td></tr>
<tr><td>Pre-event check</td><td>16:52</td><td>16:52</td><td>0.1</td><td>4 s, passed</td></tr>
<tr><td>Mic check</td><td>–</td><td>–</td><td>–</td><td>not rehearsed, it needs hands at the mics</td></tr>
<tr><td>Mic matching</td><td>–</td><td>–</td><td>–</td><td>not rehearsed, the hall's <code>match-r1</code> files were used</td></tr>
<tr><td><code>tune start</code> and <code>check</code></td><td>16:54:38</td><td>16:55:30</td><td>0.9</td><td>52 s in run 2; run 1 refused, run 2 passed</td></tr>
<tr><td><code>system</code></td><td>16:56:48</td><td>16:57:02</td><td>0.2</td><td>13 s in run 2</td></tr>
<tr><td><code>apply</code> and <code>verify system</code></td><td>16:57:25</td><td>16:57:43</td><td>0.3</td><td>15 s in run 2; 250 Hz missed in both</td></tr>
<tr><td><code>revert</code> and <code>discard</code></td><td>16:57:52</td><td>16:57:55</td><td>0.1</td><td>then the pre-event check passed again</td></tr>
<tr><td>Total</td><td>16:52</td><td>16:58</td><td>6</td><td>ca. 1.5 minutes of it played or wrote; mic check, matching and sub level come on top</td></tr>
</tbody></table>
</section>'''

    def band_text(hz):
        return re.sub(r'(\d)(k?Hz)', r'\1 \2', stack_ear['P1'][hz][0])

    eq_cut_pass, eq_near_cuts, eq_near_boosts = [], [], []
    for hz in sorted(stack_ear['mean']):
        if not band_levels.in_range(hz, 200, 20000):
            continue
        values = [stack_ear[spot][hz][1] for spot in SPOTS]
        if all(value >= 2 for value in values):
            eq_cut_pass.append(band_text(hz))
        elif sum(value >= 2 for value in values) >= 2:
            eq_near_cuts.append(band_text(hz))
        if sum(value <= -2 for value in values) >= 2:
            eq_near_boosts.append(band_text(hz))
    sub_cut_pass = [band_text(hz) for hz in sorted(stack_ear['mean'])
                    if band_levels.in_range(hz, 40, 160) and all(stack_ear[spot][hz][1] >= 2 for spot in SPOTS)]
    eq_cut_text = (f'{", ".join(eq_cut_pass)} at all three spots' if eq_cut_pass else 'No band at all three spots')
    if eq_near_cuts:
        eq_cut_text += f'; two of three at {", ".join(eq_near_cuts)}'
    eq_boost_text = f'Two of three spots ≤ −2 dB at {", ".join(eq_near_boosts)}' if eq_near_boosts else 'None'
    sub_pass_text = f'; {", ".join(sub_cut_pass)} passes the cut gate at all three spots' if sub_cut_pass else ''
    # Tecnare treble: one top alone against each hall top alone, and the pair against one top at the venue
    treble_ref = (800.0, 2000.0)
    single_top = levels(VENUE, 'top-l', ref=treble_ref)
    treble_by_spot = {spot: [] for spot in SPOTS}
    treble_mid = []
    hall_rise_p1 = []
    for hall_set in ('tec-1-solo', 'tec-2-solo'):
        hall_top = levels(HALL, hall_set, ref=treble_ref)
        hall_rise_p1 += [db for hz, (_, db, *_) in hall_top[SPOTS['P1'][1]].items()
                         if band_levels.in_range(hz, 6300, 8000)]
        against = by_spot(single_top, hall_top, hall=True)
        for spot in SPOTS:
            for hz, (_, db, *_) in against[spot].items():
                if band_levels.in_range(hz, 6300, 8000):
                    treble_by_spot[spot].append(db)
                elif band_levels.in_range(hz, 2000, 5000):
                    treble_mid.append(db)
    treble_high = [db for values in treble_by_spot.values() for db in values]
    venue_rise_p1 = [db for hz, (_, db, *_) in single_top[SPOTS['P1'][0]].items()
                     if band_levels.in_range(hz, 6300, 8000)]
    pair_over_one = by_spot(levels(VENUE, 'tops-after', absolute=True), levels(VENUE, 'top-l', absolute=True),
                            hall=False)
    pair_treble = [db for spot in SPOTS for hz, (_, db, *_) in pair_over_one[spot].items()
                   if band_levels.in_range(hz, 6300, 8000)]
    direct = {}
    for spot, (venue_input, hall_input) in SPOTS.items():
        venue_direct = direct_treble(VENUE, 'top-l', venue_input)
        direct[spot] = []
        for hall_set in ('tec-1-solo', 'tec-2-solo'):
            hall_direct = direct_treble(HALL, hall_set, hall_input)
            direct[spot].append({hz: venue_direct[hz] - hall_direct[hz] for hz in venue_direct})

    def direct_range(spot, bands):
        values = [difference[hz] for difference in direct[spot] for hz in bands]
        return f'{minus(min(values))} to {minus(max(values))}'

    not_applied = [
        (f'Tops {early_ms[0]:.2f} to {early_ms[1]:.2f} ms earlier, 8x8 Out5/Out6 384 → {early_samples[0]} to '
         f'{early_samples[1]} samples',
         f'Band phase of the after block: {behind_text}; the hall read {degrees_text(min(hall_p1))} to '
         f'{degrees_text(max(hall_p1))}° at P1 there, and the venue stack\'s layout accounts for about '
         f'{lag_p1[0]:.1f} to {lag_p1[1]:.1f} ms of the lag at P1; the stack adds about like a power sum at 250 Hz (−1.6 to '
         f'+1.0 dB); the sum loss of the direct sound is lowest there on both blocks',
         'At 250 Hz ' + ', '.join(f'{minus(min(gains))} to {minus(max(gains))} dB at {spot}'
                                  for spot, gains in delay_gains.items()),
         'The evening\'s analysis reached the delay only after the tuning, and the mics were away before a test take',
         'Next event: the <a href="event-runbook.html#delay-check">delay check</a> before the wizard, then a stack take '
         'at the new delay; the delay belongs to the stack layout, not to the preset pair'),
        ('Centre top, horn way',
         f'5–16 kHz {minus(centre_high)} dB against one Tecnare at the same drive, the noise floor; the retake shows '
         f'the same',
         'The centre plays its whole range',
         'Hardware: drivers, M60D channel or cable',
         'Check them, then measure the centre alone again'),
        ('Centre top, level −10 dB',
         f'Low way 160 Hz–1.6 kHz {minus(centre_low)} dB against one Tecnare at the same drive',
         'The centre at the level of one side',
         'Muted while its horn way is silent; DCX gain, polarity and limiter of Out5/Out6 are stereo-linked',
         'M60D gain −10 dB, or DCX stereo link off and Out5/Out6 gain and limiter −10 dB'),
        ('SKRAM delay or polarity',
         f'<code>pair_align.py</code>: the best same-polarity change gains 0.00 to 0.13 dB, SKRAM inverted gains 0.12 '
         f'and 0.24 dB at P1 and P2 and loses at P3; band phase: a perfect match would add at most '
         f'{max(sub_possible):.1f} dB',
         'At most 0.24 dB with a delay',
         'The spots disagree, and the gain stays below the 1 dB repeatability',
         '—'),
        ('Room EQ cut above 200 Hz',
         f'{eq_cut_text} (<code>stack-ear</code> against the hall balance, gate ≥ 2 dB)',
         '—',
         'Gate missed' if not eq_cut_pass else 'Not decided yet',
         '—'),
        ('Room EQ boost', eq_boost_text, '—',
         'Gate missed; the session plan also allowed cuts only, while the Auto EQ allows up to 3 dB of boost', '—'),
        ('Tecnare treble boost, 6.3–8 kHz',
         f'One top alone (<code>top-l</code>) {minus(min(treble_high))} to {minus(max(treble_high))} dB against '
         f'each hall top alone (<code>tec-1-solo</code>, <code>tec-2-solo</code>), least at P2 '
         f'({minus(min(treble_by_spot["P2"]))} to {minus(max(treble_by_spot["P2"]))} dB); 2–5 kHz '
         f'{minus(min(treble_mid))} to {minus(max(treble_mid))} dB (0.8–2 kHz reference); at equal drive the pair '
         f'lies {minus(min(pair_treble))} to {minus(max(pair_treble))} dB above one top there, as two equal tops do',
         f"About {-sum(treble_high) / len(treble_high):.1f} dB more at 6.3–8 kHz on average, the hall's treble",
         f'Cause open: at P1 each hall top rose {minus(min(hall_rise_p1))} to {minus(max(hall_rise_p1))} dB at '
         f'6.3–8 kHz over 0.8–2 kHz, the venue top {minus(min(venue_rise_p1))} to {minus(max(venue_rise_p1))} dB; '
         'air cannot account for that over 5 m. The direct sound alone (1 ms before to 2.5 ms after the arrival, '
         f"2.5–4 kHz reference) shows it too, so it is no room reverb: P1 {direct_range('P1', (6300,))} dB at 6.3 kHz "
         f"and {direct_range('P1', (8000,))} dB at 8 kHz, P3 {direct_range('P3', (5000, 6300, 8000))} dB at 5–8 kHz, "
         f"P2 {direct_range('P2', (6300, 8000))} dB. As built the right top stood 1.55 m right of the axis with its HF "
         'plugs at about 199 and 228 cm, 3 to 11° above the mics; in the hall they stood around the mics\' height '
         '(142 and 171 against 160). Two plugs 29 cm apart cancel near 6 kHz about 5° below them (P1 at 5.7°) and '
         'add at 6.25 kHz at P2 (10.6°), which fits P1 and P2 but not P3 (hypothesis); tilt and capsule '
         'directions were not logged',
         'Next session: each top alone at 1 m on the horn axis at the height of its HF plugs and once about 5° '
         'below, then aim, high-way level or a bell, checked by ear'),
        ('Sub range back to the hall balance',
         f'40–125 Hz {minus(lead_ear)} dB above the hall balance{sub_pass_text}',
         'Hall balance',
         "Owner's choice: subs at full, the tops by ear",
         '—'),
    ]
    next_rows = ''.join(f'<tr><td>{correction}</td><td>{expected}</td><td>{step}</td></tr>'
                        for correction, _, expected, _, step in not_applied)
    next_details = ''.join(f'<details><summary>{correction}</summary><p><strong>Basis.</strong> {basis}.</p>'
                           f'<p><strong>Not applied because.</strong> {reason}.</p></details>'
                           for correction, basis, _, reason, _ in not_applied)
    sections['next-steps'] = f'''<section class="band" id="next-steps">
<h2>Next steps</h2>
<p>Corrections that the analysis after the ear trim suggests or checked; none was written. The open ones are filed in
<code>TODO.md</code>.</p>
<table><thead><tr><th>Correction</th><th>Expected</th><th>Next step</th></tr></thead><tbody>
{next_rows}
</tbody></table>
<p>One tool needs work too: <code>take-ways.sh</code> writes <code>dcx-before-&lt;set&gt;.json</code> without checking
for an existing file, and its header shows the default trim when a later <code>--trim</code> wins.</p>
<h3>Basis, and why not applied</h3>
<p>The room EQ gate of the session plan: a band gets a correction only where it lies at least 2 dB from the hall
balance in the same direction at all three spots, since a deviation at one or two spots is the room at those spots,
and an EQ would make the others worse; 2 dB stays above the 1 dB repeatability of the takes.</p>
{next_details}
</section>'''

    page = f'''<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Krampustek measurements</title>
<!-- Generated from the takes in {VENUE} and {HALL} by tools/event/krampustek_page.py; band levels via tools/event/band_levels.py. -->
<link rel="stylesheet" href="docs.css">
<style>
:root{{--s1:light-dark(#257de0,#338ced);--s2:light-dark(#f47230,#e76624);--s3:light-dark(#00b894,#00a888);
--p1:light-dark(#6a4ce2,#8f76ff);--p2:light-dark(#d63a7d,#e0568f);--p3:light-dark(#b87a00,#c98a14)}}
.legend .sw.dashed{{border-top:3px dashed var(--c)}}.legend .sw.dotted{{border-top:3px dotted var(--c)}}
.legend .sw.bold{{border-top-width:5px}}.legend .sw.faint{{opacity:.35}}
figure{{margin:16px 0 28px}}details{{margin-top:8px}}td,th{{vertical-align:top}}
</style>
</head>
<body class="sdwa5-rig" lang="en">
{stacked(chr(10).join(in_order(sections)))}
</body>
</html>
'''
    with open(out, 'w', encoding='utf-8') as handle:
        handle.write(page)
    print(f'{out}: {page.count(chr(10))} lines')


if __name__ == '__main__':
    main()
