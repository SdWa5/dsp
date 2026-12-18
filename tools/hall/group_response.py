"""Calibrated third-octave response of one take set per mic, relative to each mic's mean over a reference range.

Usage: python3 -I tools/hall/group_response.py <take dir> <set> <from Hz> <to Hz> [ref from Hz] [ref to Hz]

Reference range default 1 to 4 kHz. M2 and M3 lose the take-0 calibration (files/calibration/match-r1-in2.txt,
-in3.txt), as --cal does. * marks a band with mean coherence below 0.9; the last column is the power mean of M1 and
M3, the 5 m spots.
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
    name = sys.argv[2]
    low, high = float(sys.argv[3]), float(sys.argv[4])
    ref_low = float(sys.argv[5]) if len(sys.argv) > 5 else 1000.0
    ref_high = float(sys.argv[6]) if len(sys.argv) > 6 else 4000.0
    calibration = al.load_calibration()
    centres = al.centres(low, high)

    levels = {}
    for mic in al.MICS:
        freqs, transfer, coherence = takes.transfer(name, mic)
        row = []
        for centre in centres:
            mask = al.band(freqs, centre)
            row.append((al.level(transfer, mask) - al.correction(calibration, mic, centre), float(np.mean(coherence[mask]))))
        levels[mic] = row

    reference = {
        mic: float(np.mean([level for (level, _), centre in zip(levels[mic], centres) if ref_low <= centre <= ref_high]))
        for mic in al.MICS
    }
    print(f"{name}: third octaves in dB relative to each mic's {ref_low:.0f}-{ref_high:.0f} Hz mean; * = coherence < 0.9")
    print("    band      M1      M2      M3   power mean M1,M3")
    for index, centre in enumerate(centres):
        cells = []
        for mic in al.MICS:
            level, gamma = levels[mic][index]
            cells.append(f"{level - reference[mic]:+6.1f}{'*' if gamma < 0.9 else ' '}")
        mean = 10 * np.log10(np.mean([10 ** ((levels[mic][index][0] - reference[mic]) / 10) for mic in (0, 2)]))
        print(f"  {centre:6.0f} " + " ".join(cells) + f"   {mean:+6.1f}")


if __name__ == "__main__":
    main()
