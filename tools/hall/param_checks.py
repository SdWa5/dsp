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
  crossover sub/top split: the 8x8 low-pass of SKRAM and Flexy and the DCX high-pass of the low ways moved together,
            185 Hz (subs-now, tops-now, stack-now), 151 Hz (…-xo150) and 228 Hz (…-xo228). The tops sets carry
            the show delay of 8.00 ms; d is the extra delay of the tops. Loss 20 log10((|S| + |T|) / |S + T e^−jωd|)
            over 80–400 Hz, weight 1/f, on the 20 ms gated direct sound (alignment.sub_top_views()). Figures per mic:
            the loss at d = 0, the best d of the mean over the mics and the loss there, the SD of the full sum's
            third octaves from 80 to 400 Hz, and the largest gap between the measured stack and S + T (d = 0).
            d stays within ±3 ms, the cycle of the show delay: one cycle earlier (−5.40 ms, 2.60 ms in all at
            185 Hz) sums within 0.13 dB of it on the mean of the three mics (measured 2026-12-18), so the loss
            alone cannot choose between cycles. The sweep: every 8x8 grid step from 150.3 to 185.1 Hz computed from
            the show parts, S · LP(f)/LP(185.1) and T · HP(f)/HP(184) (both LR24, the DCX at the 8x8 frequency),
            each at its own best d; the computed 150.3 Hz is checked against the measured 151 Hz sets.
  sub-split SKRAM and Flexy separated instead of overlapping: SKRAM's low-pass and Flexy's high-pass at the same
            8x8 grid frequency from 60 to 120 Hz (LR24 both), computed from skram-now and flexy-now (overlapping,
            both low-passed at 185.1 Hz, Flexy high-passed at 35.1 Hz), each at the extra SKRAM delay with the
            lowest mean pair loss over f/2 … 2f (full response, weight 1/f, ±10 ms, both polarities). Figures per
            mic: that loss, the pair's power mean 31.5–125 Hz against the overlapping pair (the SPL the
            separation costs), and the SD of its third octaves 31.5–160 Hz.
  skram-tuning SKRAM vents: skram-now, subs-now, stack-now (4 vents open, 29.5 Hz) against skram-blocked,
            subs-blocked, stack-blocked (2 open, 20.5 Hz, show 8x8 and DCX). Figures per mic: SKRAM alone and the
            pair at 20 … 160 Hz in third octaves, blocked minus open, and the pair computed from skram-blocked and
            flexy-now at the extra SKRAM delay with the lowest mean loss over 31.5–125 Hz (±5 ms, weight 1/f).
  hf-horns  the self-built top (Tecnare 3) alone with and without its printed HF horns, tec-3-horns-solo and
            tec-3-nohorn-solo: the level in the room, and the direct sound from 3 ms before the peak to 3 ms after it.
            No parameter of the show base. The build plan page of that top draws it, the hall page does not.

Usage: python3 -I tools/hall/param_checks.py <take dir> <check> [--json=<file>]
Prints one table per mic; --json writes the curves at 1/24 octave (the Hall measurements charts smooth them) with the
figures. A set that is not on disk yet is left out, so the script runs after every block of takes.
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
TOPS_DELAY_MS = 8.0
CROSSOVERS = (
    ("185 Hz (show)", "subs-now", "tops-now", "stack-now"),
    ("151 Hz", "subs-xo150", "tops-xo150", "stack-xo150"),
    ("228 Hz", "subs-xo228", "tops-xo228", "stack-xo228"),
)
EXTRA_DELAYS = np.round(np.arange(-3.0, 3.0001, 0.05), 2)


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


def fine(freqs, values, mic, calibration, low=20.0, high=1600.0):
    """[(centre, calibrated dB)] at 1/24 octave from low to high, the curve the charts draw (and smooth)."""
    rows = []
    centre = low
    while centre <= high:
        mask = (freqs >= centre * 2 ** (-1 / 48)) & (freqs < centre * 2 ** (1 / 48))
        if mask.any():
            rows.append((round(centre, 2), round(alignment.level(values, mask) - alignment.correction(calibration, mic, centre), 2)))
        centre *= 2 ** (1 / 24)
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
        sums = {}
        for db in range(-10, 1):
            new = alignment.peaking_cut(freqs, TOPS_CUT["hz"], float(db), TOPS_CUT["q"]) if db < 0 else np.ones_like(freqs)
            sums[f"computed {db} dB"] = rest + tops * new / old
        sums["measured -6 dB (stack-now)"] = stack
        for name, label in (("tops-eq4", "measured -4 dB"), ("tops-eq8", "measured -8 dB")):
            if available(takes, name):
                _, variant, _ = takes.transfer(name, mic)
                sums[f"{label} ({name}, stack computed)"] = rest + variant
        entries = {}
        for label, values in sums.items():
            bands = thirds(freqs, values, mic, calibration, high=8000.0)
            entries[label] = {
                "curve": fine(freqs, values, mic, calibration, high=8000.0),
                "low_mid_db": round(mean_db(bands, 315, 630) - mean_db(bands, 1000, 4000), 2),
            }
        result[mic] = entries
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
        sums = {}
        for index in range(12, 37):
            sums[f"computed {grid_hz(index):.1f} Hz"] = skram + flexy * alignment.lr24_highpass(freqs, grid_hz(index)) / old
        sums["measured 35.1 Hz (subs-now)"] = pair
        for name, label in (("subs-hpf30", "measured 29.8 Hz"), ("subs-hpf40", "measured 40.3 Hz")):
            if available(takes, name):
                _, variant, _ = takes.transfer(name, mic)
                sums[f"{label} ({name})"] = variant
        entries = {}
        for label, values in sums.items():
            bands = thirds(freqs, values, mic, calibration, high=400.0)
            nearest = {nominal: min(bands, key=lambda row: abs(np.log2(row[0] / nominal))) for nominal in (25, 31.5, 40, 50)}
            entries[label] = {"curve": fine(freqs, values, mic, calibration, high=400.0), **{f"{row[0]:g} Hz": row[1] for row in nearest.values()}}
        result[mic] = entries
    return result


def crossover(takes, calibration):
    """Curves and figures of the sub/top split variants, per mic; the best extra delay is the mean over the mics."""
    present = [variant for variant in CROSSOVERS if all(available(takes, name) for name in variant[1:3])]
    per_mic = {}
    totals = {label: np.zeros(len(EXTRA_DELAYS)) for label, *_ in present}
    for mic in alignment.MICS:
        per_mic[mic] = {}
        for label, subs_set, tops_set, stack_set in present:
            freqs, views, _ = alignment.sub_top_views(takes, mic, (20.0,), subs_set, tops_set)
            region = (freqs >= 80) & (freqs <= 400)
            s_gated, t_gated = (values[region] for values in views["20 ms"])
            losses = alignment.loss_curve(t_gated, s_gated, freqs[region], 1 / freqs[region], EXTRA_DELAYS)
            totals[label] += losses
            per_mic[mic][label] = dict(freqs=freqs, full=views["full"], losses=losses, stack_set=stack_set)
    result = {}
    best_delay = {label: float(EXTRA_DELAYS[int(np.argmin(total))]) for label, total in totals.items()}
    zero = int(np.where(EXTRA_DELAYS == 0)[0][0])
    for mic, variants in per_mic.items():
        entries = {}
        for label, part in variants.items():
            freqs = part["freqs"]
            subs, tops = part["full"]
            best = best_delay[label]
            index = int(np.where(EXTRA_DELAYS == best)[0][0])
            at_best = subs + tops * np.exp(-2j * np.pi * freqs * best / 1000)
            bands = [db for _, db in thirds(freqs, at_best, mic, calibration, low=80.0, high=400.0)]
            entry = {
                "curve": fine(freqs, at_best, mic, calibration, low=30.0, high=2000.0),
                "loss now dB": round(float(part["losses"][zero]), 2),
                "best extra ms": best,
                "tops delay ms": round(TOPS_DELAY_MS + best, 2),
                "loss best dB": round(float(part["losses"][index]), 2),
                "SD 80-400 Hz dB": round(float(np.std(bands)), 2),
            }
            if available(takes, part["stack_set"]):
                _, stack, _ = takes.transfer(part["stack_set"], mic)
                measured = dict(thirds(freqs, stack, mic, calibration, low=80.0, high=400.0))
                computed = dict(thirds(freqs, subs + tops, mic, calibration, low=80.0, high=400.0))
                entry["stack gap dB"] = round(max(abs(measured[c] - computed[c]) for c in measured), 2)
                entries[f"measured stack {label}"] = {"curve": fine(freqs, stack, mic, calibration, low=30.0, high=2000.0)}
            entries[f"computed {label} at {best:+.2f} ms"] = entry
        result[mic] = entries
    if "185 Hz (show)" in totals:
        for mic, entries in split_sweep(per_mic, calibration).items():
            result[mic].update(entries)
    return result


def lr24_lowpass(freqs, corner):
    """Linkwitz-Riley 24 dB/oct low-pass: two cascaded 2nd-order Butterworth sections."""
    s = 1j * freqs / corner
    return (1 / (s**2 + np.sqrt(2) * s + 1)) ** 2


def split_sweep(per_mic, calibration):
    """The split computed from the show parts at every 8x8 grid step 88 … 97, each at its own best extra delay."""
    show = "185 Hz (show)"
    indices = range(88, 98)
    parts = {}
    totals = {index: np.zeros(len(EXTRA_DELAYS)) for index in indices}
    for mic, variants in per_mic.items():
        freqs = variants[show]["freqs"]
        subs, tops = variants[show]["full"]
        safe = lambda values: np.where(np.abs(values) < 1e-12, 1e-12, values)  # noqa: E731
        low_old = safe(lr24_lowpass(freqs, grid_hz(97)))
        high_old = safe(alignment.lr24_highpass(freqs, 184.0))
        region = (freqs >= 80) & (freqs <= 400)
        for index in indices:
            hz = grid_hz(index)
            s = subs * lr24_lowpass(freqs, hz) / low_old
            t = tops * alignment.lr24_highpass(freqs, hz) / high_old
            s_gated, t_gated = gated_pair(s, t)
            losses = alignment.loss_curve(t_gated[region], s_gated[region], freqs[region], 1 / freqs[region], EXTRA_DELAYS)
            totals[index] += losses
            parts[(mic, index)] = (freqs, s, t, losses)
    zero = int(np.where(EXTRA_DELAYS == 0)[0][0])
    result = {}
    for (mic, index), (freqs, s, t, losses) in parts.items():
        best_index = int(np.argmin(totals[index]))
        best = float(EXTRA_DELAYS[best_index])
        at_best = s + t * np.exp(-2j * np.pi * freqs * best / 1000)
        bands = [db for _, db in thirds(freqs, at_best, mic, calibration, low=80.0, high=400.0)]
        result.setdefault(mic, {})[f"computed split {grid_hz(index):.1f} Hz at {best:+.2f} ms"] = {
            "curve": fine(freqs, at_best, mic, calibration, low=30.0, high=2000.0),
            "loss now dB": round(float(losses[zero]), 2),
            "best extra ms": best,
            "loss best dB": round(float(losses[best_index]), 2),
            "mean loss best dB": round(float(totals[index][best_index] / len(alignment.MICS)), 2),
            "SD 80-400 Hz dB": round(float(np.std(bands)), 2),
        }
    return result


def gated_pair(subs, tops):
    """S and T gated to the 20 ms direct sound, the gate placed 3 ms before the tops' peak (alignment.gate_start())."""
    start = alignment.gate_start(np.fft.irfft(tops))
    return (np.fft.rfft(alignment.gate(np.fft.irfft(subs), start, 20.0)), np.fft.rfft(alignment.gate(np.fft.irfft(tops), start, 20.0)))


def sub_split(takes, calibration, skram_set="skram-now", flexy_set="flexy-now", pair_set="subs-now"):
    """Curves and figures of SKRAM and Flexy separated at 60 … 120 Hz, per mic, against the overlapping pair."""
    delays = np.round(np.arange(-10.0, 10.0001, 0.1), 2)
    safe = lambda values: np.where(np.abs(values) < 1e-12, 1e-12, values)  # noqa: E731
    indices = [index for index in range(40, 72, 3)]
    parts = {}
    totals = {(index, polarity): np.zeros(len(delays)) for index in indices for polarity in (1, -1)}
    for mic in alignment.MICS:
        freqs, skram, _ = takes.transfer(skram_set, mic)
        _, flexy, _ = takes.transfer(flexy_set, mic)
        _, pair, _ = takes.transfer(pair_set, mic)
        low_old = safe(lr24_lowpass(freqs, grid_hz(97)))
        high_old = safe(alignment.lr24_highpass(freqs, grid_hz(FLEXY_HIGHPASS_INDEX)))
        for index in indices:
            hz = grid_hz(index)
            s = skram * lr24_lowpass(freqs, hz) / low_old
            f = flexy * alignment.lr24_highpass(freqs, hz) / high_old
            region = (freqs >= hz / 2) & (freqs <= hz * 2)
            for polarity in (1, -1):
                losses = alignment.loss_curve(s[region], f[region], freqs[region], 1 / freqs[region], delays, polarity)
                totals[(index, polarity)] += losses
            parts[(mic, index)] = (freqs, s, f, pair)
    result = {}
    for (mic, index), (freqs, s, f, pair) in parts.items():
        (polarity, best_index) = min(((p, int(np.argmin(totals[(index, p)]))) for p in (1, -1)), key=lambda pb: totals[(index, pb[0])][pb[1]])
        delay = float(delays[best_index])
        summed = polarity * s * np.exp(-2j * np.pi * freqs * delay / 1000) + f
        bands = thirds(freqs, summed, mic, calibration, low=31.5, high=160.0)
        reference = thirds(freqs, pair, mic, calibration, low=31.5, high=160.0)
        entries = result.setdefault(mic, {})
        entries.setdefault("measured overlapping pair (subs-now)", {
            "curve": fine(freqs, pair, mic, calibration, low=20.0, high=400.0),
            "SD 31.5-160 Hz dB": round(float(np.std([db for _, db in reference])), 2),
        })
        entries[f"computed split {grid_hz(index):.1f} Hz, SKRAM {delay:+.1f} ms p{polarity:+d}"] = {
            "curve": fine(freqs, summed, mic, calibration, low=20.0, high=400.0),
            "loss dB": round(float(totals[(index, polarity)][best_index] / len(alignment.MICS)), 2),
            "level vs overlap 31.5-125 dB": round(float(mean_db(bands, 31.5, 125) - mean_db(reference, 31.5, 125)), 2),
            "SD 31.5-160 Hz dB": round(float(np.std([db for _, db in bands])), 2),
        }
    return result


def skram_tuning(takes, calibration):
    """Curves and figures of the SKRAM vent tuning, open (29.5 Hz) against two vents blocked (20.5 Hz), per mic."""
    delays = np.round(np.arange(-5.0, 5.0001, 0.1), 2)
    centres = (20, 25, 31.5, 40, 50, 63, 80, 100, 125, 160)
    totals = np.zeros(len(delays))
    parts = {}
    for mic in alignment.MICS:
        freqs, skram_blocked, _ = takes.transfer("skram-blocked", mic)
        _, flexy, _ = takes.transfer("flexy-now", mic)
        region = (freqs >= 31.5) & (freqs <= 125)
        totals += alignment.loss_curve(skram_blocked[region], flexy[region], freqs[region], 1 / freqs[region], delays)
        parts[mic] = (freqs, skram_blocked, flexy)
    best_index = int(np.argmin(totals))
    best = float(delays[best_index])
    zero = int(np.where(delays == 0)[0][0])
    result = {}
    for mic, (freqs, skram_blocked, flexy) in parts.items():
        entries = {}
        sets = {
            "measured SKRAM open (skram-now)": "skram-now",
            "measured SKRAM blocked (skram-blocked)": "skram-blocked",
            "measured pair open (subs-now)": "subs-now",
            "measured pair blocked (subs-blocked)": "subs-blocked",
            "measured stack open (stack-now)": "stack-now",
            "measured stack blocked (stack-blocked)": "stack-blocked",
        }
        levels = {}
        for label, name in sets.items():
            if not available(takes, name):
                continue
            _, values, _ = takes.transfer(name, mic)
            bands = dict(thirds(freqs, values, mic, calibration, low=20.0, high=160.0))
            levels[name] = {nominal: min(bands.items(), key=lambda row: abs(np.log2(row[0] / nominal)))[1] for nominal in centres}
            entries[label] = {"curve": fine(freqs, values, mic, calibration, low=20.0, high=1000.0)}
        for open_set, blocked_set, label in (("skram-now", "skram-blocked", "SKRAM"), ("subs-now", "subs-blocked", "pair")):
            if open_set in levels and blocked_set in levels:
                entries[f"blocked minus open, {label}"] = {f"{c:g} Hz": round(levels[blocked_set][c] - levels[open_set][c], 1) for c in centres}
        summed = skram_blocked * np.exp(-2j * np.pi * freqs * best / 1000) + flexy
        entries[f"computed pair blocked, SKRAM {best:+.1f} ms"] = {
            "curve": fine(freqs, summed, mic, calibration, low=20.0, high=1000.0),
            "mean loss at +0.0 ms dB": round(float(totals[zero] / len(alignment.MICS)), 2),
            "mean loss at best dB": round(float(totals[best_index] / len(alignment.MICS)), 2),
        }
        result[mic] = entries
    return result


def hf_horns(takes, calibration):
    """Curves of the self-built top with and without its printed HF horns, in the room and as direct sound, per mic."""
    result = {}
    for mic in alignment.MICS:
        freqs, horns, _ = takes.transfer("tec-3-horns-solo", mic)
        _, bare, _ = takes.transfer("tec-3-nohorn-solo", mic)
        start = alignment.gate_start(np.fft.irfft(horns))
        result[mic] = {}
        for label, values in (("with HF horns", horns), ("without HF horns", bare)):
            direct = alignment.gated(values, start, 6.0)
            result[mic][f"room, {label}"] = {"curve": fine(freqs, values, mic, calibration, low=125.0, high=20000.0)}
            result[mic][f"direct sound, {label}"] = {"curve": fine(freqs, direct, mic, calibration, low=1000.0, high=20000.0)}
    return result


CHECKS = {
    "tops-eq": tops_eq,
    "flexy-hpf": flexy_hpf,
    "crossover": crossover,
    "sub-split": sub_split,
    "skram-tuning": skram_tuning,
    "hf-horns": hf_horns,
}


def main():
    if len(sys.argv) < 3 or sys.argv[2] not in CHECKS:
        raise SystemExit(__doc__)
    takes = alignment.Takes(sys.argv[1])
    calibration = alignment.load_calibration()
    check = sys.argv[2]
    data = CHECKS[check](takes, calibration)
    for mic, curves in data.items():
        print(f"=== M{mic + 1}")
        for label, entry in curves.items():
            figures = {key: value for key, value in entry.items() if key != "curve"}
            if figures:
                print(f"  {label:42} " + "  ".join(f"{key} {value:+.2f}" if isinstance(value, float) else f"{key} {value}" for key, value in figures.items()))
    for argument in sys.argv[3:]:
        if argument.startswith("--json="):
            target = Path(argument.split("=", 1)[1])
            existing = json.loads(target.read_text()) if target.exists() else {}
            existing[check] = {f"M{mic + 1}": curves for mic, curves in data.items()}
            target.write_text(json.dumps(existing, separators=(",", ":")) + "\n")
            print(f"wrote {check} into {target}")


if __name__ == "__main__":
    main()
