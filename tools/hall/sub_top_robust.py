"""Loss of S + T at chosen tops delays (tops normal), per mic, for 15/20/30 ms gates and the full response.

Usage: python3 -I tools/hall/sub_top_robust.py <take dir> <delay ms>...
       e.g. python3 -I tools/hall/sub_top_robust.py files/measurements/2026-12-16-egitlweg-6-hall 8.0 0

S = subs-cand-i, T = tops-eq-wiz, 100 to 350 Hz, weight 1/f, gate as in sub_top_gated.py. The last two columns are
the mean over the gated views of all mics and the mean of the full responses.
"""

import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402

LABELS = ["15 ms", "20 ms", "30 ms", "full"]


def main():
    if len(sys.argv) < 3:
        raise SystemExit(__doc__)
    takes = al.Takes(sys.argv[1])
    candidates = [float(value) for value in sys.argv[2:]]
    views = {}
    for mic in al.MICS:
        freqs, views[mic], _ = al.sub_top_views(takes, mic)
    region = (freqs >= 100) & (freqs <= 350)
    f = freqs[region]
    print("delay  " + "  ".join(f"M{mic + 1} " + "/".join(label.replace(" ms", "") for label in LABELS) for mic in al.MICS) + "   mean gated  mean full")
    for delay in candidates:
        cells = []
        gated, full = [], []
        for mic in al.MICS:
            values = []
            for label in LABELS:
                s, t = (v[region] for v in views[mic][label])
                loss = al.loss(s, al.delayed(t, f, delay), 1 / f)
                values.append(loss)
                (full if label == "full" else gated).append(loss)
            cells.append("/".join(f"{v:.2f}" for v in values))
        print(f"{delay:5.2f}  " + "  ".join(cells) + f"   {np.mean(gated):.2f}        {np.mean(full):.2f}")


if __name__ == "__main__":
    main()
