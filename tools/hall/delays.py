"""The delays of 2026-12-18 as one small JSON for the "Delays" section of the hall page (DelaysSection).

Usage: python3 -I tools/hall/delays.py <take dir> [out.json]
       e.g. python3 -I tools/hall/delays.py files/measurements/2026-12-16-egitlweg-6-hall

Default out: tests/fixtures/hall-2026-12-16/delays-2026-12-18.json. Every value is rounded to 0.01. Sets and maths
as in pair_align.py, pair_verify.py, sub_top_robust.py and stack_verify.py (alignment.py):

- settings: the 8x8 outputs before and after, as the dumps 8x8-wizard-flexy-cut.bin (before) and
  8x8-wizard-aligned.bin (after) decode;
- arrivals: per mic the impulse responses (irfft of the transfer against IN6, so 0 ms is OUT7 leaving the 8x8),
  zero-phase band-passed (|H| of a 4th-order Butterworth): 40-160 Hz signed for SKRAM and Flexy before
  (skram-both-wiz, flexy-both-wiz) and after (computed: SKRAM +110 samples, Flexy inverted) with the measured pair
  before (subs-both-wiz) and after (subs-cand-i); 100-350 Hz envelopes (|analytic signal|) of the sub pair
  (subs-cand-i), the tops before (tops-eq-wiz) and after (computed: +384 samples) and the measured stack
  (stack-wiz-aligned). Each mic's curves share one scale, its largest |value| = 1. 0 to 60 ms in 0.25 ms steps;
- loss: sum loss over delay, sub pair 40-160 Hz (SKRAM extra delay −15 … +15 ms, γ² weight) for SKRAM normal,
  inverted and with candidate H's high-pass, the candidates marked; sub/top 100-350 Hz (tops extra delay −10 …
  +20 ms, weight 1/f, tops normal) for the 20 ms gate, the 30 ms gate and the full response, per mic and mean, with
  0 and 8.0 ms marked. Curves in 0.1 ms steps, best values from the 0.05 ms scan;
- levels: calibrated third octaves (M2/M3 minus their match files), sub pair 31.5-160 Hz as set (now) and for the
  measured candidates I, N, H; stack 100-630 Hz before (computed: S + T at tops delay 0) and after (measured), full
  and 20 ms gate. A band's γ² is the mean over its bins of the smallest γ² of any repeat.
"""

import json
import sys
from pathlib import Path

import numpy as np
from scipy.signal import butter, hilbert, sosfreqz

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402

DEFAULT_OUT = Path(__file__).resolve().parents[2] / "tests" / "fixtures" / "hall-2026-12-16" / "delays-2026-12-18.json"
MIC_NAMES = {0: "M1", 1: "M2", 2: "M3"}
MIC_SPOTS = {0: "P1, 5 m on the stack axis", 1: "P3, 10 m on the axis", 2: "P2, 5 m at 30° on the F3 side"}
WINDOW_MS = 60.0
TIME_STEP = 12  # samples, 0.25 ms
PAIR_DELAYS = np.round(np.arange(-15.0, 15.0001, 0.05), 2)
TOP_DELAYS = np.round(np.arange(-10.0, 20.0001, 0.05), 2)
CURVE_EVERY = 2  # every 2nd scan point: 0.1 ms
SKRAM_EXTRA = 110  # samples, 192 → 302
TOPS_DELAY_MS = al.TOPS_DELAY / al.RATE * 1000

SETTINGS = [
    dict(output="OUT3", box="SKRAM", delay_before=192, delay_after=302, polarity_before="normal", polarity_after="normal",
         change="delay +110 samples", filters="HPF 19.7 Hz, LPF LR24 185.1 Hz"),
    dict(output="OUT4", box="Flexy", delay_before=0, delay_after=0, polarity_before="normal", polarity_after="inverted",
         change="polarity inverted; PEQ −6 dB 103.9 Hz Q 1.42 (before the sub sets)", filters="HPF 35.1 Hz, LPF LR24 185.1 Hz"),
    dict(output="OUT5/OUT6", box="Tops", delay_before=0, delay_after=384, polarity_before="normal", polarity_after="normal",
         change="delay +384 samples; PEQ band 2 −6 dB 396.9 Hz Q 0.90 (before tops-eq-wiz)", filters="HPF LR24 184 Hz (DCX)"),
]


def rounded(values):
    """A list of floats rounded to 0.01, −0.0 as 0.0."""
    return [round(float(value), 2) + 0.0 for value in values]


def bandpassed_impulse(transfer, freqs, low, high):
    """Impulse response of a transfer, zero-phase band-passed, 0 to WINDOW_MS."""
    sos = butter(4, [low, high], btype="bandpass", fs=al.RATE, output="sos")
    _, response = sosfreqz(sos, worN=freqs, fs=al.RATE)
    impulse = np.fft.irfft(transfer * np.abs(response))
    return impulse[: int(WINDOW_MS * al.RATE / 1000) + 1]


def envelope(transfer, freqs, low, high):
    """Envelope of the band-passed impulse response, from the full-length analytic signal."""
    sos = butter(4, [low, high], btype="bandpass", fs=al.RATE, output="sos")
    _, response = sosfreqz(sos, worN=freqs, fs=al.RATE)
    impulse = np.fft.irfft(transfer * np.abs(response))
    return np.abs(hilbert(impulse))[: int(WINDOW_MS * al.RATE / 1000) + 1]


def scaled(curves):
    """Curves of one mic on one scale, the largest |value| of any = 1, every TIME_STEP-th sample."""
    peak = max(float(np.max(np.abs(curve))) for curve in curves.values())
    return {key: rounded(curve[::TIME_STEP] / peak) for key, curve in curves.items()}


def arrivals(takes):
    time_ms = rounded(np.arange(0, int(WINDOW_MS * al.RATE / 1000) + 1, TIME_STEP) / al.RATE * 1000)
    subs, tops = {}, {}
    for mic in al.MICS:
        parts = al.pair_parts(takes, mic)
        freqs = parts["freqs"]
        skram_after = parts["a"] * np.exp(-2j * np.pi * freqs * SKRAM_EXTRA / al.RATE)
        _, pick, _ = takes.transfer(al.SUBS_PICK, mic)
        subs[MIC_NAMES[mic]] = scaled({
            "skram_before": bandpassed_impulse(parts["a"], freqs, 40, 160),
            "flexy_before": bandpassed_impulse(parts["b"], freqs, 40, 160),
            "pair_before": bandpassed_impulse(parts["now"], freqs, 40, 160),
            "skram_after": bandpassed_impulse(skram_after, freqs, 40, 160),
            "flexy_after": bandpassed_impulse(-parts["b"], freqs, 40, 160),
            "pair_after": bandpassed_impulse(pick, freqs, 40, 160),
        })
        _, top, _ = takes.transfer(al.TOPS, mic)
        _, stack, _ = takes.transfer(al.STACK, mic)
        tops[MIC_NAMES[mic]] = scaled({
            "subs": envelope(pick, freqs, 100, 350),
            "tops_before": envelope(top, freqs, 100, 350),
            "tops_after": envelope(al.delayed(top, freqs, TOPS_DELAY_MS), freqs, 100, 350),
            "stack_after": envelope(stack, freqs, 100, 350),
        })
    return dict(time_ms=time_ms, subs=subs, tops=tops)


def best_of(delays, losses):
    best = int(np.argmin(losses))
    return dict(delay_ms=round(float(delays[best]), 2), loss_db=round(float(losses[best]), 2))


def pair_loss(takes):
    region_of = None
    mics = {}
    for mic in al.MICS:
        parts = al.pair_parts(takes, mic)
        freqs = parts["freqs"]
        region_of = (freqs >= 40.0) & (freqs <= 160.0)
        f = freqs[region_of]
        a, b = parts["a"][region_of], parts["b"][region_of]
        a_h = a * al.lr24_highpass(f, al.FLEXY_HIGHPASS) / al.lr24_highpass(f, al.SKRAM_HIGHPASS)
        weight = al.coherent_weight(parts["coh_a"][region_of], parts["coh_b"][region_of])
        curves = {
            "normal": al.loss_curve(a, b, f, weight, PAIR_DELAYS, 1),
            "inverted": al.loss_curve(a, b, f, weight, PAIR_DELAYS, -1),
            "highpass": al.loss_curve(a_h, b, f, weight, PAIR_DELAYS, 1),
        }
        marks = []
        for key, curve, delay_samples in (("now", "normal", 0), ("I", "inverted", 110), ("N", "normal", -106), ("H", "highpass", -72)):
            moving = a_h if curve == "highpass" else a
            polarity = -1 if curve == "inverted" else 1
            delay_ms = delay_samples / al.RATE * 1000
            value = al.loss_curve(moving, b, f, weight, [delay_ms], polarity)[0]
            marks.append(dict(key=key, curve=curve, delay_samples=delay_samples, delay_ms=round(delay_ms, 2), loss_db=round(float(value), 2)))
        mics[MIC_NAMES[mic]] = dict(
            curves={key: rounded(curve[::CURVE_EVERY]) for key, curve in curves.items()},
            best={key: best_of(PAIR_DELAYS, curve) for key, curve in curves.items()},
            marks=marks,
        )
    return dict(delay_ms=rounded(PAIR_DELAYS[::CURVE_EVERY]), range_hz=[40.0, 160.0], mics=mics)


def top_loss(takes):
    views = ("20 ms", "30 ms", "full")
    mics = {}
    totals = {view: np.zeros(len(TOP_DELAYS)) for view in views}
    marks_total = {view: {0.0: 0.0, TOPS_DELAY_MS: 0.0} for view in views}
    for mic in al.MICS:
        freqs, parts, _ = al.sub_top_views(takes, mic, (20.0, 30.0))
        region = (freqs >= 100) & (freqs <= 350)
        f = freqs[region]
        curves, best, marks = {}, {}, {}
        for view in views:
            s, t = (values[region] for values in parts[view])
            curve = al.loss_curve(t, s, f, 1 / f, TOP_DELAYS, 1)
            totals[view] += curve
            curves[view] = rounded(curve[::CURVE_EVERY])
            best[view] = best_of(TOP_DELAYS, curve)
            marks[view] = {}
            for delay in (0.0, TOPS_DELAY_MS):
                value = float(al.loss(s, al.delayed(t, f, delay), 1 / f))
                marks[view][f"{delay:.1f}"] = round(value, 2)
                marks_total[view][delay] += value
        mics[MIC_NAMES[mic]] = dict(curves=curves, best=best, marks=marks)
    mean = {view: totals[view] / len(al.MICS) for view in views}
    mics["mean"] = dict(
        curves={view: rounded(curve[::CURVE_EVERY]) for view, curve in mean.items()},
        best={view: best_of(TOP_DELAYS, curve) for view, curve in mean.items()},
        marks={view: {f"{delay:.1f}": round(total / len(al.MICS), 2) for delay, total in marks_total[view].items()} for view in views},
    )
    return dict(delay_ms=rounded(TOP_DELAYS[::CURVE_EVERY]), range_hz=[100.0, 350.0], mics=mics)


def band_row(values, coherence, freqs, centres, calibration, mic):
    db, gamma = [], []
    for centre in centres:
        mask = al.band(freqs, centre)
        db.append(al.level(values, mask) - al.correction(calibration, mic, centre))
        gamma.append(float(np.mean(coherence[mask])) if coherence is not None else None)
    return dict(db=rounded(db), coherence=None if coherence is None else rounded(gamma))


def levels(takes):
    calibration = al.load_calibration()
    pair_centres = al.centres(31.5, 160)
    stack_centres = al.centres(100, 630)
    pair, stack = {}, {}
    for mic in al.MICS:
        freqs, now, coherence_now = takes.transfer(al.SUBS_NOW, mic)
        row = {"now": band_row(now, coherence_now, freqs, pair_centres, calibration, mic)}
        for key in al.CANDIDATES:
            _, measured, coherence = takes.transfer(f"subs-cand-{key.lower()}", mic)
            row[key] = band_row(measured, coherence, freqs, pair_centres, calibration, mic)
        pair[MIC_NAMES[mic]] = row

        _, subs, _ = takes.transfer(al.SUBS_PICK, mic)
        _, tops, _ = takes.transfer(al.TOPS, mic)
        _, measured, coherence = takes.transfer(al.STACK, mic)
        before = subs + tops
        start = al.gate_start(np.fft.irfft(tops))
        stack[MIC_NAMES[mic]] = {
            "before_full": band_row(before, None, freqs, stack_centres, calibration, mic),
            "after_full": band_row(measured, coherence, freqs, stack_centres, calibration, mic),
            "before_gated": band_row(al.gated(before, start, 20.0), None, freqs, stack_centres, calibration, mic),
            "after_gated": band_row(al.gated(measured, start, 20.0), coherence, freqs, stack_centres, calibration, mic),
        }
    return dict(
        pair=dict(hz=rounded(pair_centres), mics=pair),
        stack=dict(hz=rounded(stack_centres), mics=stack),
    )


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    takes = al.Takes(sys.argv[1])
    out = Path(sys.argv[2]) if len(sys.argv) > 2 else DEFAULT_OUT
    data = dict(
        about="Written by tools/hall/delays.py from the takes of 2026-12-18 in files/measurements/2026-12-16-egitlweg-6-hall; do not edit by hand.",
        date="2026-12-18",
        rate=al.RATE,
        mics=[dict(name=MIC_NAMES[mic], input=mic + 1, spot=MIC_SPOTS[mic]) for mic in al.MICS],
        settings=SETTINGS,
        arrivals=arrivals(takes),
        pair_loss=pair_loss(takes),
        top_loss=top_loss(takes),
        levels=levels(takes),
    )
    out.write_text(json.dumps(data, ensure_ascii=False, separators=(",", ":")) + "\n")
    print(f"{out} {out.stat().st_size} bytes")


if __name__ == "__main__":
    main()
