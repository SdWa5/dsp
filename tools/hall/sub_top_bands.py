"""Third-octave levels of S + T for tops delay 0 and a chosen delay, full response and 15 ms gate, per mic.

Usage: python3 -I tools/hall/sub_top_bands.py <take dir> <delay ms>

S = subs-cand-i, T = tops-eq-wiz, 125 to 630 Hz, gate as in sub_top_gated.py. Uncalibrated levels.
"""

import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402


def main():
    if len(sys.argv) < 3:
        raise SystemExit(__doc__)
    takes = al.Takes(sys.argv[1])
    delay = float(sys.argv[2])
    for mic in al.MICS:
        freqs, views, _ = al.sub_top_views(takes, mic, (15.0,))
        subs, tops = views["full"]
        subs_gated, tops_gated = views["15 ms"]
        shift = np.exp(-2j * np.pi * freqs * delay / 1000)
        print(f"M{mic + 1}  band   full: S     T    now   +{delay}   gated: S     T    now   +{delay}")
        for centre in al.centres(125, 630):
            mask = al.band(freqs, centre)
            full = [al.level(v, mask) for v in (subs, tops, subs + tops, subs + tops * shift)]
            gated = [al.level(v, mask) for v in (subs_gated, tops_gated, subs_gated + tops_gated, subs_gated + tops_gated * shift)]
            print(f"    {centre:5.0f}      " + " ".join(f"{v:5.1f}" for v in full) + "          " + " ".join(f"{v:5.1f}" for v in gated))


if __name__ == "__main__":
    main()
