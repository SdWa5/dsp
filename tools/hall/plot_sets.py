"""Plot hall take sets against each other, one panel per mic and one row per group of sets, as a PNG.

Usage:
    python3 -I tools/hall/plot_sets.py <out.png> --title <title> [--dir <take dir>] [--split <Hz>]
        [--low <Hz>] [--high <Hz>]
        --row '<row title>|<M1 title>|<M2 title>|<M3 title>' '<label>=<set>[~<set>][@dashed][@gate<ms>]' ...
        [--row ...]

A set is <set>-r1 … -rN.wav in the take directory, or a single <set>.wav. Each line is the set's transfer per mic
(alignment.set_transfer: complex mean over the repeats against the IN6 reference), with the M2/M3 match
calibration of take 0 subtracted, so a different drive or chain between sets of one panel does not cancel: sets
compare within a panel only when they ran on the same chain. Magnitude is power-averaged with the variable
fractional-octave smoothing of the Resolution check (docs/measurements.md): 1/24 octave up to 100 Hz, 1/6 at
1 kHz, 1/3 from 10 kHz, widths interpolated in log frequency, on 1/48-octave points.

`<set>~<other>` draws the smoothed level of the first set minus the second at the same mic, so the calibration
cancels; a panel of differences only is centred on 0 dB. `@gate<ms>` keeps only the direct sound: the impulse
response of each set is gated (alignment.gated) from 3 ms before the first set's peak to <ms> milliseconds after
it, so the finest detail is about 1000/(<ms> + 3) Hz and `--low` should sit above it.

A label keeps its colour in every row (the categorical slots of the hall charts, in order of first appearance),
and every line is named at its right end, since three of the four slots sit below 3:1 on white. `@dashed` draws a
set dashed, for a line that would hide under another. `--split` draws a grey line at a crossover.
"""

import argparse
import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402

import matplotlib  # noqa: E402

matplotlib.use("Agg")
import matplotlib.pyplot as plt  # noqa: E402
import matplotlib.ticker  # noqa: E402

DEFAULT_DIR = Path(__file__).resolve().parents[2] / "files" / "measurements" / "2026-12-16-egitlweg-6-hall"
SLOTS = ["#257de0", "#f47230", "#00b894", "#f2a600", "#ee7fac", "#008a17", "#6a4ce2", "#ec4647"]
TEXT = "#191919"
TEXT_SECONDARY = "#666666"
GRID = "#e6e6e6"
SPINE = "#cccccc"
SPAN_DB = 30.0
POINTS_PER_OCTAVE = 48
WIDTH_KNOTS_HZ = (100.0, 1000.0, 10000.0)
WIDTH_KNOTS_OCTAVES = (1 / 24, 1 / 6, 1 / 3)
TICKS_HZ = (20, 50, 100, 200, 500, 1000, 2000, 5000, 10000, 20000)
GATE_LEAD_MS = 3.0  # alignment.gate_start opens the gate this long before the peak


def take_paths(directory, name):
    """The repeats of a set, or its single WAV; stops the script when neither exists."""
    repeats = sorted(Path(directory).glob(f"{name}-r[0-9].wav"))
    if repeats:
        return repeats
    single = Path(directory, f"{name}.wav")
    if single.exists():
        return [single]
    raise SystemExit(f"STOP: no takes {name}-r*.wav or {name}.wav in {directory}")


def smoothing_width(hz):
    """Smoothing width in octaves at hz, interpolated in log frequency between the knots and held beyond them."""
    return float(np.interp(np.log10(hz), np.log10(WIDTH_KNOTS_HZ), WIDTH_KNOTS_OCTAVES))


def smoothed_db(freqs, transfer, low, high):
    """Frequencies on 1/48-octave points from low to high and the smoothed transfer level there, in dB."""
    octaves = np.log2(high / low)
    points = low * 2 ** (np.arange(int(octaves * POINTS_PER_OCTAVE) + 1) / POINTS_PER_OCTAVE)
    power = np.abs(transfer) ** 2
    levels = []
    for hz in points:
        half = smoothing_width(hz) / 2
        in_band = (freqs >= hz * 2 ** -half) & (freqs <= hz * 2 ** half)
        if not in_band.any():
            in_band = np.abs(freqs - hz) == np.abs(freqs - hz).min()
        levels.append(10 * np.log10(power[in_band].mean() + 1e-20))
    return points, np.array(levels)


def mic_curve(directory, name, mic, calibration, low, high, minus=None, gate_ms=0.0):
    """The calibrated, smoothed level of one set at one mic, or its difference to the set minus, in dB.

    With gate_ms, both transfers keep only the impulse response from 3 ms before the first set's peak to gate_ms
    after it. A difference skips the calibration, which is the same for both sets at one mic.
    """
    freqs, transfer, _ = al.set_transfer([str(path) for path in take_paths(directory, name)], mic)
    other = None
    if minus:
        _, other, _ = al.set_transfer([str(path) for path in take_paths(directory, minus)], mic)
    if gate_ms:
        start = al.gate_start(np.fft.irfft(transfer))
        transfer = al.gated(transfer, start, GATE_LEAD_MS + gate_ms)
        if other is not None:
            other = al.gated(other, start, GATE_LEAD_MS + gate_ms)
    points, levels = smoothed_db(freqs, transfer, low, high)
    if other is not None:
        return points, levels - smoothed_db(freqs, other, low, high)[1]
    corrections = np.array([al.correction(calibration, mic, hz) for hz in points])
    return points, levels - corrections


def parse_series(spec):
    """'<label>=<set>[~<set>][@dashed][@gate<ms>]' as (label, set, set to subtract or None, dashed, gate ms)."""
    if "=" not in spec:
        raise SystemExit(f"STOP: series '{spec}' needs <label>=<set>")
    label, rest = spec.rsplit("=", 1)
    sets, *flags = rest.split("@")
    name, _, minus = sets.partition("~")
    dashed = False
    gate_ms = 0.0
    for flag in flags:
        if flag == "dashed":
            dashed = True
        elif flag.startswith("gate"):
            try:
                gate_ms = float(flag.removeprefix("gate"))
            except ValueError:
                raise SystemExit(f"STOP: series '{spec}': @gate needs milliseconds, as @gate3") from None
            if gate_ms <= 0:
                raise SystemExit(f"STOP: series '{spec}': @gate needs a positive length")
        else:
            raise SystemExit(f"STOP: series '{spec}': unknown flag @{flag}")
    if not name or (sets.count("~") and not minus):
        raise SystemExit(f"STOP: series '{spec}' needs a set on both sides of ~")
    return label, name, minus or None, dashed, gate_ms


def parse_rows(rows):
    """Each --row as (row title, [three mic titles], [series])."""
    parsed = []
    for row in rows:
        titles = row[0].split("|")
        if len(titles) != 1 + len(al.MICS):
            raise SystemExit(f"STOP: row title '{row[0]}' needs <row>|<M1>|<M2>|<M3>")
        if len(row) < 2:
            raise SystemExit(f"STOP: row '{titles[0]}' has no series")
        parsed.append((titles[0], titles[1:], [parse_series(spec) for spec in row[1:]]))
    return parsed


def colours(rows):
    """One categorical slot per label, in order of first appearance."""
    assigned = {}
    for _, _, series in rows:
        for label, *_ in series:
            if label not in assigned:
                if len(assigned) == len(SLOTS):
                    raise SystemExit("STOP: more labels than categorical slots")
                assigned[label] = SLOTS[len(assigned)]
    return assigned


def spread(values, gap):
    """Label heights pushed apart to at least gap, keeping their order."""
    order = np.argsort(values)
    placed = np.array(values, dtype=float)
    for position in range(1, len(order)):
        below, here = order[position - 1], order[position]
        placed[here] = max(placed[here], placed[below] + gap)
    return placed


def difference_bound(curves):
    """Half the y span of a panel of differences: the largest deviation rounded up to 3 dB, at least 6 dB."""
    largest = max(np.abs(levels).max() for _, _, levels, _, _ in curves)
    return max(6.0, 3.0 * np.ceil(largest / 3.0))


def draw_panel(axis, curves, title, split, low, high, differences=False):
    """Lines, end labels, split marker and axis styling of one panel; differences are centred on 0 dB."""
    if differences:
        bound = difference_bound(curves)
        axis.set_ylim(-bound, bound)
        axis.axhline(0, color=SPINE, linewidth=1, zorder=0)
        span, label_y = 2 * bound, bound * 0.88
    else:
        top = max(levels.max() for _, _, levels, _, _ in curves)
        axis.set_ylim(top - SPAN_DB + 3, top + 3)
        span, label_y = SPAN_DB, top + 1.8
    if split:
        axis.axvline(split, color=SPINE, linewidth=1, zorder=0)
        axis.text(split * 1.04, label_y, f"split {split / 1000:g} kHz", color=TEXT_SECONDARY, fontsize=8)
    for label, points, levels, colour, dashed in curves:
        axis.semilogx(points, levels, color=colour, linewidth=2, linestyle=(0, (5, 3)) if dashed else "-")
    ends = [levels[-1] for _, _, levels, _, _ in curves]
    heights = spread(ends, span * 0.055)
    for (label, _, _, colour, _), end, height in zip(curves, ends, heights):
        axis.annotate(label, xy=(high, end), xytext=(high * 1.08, height), color=TEXT, fontsize=8,
                      va="center", annotation_clip=False,
                      arrowprops=dict(arrowstyle="-", color=colour, linewidth=1, shrinkA=0, shrinkB=0))
    axis.set_xlim(low, high)
    ticks = [hz for hz in TICKS_HZ if low <= hz <= high]
    axis.set_xticks(ticks, [f"{hz / 1000:g}k" if hz >= 1000 else f"{hz:g}" for hz in ticks])
    axis.xaxis.set_minor_formatter(matplotlib.ticker.NullFormatter())
    axis.set_title(title, color=TEXT, fontsize=10, loc="left")
    axis.grid(True, which="major", color=GRID, linewidth=0.8)
    axis.grid(True, which="minor", color=GRID, linewidth=0.4)
    axis.tick_params(colors=TEXT_SECONDARY, labelsize=8)
    for spine in axis.spines.values():
        spine.set_color(SPINE)


def plot(arguments):
    rows = parse_rows(arguments.row)
    palette = colours(rows)
    calibration = al.load_calibration()
    figure, axes = plt.subplots(len(rows), len(al.MICS), figsize=(6.2 * len(al.MICS), 4.4 * len(rows)),
                                dpi=130, squeeze=False)
    for row_index, (row_title, mic_titles, series) in enumerate(rows):
        differences = all(minus for _, _, minus, _, _ in series)
        for mic in al.MICS:
            curves = []
            for label, name, minus, dashed, gate_ms in series:
                points, levels = mic_curve(arguments.dir, name, mic, calibration, arguments.low, arguments.high,
                                           minus=minus, gate_ms=gate_ms)
                curves.append((label, points, levels, palette[label], dashed))
            axis = axes[row_index][mic]
            draw_panel(axis, curves, f"{row_title}: {mic_titles[mic]}", arguments.split, arguments.low,
                       arguments.high, differences=differences)
            if mic == 0:
                ylabel = "dB, first set minus second" if differences else "dB re reference, M2/M3 matched to M1"
                axis.set_ylabel(ylabel, color=TEXT, fontsize=8)
            if row_index == len(rows) - 1:
                axis.set_xlabel("Frequency (Hz)", color=TEXT, fontsize=8)
    handles = [plt.Line2D([], [], color=colour, linewidth=2) for colour in palette.values()]
    figure.legend(handles, list(palette), loc="upper left", ncol=len(palette), frameon=False, fontsize=9,
                  bbox_to_anchor=(0.01, 0.955))
    figure.suptitle(arguments.title, x=0.01, ha="left", color=TEXT, fontsize=12)
    figure.tight_layout(rect=(0, 0, 0.94, 0.93), w_pad=6)
    figure.savefig(arguments.out)
    print(f"wrote {arguments.out}: {len(rows)} rows, {len(palette)} labels")


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("out")
    parser.add_argument("--title", required=True)
    parser.add_argument("--dir", default=str(DEFAULT_DIR))
    parser.add_argument("--split", type=float, default=0.0, help="crossover to mark, Hz")
    parser.add_argument("--low", type=float, default=100.0)
    parser.add_argument("--high", type=float, default=20000.0)
    parser.add_argument("--row", action="append", nargs="+", required=True)
    plot(parser.parse_args())


if __name__ == "__main__":
    main()
