"""Measured sub pair per candidate against the prediction from the measured parts, per mic and third octave.

Usage: python3 -I tools/hall/pair_verify.py <take dir>

I = Flexy inverted, SKRAM +110 samples; N = SKRAM −106 samples; H = SKRAM high-pass 19.7 → 35.1 Hz, SKRAM −72
samples (alignment.CANDIDATES). Parts: skram-both-wiz (A), flexy-both-wiz (B); now: subs-both-wiz; measured:
subs-cand-i, -n, -h. Prints per band the measured level, the prediction and their difference, then the largest
difference per candidate.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    takes = al.Takes(sys.argv[1])
    for mic in al.MICS:
        parts = al.pair_parts(takes, mic)
        freqs = parts["freqs"]
        rows = {}
        for key, setting in al.CANDIDATES.items():
            _, measured, _ = takes.transfer(f"subs-cand-{key.lower()}", mic)
            rows[key] = (al.candidate_prediction(parts, setting), measured)
        print(f"=== IN{mic + 1}: measured pair (predicted, difference) in dB")
        print("  band    now      I                    N                    H")
        worst = {key: 0.0 for key in al.CANDIDATES}
        for centre in al.centres(38.0, 165.0):
            mask = al.band(freqs, centre)
            cells = []
            for key, (predicted, measured) in rows.items():
                difference = al.level(measured, mask) - al.level(predicted, mask)
                worst[key] = max(worst[key], abs(difference))
                cells.append(f"{al.level(measured, mask):6.1f} ({al.level(predicted, mask):5.1f}, {difference:+4.1f})")
            print(f"  {centre:4.0f} {al.level(parts['now'], mask):6.1f}  " + "  ".join(cells))
        print("  largest |measured - predicted|: " + ", ".join(f"{key} {value:.1f} dB" for key, value in worst.items()))


if __name__ == "__main__":
    main()
