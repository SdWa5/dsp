#!/usr/bin/env python3
"""Parameter checks of the hall show base `2026-12-18-hall-tuned`: measured variant sets beside a computed sweep.

A filter on one output is linear, so a variant of it is the measured part times the ratio of the new filter to the
old one; the measured variant sets verify the computation. The sets of 2026-12-18 evening, all 3 × 20 s against
input 6, calibrated with the match-r1 files:

  tops-eq   tops cut at 396.9 Hz, Q 0.90: tops-now (−6 dB) and stack-now as measured, tops-eq4 and tops-eq8 as
            variants; the sweep runs −10 … 0 dB in 1 dB steps. The stack is stack-now − tops-now + the tops variant.
            Figure: the low-mid balance of the stack, mean 315–630 Hz minus mean 1–4 kHz, per mic.
  flexy-hpf Flexy high-pass (8x8 LR24): flexy-now (35.1 Hz) and subs-now as measured, subs-hpf30 and subs-hpf40 as
            variants; the sweep runs over the 8x8 grid 19.6875 · 2^(i/30) Hz, i = 12 … 36. The pair is
            subs-now − flexy-now + the Flexy variant. Figure: the pair's levels at 25, 31.5, 40 and 50 Hz.

Usage: python3 -I tools/hall/param_checks.py <take dir> tops-eq|flexy-hpf [--json=<file>]
Prints one table per mic; --json writes the curves (third octaves 20 Hz … 1.6 kHz) for the Hall sessions section.
A set that is not on disk yet is left out with a note, so the script runs after every block of takes.
"""

import json
import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parent))
import alignment  # noqa: E402

GRID_BASE = 19.6875
TOPS_CUT = alignment.TOPS_CUT
FLEXY_HIGHPASS_INDEX = 25


def grid_hz(index):
    """The 8x8 frequency of a grid index (Scale::indexToHz)."""
    return GRID_BASE * 2 ** (index / 30)


def thirds(freqs, values, mic, calibration, low=20.0, high=1600.0):
    """[(centre, calibrated dB)] of a complex transfer, third octaves from low to high."""
    rows = []
    for centre in alignment.centres(low, high):
        mask = alignment.band(freqs, centre)
        if mask.any():
            rows.append((round(centre, 1), round(alignment.level(values, mask) - alignment.correction(calibration, mic, centre), 2)))
    return rows


def mean_db(rows, low, high):
    """Power mean in dB of the third octaves with low ≤ centre ≤ high."""
    picked = [10 ** (db / 10) for centre, db in rows if low * 0.95 <= centre <= high * 1.05]
    return 10 * np.log10(np.mean(picked))


def available(takes, name):
    """Whether a set has takes on disk."""
    return any(takes.directory.glob(f"{name}-r[0-9].wav"))


def tops_eq(takes, calibration):
    """Curves and figures of the tops cut variants, per mic."""
    result = {}
    for mic in alignment.MICS:
        freqs, tops, _ = takes.transfer("tops-now", mic)
        _, stack, _ = takes.transfer("stack-now", mic)
        rest = stack - tops
        old = alignment.peaking_cut(freqs, TOPS_CUT["hz"], TOPS_CUT["db"], TOPS_CUT["q"])
        curves = {}
        for db in range(-10, 1):
            new = alignment.peaking_cut(freqs, TOPS_CUT["hz"], float(db), TOPS_CUT["q"]) if db < 0 else np.ones_like(freqs)
            curves[f"computed {db} dB"] = thirds(freqs, rest + tops * new / old, mic, calibration)
        curves["measured -6 dB (stack-now)"] = thirds(freqs, stack, mic, calibration)
        for name, label in (("tops-eq4", "measured -4 dB"), ("tops-eq8", "measured -8 dB")):
            if available(takes, name):
                _, variant, _ = takes.transfer(name, mic)
                curves[f"{label} ({name}, stack computed)"] = thirds(freqs, rest + variant, mic, calibration)
        result[mic] = {label: {"curve": rows, "low_mid_db": round(mean_db(rows, 315, 630) - mean_db(rows, 1000, 4000), 2)} for label, rows in curves.items()}
    return result


def flexy_hpf(takes, calibration):
    """Curves and figures of the Flexy high-pass variants of the sub pair, per mic."""
    result = {}
    for mic in alignment.MICS:
        freqs, flexy, _ = takes.transfer("flexy-now", mic)
        _, pair, _ = takes.transfer("subs-now", mic)
        skram = pair - flexy
        old = alignment.lr24_highpass(freqs, grid_hz(FLEXY_HIGHPASS_INDEX))
        old = np.where(np.abs(old) < 1e-9, 1e-9, old)
        curves = {}
        for index in range(12, 37):
            new = alignment.lr24_highpass(freqs, grid_hz(index))
            curves[f"computed {grid_hz(index):.1f} Hz"] = thirds(freqs, skram + flexy * new / old, mic, calibration, high=400.0)
        curves["measured 35.1 Hz (subs-now)"] = thirds(freqs, pair, mic, calibration, high=400.0)
        for name, label in (("subs-hpf30", "measured 29.8 Hz"), ("subs-hpf40", "measured 40.3 Hz")):
            if available(takes, name):
                _, variant, _ = takes.transfer(name, mic)
                curves[f"{label} ({name})"] = thirds(freqs, variant, mic, calibration, high=400.0)
        figures = {}
        for label, rows in curves.items():
            nearest = {nominal: min(rows, key=lambda row: abs(np.log2(row[0] / nominal))) for nominal in (25, 31.5, 40, 50)}
            figures[label] = {"curve": rows, **{f"{row[0]:g} Hz": row[1] for row in nearest.values()}}
        result[mic] = figures
    return result


def main():
    if len(sys.argv) < 3 or sys.argv[2] not in ("tops-eq", "flexy-hpf"):
        raise SystemExit(__doc__)
    takes = alignment.Takes(sys.argv[1])
    calibration = alignment.load_calibration()
    check = sys.argv[2]
    data = tops_eq(takes, calibration) if check == "tops-eq" else flexy_hpf(takes, calibration)
    for mic, curves in data.items():
        print(f"=== M{mic + 1}")
        for label, entry in curves.items():
            figures = {key: value for key, value in entry.items() if key != "curve"}
            print(f"  {label:42} " + "  ".join(f"{key} {value:+.1f}" if isinstance(value, float) else f"{key} {value}" for key, value in figures.items()))
    for argument in sys.argv[3:]:
        if argument.startswith("--json="):
            target = Path(argument.split("=", 1)[1])
            existing = json.loads(target.read_text()) if target.exists() else {}
            existing[check] = {f"M{mic + 1}": curves for mic, curves in data.items()}
            target.write_text(json.dumps(existing, indent=1) + "\n")
            print(f"wrote {check} into {target}")


if __name__ == "__main__":
    main()
