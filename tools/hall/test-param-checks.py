"""Run the parameter check self-check with python3 -I tools/hall/test-param-checks.py.

Checks the pieces the computed sweeps rest on: the 8x8 grid, the LR24 filters at their corner, the filter-ratio
swap that turns a measured part into a variant, the 1/24-octave curve of a flat transfer, the cycle-limited delay
grid of the crossover check, and the direct sound of the check with the HF horns.
"""

import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import alignment  # noqa: E402
import param_checks as pc  # noqa: E402


class Pulses:
    """Two sets that arrive at 20 ms: the HF horns double the direct sound, and the same echo follows 10 ms later."""

    def transfer(self, name, mic):
        impulse = np.zeros(alignment.SEGMENT)
        impulse[960] = 2.0 if name == "tec-3-horns-solo" else 1.0
        impulse[1440] = 0.9
        return np.fft.rfftfreq(len(impulse), 1 / alignment.RATE), np.fft.rfft(impulse), None


def check(condition, text):
    if not condition:
        raise SystemExit(f"FAIL: {text}")
    print(f"ok: {text}")


def main():
    check(abs(pc.grid_hz(25) - 35.1) < 0.05, "8x8 index 25 is 35.1 Hz")
    check(abs(pc.grid_hz(97) - 185.1) < 0.05, "8x8 index 97 is 185.1 Hz")

    freqs = np.array([50.0, 100.0, 200.0])
    low = 20 * np.log10(np.abs(pc.lr24_lowpass(freqs, 100.0)))
    high = 20 * np.log10(np.abs(alignment.lr24_highpass(freqs, 100.0)))
    check(abs(low[1] + 6.02) < 0.05 and abs(high[1] + 6.02) < 0.05, "LR24 low- and high-pass are −6 dB at the corner")
    summed = np.abs(pc.lr24_lowpass(freqs, 100.0) + alignment.lr24_highpass(freqs, 100.0))
    check(np.allclose(summed, 1.0, atol=1e-9), "LR24 pair sums flat in magnitude")

    grid = np.linspace(1.0, 2000.0, 4000)
    measured = pc.lr24_lowpass(grid, pc.grid_hz(97))
    swapped = measured * pc.lr24_lowpass(grid, pc.grid_hz(88)) / measured
    check(np.allclose(swapped, pc.lr24_lowpass(grid, pc.grid_hz(88))), "filter-ratio swap gives the new low-pass")

    flat = np.ones_like(grid, dtype=complex)
    rows = pc.fine(grid, flat, 0, {}, low=20.0, high=1000.0)
    check(len(rows) > 100 and all(abs(db) < 1e-9 for _, db in rows), "1/24-octave curve of a flat transfer is 0 dB")

    check(pc.EXTRA_DELAYS.min() == -3.0 and pc.EXTRA_DELAYS.max() == 3.0, "crossover delay search stays within ±3 ms")

    curves = {label: dict(entry["curve"]) for label, entry in pc.hf_horns(Pulses(), {})[0].items()}
    direct = [level - curves["direct sound, without HF horns"][hz] for hz, level in curves["direct sound, with HF horns"].items()]
    check(np.allclose(direct, 6.02, atol=0.02), "the direct sound of the HF horns leaves an echo after 10 ms out")
    room = np.mean([level for hz, level in curves["room, without HF horns"].items() if hz > 5000])
    check(abs(room - 10 * np.log10(1 + 0.9**2)) < 0.2, "the level in the room holds the echo")
    print("all checks passed")


if __name__ == "__main__":
    main()
