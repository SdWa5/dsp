"""Tops cut check, sub/top levels, and the best tops delay and polarity at the crossover, from measured parts.

Usage: python3 -I tools/hall/sub_top.py <take dir>

Parts: tops-again (tops before the cut), tops-eq-wiz (tops after the cut), subs-cand-i (sub pair in state I).
M2 and M3 lose the take-0 calibration as --cal does. Alignment loss: 20 log10((|gS| + |T|) / |gS + pT e^−jωd|),
averaged over 100-350 Hz with weight coherence / f on bins where both parts reach coherence 0.9, so each octave
counts the same; for sub gains g of 0, +3 and +6 dB.
"""

import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402

ALIGN_LOW, ALIGN_HIGH = 100.0, 350.0
CUT = al.TOPS_CUT


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    takes = al.Takes(sys.argv[1])
    calibration = al.load_calibration()
    data = {}
    for mic in al.MICS:
        freqs, before, _ = takes.transfer(al.TOPS_BEFORE_CUT, mic)
        _, tops, coherence_tops = takes.transfer(al.TOPS, mic)
        _, subs, coherence_subs = takes.transfer(al.SUBS_PICK, mic)
        data[mic] = dict(freqs=freqs, before=before, tops=tops, subs=subs, coh_tops=coherence_tops, coh_subs=coherence_subs)

    print(f"1. Tops cut: measured change (after - before) against the model ({CUT['db']:+.1f} dB at {CUT['hz']} Hz, Q {CUT['q']:.2f})")
    print("    band     M1     M2     M3   model")
    for centre in al.centres(125, 2000):
        cells = []
        for mic in al.MICS:
            d = data[mic]
            mask = al.band(d["freqs"], centre)
            cells.append(f"{al.level(d['tops'], mask) - al.level(d['before'], mask):+6.1f}")
        freqs = data[0]["freqs"]
        model = al.level(al.peaking_cut(freqs, **CUT), al.band(freqs, centre))
        print(f"  {centre:6.0f} " + " ".join(cells) + f"  {model:+6.1f}")

    print()
    print("2. Levels in dB (calibrated): S = sub pair (state I), T = tops after the cut, now = S + T as set (measured parts)")
    print("    band   " + "   ".join(f"M{mic + 1}: S     T   now" for mic in al.MICS))
    for centre in al.centres(31.5, 8000):
        cells = []
        for mic in al.MICS:
            d = data[mic]
            mask = al.band(d["freqs"], centre)
            fix = al.correction(calibration, mic, centre)
            cells.append(
                f"{al.level(d['subs'], mask) - fix:5.1f} {al.level(d['tops'], mask) - fix:5.1f} {al.level(d['subs'] + d['tops'], mask) - fix:5.1f}"
            )
        print(f"  {centre:6.0f}   " + "   ".join(cells))
    for mic in al.MICS:
        d = data[mic]
        sub_level = np.mean([al.level(d["subs"], al.band(d["freqs"], c)) - al.correction(calibration, mic, c) for c in al.centres(50, 100)])
        top_level = np.mean([al.level(d["tops"], al.band(d["freqs"], c)) - al.correction(calibration, mic, c) for c in al.centres(1000, 4000)])
        print(f"  M{mic + 1}: subs 50-100 Hz {sub_level:.1f} dB, tops 1-4 kHz {top_level:.1f} dB, subs over tops {sub_level - top_level:+.1f} dB")

    print()
    print(f"3. Alignment {ALIGN_LOW:.0f}-{ALIGN_HIGH:.0f} Hz: extra tops delay d (ms; negative = delay the subs instead), tops polarity p")
    delays = np.round(np.arange(-10.0, 20.0001, 0.05), 2)
    for sub_gain in (0.0, 3.0, 6.0):
        scale = 10 ** (sub_gain / 20)
        totals = {1: np.zeros(len(delays)), -1: np.zeros(len(delays))}
        print(f"  sub gain {sub_gain:+.0f} dB")
        for mic in al.MICS:
            d = data[mic]
            freqs = d["freqs"]
            region = (freqs >= ALIGN_LOW) & (freqs <= ALIGN_HIGH)
            f = freqs[region]
            s = scale * d["subs"][region]
            t = d["tops"][region]
            coherence = np.minimum(d["coh_subs"], d["coh_tops"])[region]
            weight = np.where(coherence >= al.MIN_COHERENCE, coherence / f, 0.0)
            crossover = [
                c for c in al.centres(80, 400)
                if al.level(scale * d["subs"], al.band(freqs, c)) <= al.level(d["tops"], al.band(freqs, c))
            ]
            line = []
            for polarity in (1, -1):
                losses = al.loss_curve(t, s, f, weight, delays, polarity)
                totals[polarity] += losses
                best = int(np.argmin(losses))
                minima = al.local_minima(delays, losses, 3.0)
                line.append(f"p {polarity:+d}: best {delays[best]:+.2f} ms {losses[best]:.2f} dB (minima {' '.join(minima)})")
            first = crossover[0] if crossover else float("nan")
            print(f"    M{mic + 1}: now {al.loss(s, t, weight):.2f} dB, tops louder from {first:.0f} Hz; " + "; ".join(line))
        for polarity in (1, -1):
            mean = totals[polarity] / len(al.MICS)
            best = int(np.argmin(mean))
            print(f"    all mics p {polarity:+d}: best {delays[best]:+.2f} ms, mean loss {mean[best]:.2f} dB")


if __name__ == "__main__":
    main()
