"""Two sub groups measured alone and together: per mic, how they add up in a region, and which polarity and delay
of group A against group B gives the best sum, computed from the measured parts.

Usage: python3 -I tools/hall/pair_align.py <take dir> <set A> <set B> <set A+B> [from Hz] [to Hz]
       e.g. python3 -I tools/hall/pair_align.py files/measurements/2026-12-16-egitlweg-6-hall \
                skram-both-wiz flexy-both-wiz subs-both-wiz 40 160

Region default 40 to 160 Hz. Per third octave: the levels of A, B and A+B, the power sum, the phase A − B and the
coherences. Then the sum loss of A + B as set and the best extra delay of A (−15 … +15 ms, 0.05 ms steps) for A
normal and inverted, weighted by γ² on the bins where both groups reach 0.9 (alignment.py).
"""

import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402


def main():
    if len(sys.argv) < 5:
        raise SystemExit(__doc__)
    takes = al.Takes(sys.argv[1])
    names = sys.argv[2:5]
    low = float(sys.argv[5]) if len(sys.argv) > 5 else 40.0
    high = float(sys.argv[6]) if len(sys.argv) > 6 else 160.0
    delays_ms = np.arange(-15.0, 15.0001, 0.05)

    for mic in al.MICS:
        freqs, a, coherence_a = takes.transfer(names[0], mic)
        _, b, coherence_b = takes.transfer(names[1], mic)
        _, both, _ = takes.transfer(names[2], mic)
        print(f"=== mic IN{mic + 1}")
        print("  band   A dB   B dB  sum dB  power  phase A-B  coh A  coh B")
        for centre in al.centres(low, high):
            mask = al.band(freqs, centre)
            power = 10 * np.log10(np.mean(np.abs(a[mask]) ** 2 + np.abs(b[mask]) ** 2))
            phase = np.degrees(np.angle(np.mean(a[mask] * np.conj(b[mask]))))
            print(
                f"  {centre:5.0f} {al.level(a, mask):6.1f} {al.level(b, mask):6.1f} {al.level(both, mask):7.1f}"
                f" {power:6.1f} {phase:+9.0f} {np.mean(coherence_a[mask]):6.2f} {np.mean(coherence_b[mask]):6.2f}"
            )

        region = (freqs >= low) & (freqs <= high)
        weight = al.coherent_weight(coherence_a[region], coherence_b[region])
        used = int(np.count_nonzero(weight))
        if used == 0:
            print("  no bin with coherence >= 0.9 in both groups: no alignment from this mic")
            continue
        a_region = a[region]
        b_region = b[region]
        print(f"  sum loss now {al.loss(a_region, b_region, weight):.2f} dB over {used} bins")
        for polarity, label in ((1, "A normal"), (-1, "A inverted")):
            losses = al.loss_curve(a_region, b_region, freqs[region], weight, delays_ms, polarity)
            best = int(np.argmin(losses))
            print(f"  {label:10}: best extra delay of A {delays_ms[best]:+6.2f} ms, sum loss {losses[best]:.2f} dB")


if __name__ == "__main__":
    main()
