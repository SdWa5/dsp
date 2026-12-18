"""Sub/top alignment on gated responses: the direct sound only, so the result belongs to the stack, not the hall.

Usage: python3 -I tools/hall/sub_top_gated.py <take dir>

S = subs-cand-i (sub pair in state I), T = tops-eq-wiz (tops after the cut). Both impulse responses (irfft of the
transfer averaged over the repeats) get the same window (alignment.gate): a 1 ms fade-in ending 3 ms before the
tops' peak, flat, then a half-Hann fade over the last third; 15, 20 and 30 ms. Loss 20 log10((|S| + |T|) /
|S + pT e^−jωd|) over 100-350 Hz, weight 1/f. Phase T − S at d = 0 for the crossover bands. Hall reflections
(side walls, back wall, far wall) arrive 17-21 ms after the direct sound at the stands, so windows up to 20 ms keep
them out.
"""

import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402

DELAYS = np.round(np.arange(-10.0, 20.0001, 0.05), 2)
LENGTHS = (15.0, 20.0, 30.0)


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    takes = al.Takes(sys.argv[1])
    totals = {}
    for mic in al.MICS:
        freqs, views, start = al.sub_top_views(takes, mic, LENGTHS)
        subs_impulse = np.fft.irfft(views["full"][0])
        peak = start + int(3 * al.RATE / 1000)
        subs_peak = np.argmax(np.abs(subs_impulse[: al.RATE // 10]))
        print(f"M{mic + 1}: tops peak {peak / al.RATE * 1000:.2f} ms, subs peak {subs_peak / al.RATE * 1000:.2f} ms")
        region = (freqs >= 100) & (freqs <= 350)
        f = freqs[region]
        weight = 1 / f
        for length in LENGTHS:
            s, t = (values[region] for values in views[f"{length:.0f} ms"])
            parts = []
            for polarity in (1, -1):
                losses = al.loss_curve(t, s, f, weight, DELAYS, polarity)
                totals.setdefault((length, polarity), np.zeros(len(DELAYS)))
                totals[(length, polarity)] += losses
                best = int(np.argmin(losses))
                minima = al.local_minima(DELAYS, losses, 1.5)
                parts.append(f"p {polarity:+d} best {DELAYS[best]:+.2f} ms {losses[best]:.2f} dB [{' '.join(minima)}]")
            phases = []
            for centre in (160, 200, 250, 315):
                mask = al.band(f, centre)
                ratio = np.sum(t[mask] * np.conj(s[mask]))
                phases.append(f"{centre}:{np.degrees(np.angle(ratio)):+.0f}")
            print(f"  {length:.0f} ms: now {al.loss(s, t, weight):.2f} dB, phase T-S {' '.join(phases)}; " + "; ".join(parts))

    print("all mics (mean loss):")
    zero = int(np.where(DELAYS == 0)[0][0])
    for (length, polarity), total in sorted(totals.items()):
        mean = total / len(al.MICS)
        best = int(np.argmin(mean))
        minima = al.local_minima(DELAYS, mean, 1.5)
        print(f"  {length:.0f} ms p {polarity:+d}: best {DELAYS[best]:+.2f} ms {mean[best]:.2f} dB, at 0 ms {mean[zero]:.2f} dB [{' '.join(minima)}]")


if __name__ == "__main__":
    main()
