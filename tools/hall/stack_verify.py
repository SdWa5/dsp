"""Measured stack (stack-wiz-aligned) against S + T e^−jω·8 ms from the parts, full response and 20 ms gate.

Usage: python3 -I tools/hall/stack_verify.py <take dir>

S = subs-cand-i, T = tops-eq-wiz, the tops delay 384 samples (8.0 ms) as set for stack-wiz-aligned; "before" is
S + T at tops delay 0. Per third octave 31.5 Hz to 16 kHz and mic: before, predicted, measured and their
difference (* = mean coherence of the measured stack below 0.9), then the largest difference on the coherent bands.
"""

import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    takes = al.Takes(sys.argv[1])
    delay_ms = al.TOPS_DELAY / al.RATE * 1000
    for mic in al.MICS:
        freqs, subs, _ = takes.transfer(al.SUBS_PICK, mic)
        _, tops, _ = takes.transfer(al.TOPS, mic)
        _, stack, coherence = takes.transfer(al.STACK, mic)
        predicted = subs + al.delayed(tops, freqs, delay_ms)
        before = subs + tops
        start = al.gate_start(np.fft.irfft(tops))
        gated = {name: al.gated(values, start, 20.0) for name, values in (("measured", stack), ("predicted", predicted), ("before", before))}
        print(f"M{mic + 1}   band   full: before predicted measured  diff    gated 20 ms: before predicted measured")
        worst = 0.0
        for centre in al.centres(31.25, 16000):
            mask = al.band(freqs, centre)
            difference = al.level(stack, mask) - al.level(predicted, mask)
            coherent = np.mean(coherence[mask]) >= al.MIN_COHERENCE
            if coherent:
                worst = max(worst, abs(difference))
            flag = "" if coherent else " *"
            print(
                f"    {centre:6.0f}   {al.level(before, mask):6.1f} {al.level(predicted, mask):9.1f} {al.level(stack, mask):8.1f} {difference:+5.1f}{flag:2}"
                f"               {al.level(gated['before'], mask):6.1f} {al.level(gated['predicted'], mask):9.1f} {al.level(gated['measured'], mask):8.1f}"
            )
        print(f"  largest |measured - predicted| on bands with coherence >= 0.9: {worst:.2f} dB")


if __name__ == "__main__":
    main()
