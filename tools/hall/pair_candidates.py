"""Per band: the measured sub pair against candidate settings computed from the measured parts.

Usage: python3 -I tools/hall/pair_candidates.py <take dir>

Parts: skram-both-wiz (A, OUT3 alone), flexy-both-wiz (B, OUT4 alone), subs-both-wiz (the pair as set), 40 to
160 Hz. Candidates: N = A normal, best delay; I = A inverted, best delay; H = A's LR24 high-pass moved from 19.7 to
35.1 Hz (Flexy's), then the best polarity and delay.
"""

import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402

LOW, HIGH = 40.0, 160.0
DELAYS = np.arange(-15.0, 15.0001, 0.05)


def best(a, b, freqs, weight, polarities=(1, -1)):
    """(loss, polarity, delay ms) of the smallest sum loss of polarity · a delayed against b."""
    results = []
    for polarity in polarities:
        losses = al.loss_curve(a, b, freqs, weight, DELAYS, polarity)
        results += [(loss, polarity, delay) for loss, delay in zip(losses, DELAYS)]
    return min(results)


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    takes = al.Takes(sys.argv[1])
    probe = np.array([39.4, 50.0])
    phase_shift = np.degrees(np.angle(al.lr24_highpass(probe, al.FLEXY_HIGHPASS) / al.lr24_highpass(probe, al.SKRAM_HIGHPASS)))
    print(f"filter model: moving an LR24 high-pass from 19.7 to 35.1 Hz turns the phase by {phase_shift[0]:+.0f} deg at 39 Hz, {phase_shift[1]:+.0f} deg at 50 Hz")

    for mic in al.MICS:
        parts = al.pair_parts(takes, mic)
        freqs = parts["freqs"]
        region = (freqs >= LOW) & (freqs <= HIGH)
        weight = al.coherent_weight(parts["coh_a"][region], parts["coh_b"][region])
        f = freqs[region]
        a_r, b_r = parts["a"][region], parts["b"][region]
        a_h = a_r * al.lr24_highpass(f, al.FLEXY_HIGHPASS) / al.lr24_highpass(f, al.SKRAM_HIGHPASS)

        candidates = {}
        for key, moving, polarities in (("N", a_r, (1,)), ("I", a_r, (-1,)), ("H", a_h, (1, -1))):
            loss, polarity, delay = best(moving, b_r, f, weight, polarities)
            candidates[key] = (loss, polarity, delay, polarity * al.delayed(moving, f, delay) + b_r)

        print(f"=== IN{mic + 1}")
        for key, (loss, polarity, delay, _) in candidates.items():
            word = "normal" if polarity == 1 else "inverted"
            print(f"  {key}: SKRAM {word}, extra delay {delay:+.2f} ms, sum loss {loss:.2f} dB")
        print("  band  SKRAM  power  now(measured)     N      I      H  (H: SKRAM alone with the 35 Hz high-pass)")
        for centre in al.centres(LOW, HIGH):
            mask = al.band(f, centre)
            full = al.band(freqs, centre)
            power = 10 * np.log10(np.mean(np.abs(a_r[mask]) ** 2 + np.abs(b_r[mask]) ** 2))
            row = [al.level(a_r, mask), power, al.level(parts["now"], full)]
            row += [al.level(candidates[key][3], mask) for key in ("N", "I", "H")]
            row.append(al.level(a_h, mask))
            print(f"  {centre:4.0f} " + " ".join(f"{value:6.1f}" for value in row))


if __name__ == "__main__":
    main()
