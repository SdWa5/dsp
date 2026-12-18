"""Run the set plot self-check with python3 -I tools/hall/test-plot-sets.py."""

import subprocess
import sys
import tempfile
from pathlib import Path

import numpy as np
from scipy.io import wavfile

sys.path.insert(0, str(Path(__file__).parent))
import plot_sets  # noqa: E402


def write_take(path, source, gain, delay=0):
    """A WAV of IN1 to IN6 with the reference on IN6 and every mic at gain times the reference, delay samples late."""
    data = np.zeros((len(source), 6), dtype=np.float32)
    data[:, 5] = source
    data[:, :3] = gain * np.roll(source, delay)[:, None]
    wavfile.write(path, plot_sets.al.RATE, data)


def check(condition, message):
    if not condition:
        raise SystemExit(f"FAIL: {message}")


def main():
    widths = [plot_sets.smoothing_width(hz) for hz in (50, 100, 1000, 10000, 20000)]
    check(np.allclose(widths, [1 / 24, 1 / 24, 1 / 6, 1 / 3, 1 / 3]), f"smoothing widths {widths}")
    check(1 / 6 < plot_sets.smoothing_width(3000) < 1 / 3, "width between the knots is interpolated")
    print("smoothing width: 1/24 to 100 Hz, 1/6 at 1 kHz, 1/3 from 10 kHz, interpolated between")

    freqs = np.linspace(0, 24000, 32769)
    points, levels = plot_sets.smoothed_db(freqs, np.full(len(freqs), 0.5 + 0j), 100, 20000)
    check(abs(points[0] - 100) < 1e-9 and points[-1] <= 20000, "points span low to high")
    check(np.allclose(np.diff(np.log2(points)), 1 / 48), "points 1/48 octave apart")
    check(np.allclose(levels, 20 * np.log10(0.5), atol=1e-6), "flat transfer stays flat")
    print("smoothed_db: 1/48-octave points, a flat transfer stays at its level")

    check(plot_sets.parse_series("Tecnare 3 = with=tec-3-horns@dashed")
          == ("Tecnare 3 = with", "tec-3-horns", None, True, 0.0), "label may hold '=', @dashed is read")
    check(plot_sets.parse_series("horns=a~b@gate3@dashed") == ("horns", "a", "b", True, 3.0),
          "~ names the set to subtract, @gate reads milliseconds, flags in any order")
    for bad in ("x=a~", "x=~b", "x=a@gate", "x=a@gate0", "x=a@bold"):
        try:
            plot_sets.parse_series(bad)
        except SystemExit as stop:
            check(str(stop).startswith("STOP:"), f"'{bad}' stops with STOP")
        else:
            check(False, f"'{bad}' is refused")
    rows = plot_sets.parse_rows([["A|m1|m2|m3", "x=one", "y=two"], ["B|m1|m2|m3", "y=two", "z=three"]])
    palette = plot_sets.colours(rows)
    check(list(palette) == ["x", "y", "z"] and palette["y"] == plot_sets.SLOTS[1], "colour follows the label")
    spread = plot_sets.spread([0.0, 0.1, 5.0], 1.0)
    check(np.allclose(spread, [0.0, 1.0, 5.0]), f"end labels pushed apart {spread}")
    print("parsing: labels keep their slot across rows; end labels keep a gap")

    with tempfile.TemporaryDirectory() as directory:
        source = np.random.default_rng(7).standard_normal(2 * plot_sets.al.SEGMENT)
        for repeat in (1, 2):
            write_take(Path(directory, f"loud-r{repeat}.wav"), source, 2.0)
        write_take(Path(directory, "quiet.wav"), source, 0.5)
        late = int(0.005 * plot_sets.al.RATE)
        write_take(Path(directory, "loud-late.wav"), source, 2.0, late)
        write_take(Path(directory, "quiet-late.wav"), source, 0.5, late)

        calibration = {}
        _, loud = plot_sets.mic_curve(directory, "loud", 0, calibration, 200, 10000)
        _, quiet = plot_sets.mic_curve(directory, "quiet", 0, calibration, 200, 10000)
        check(np.allclose(loud, 20 * np.log10(2.0), atol=0.05), "repeats: level of the gain")
        check(np.allclose(loud - quiet, 20 * np.log10(4.0), atol=0.05), "single WAV: 12 dB below the repeats")
        print("mic_curve: repeats and a single WAV, gain read back within 0.05 dB")

        calibration = {0: np.array([[100.0, 5.0], [20000.0, 5.0]])}
        _, difference = plot_sets.mic_curve(directory, "loud", 0, calibration, 200, 10000, minus="quiet")
        check(np.allclose(difference, 20 * np.log10(4.0), atol=0.05), "difference: 12 dB, calibration cancels")
        _, gated = plot_sets.mic_curve(directory, "loud-late", 0, {}, 1000, 10000, minus="quiet-late",
                                       gate_ms=3.0)
        check(np.allclose(gated, 20 * np.log10(4.0), atol=0.05), f"gated difference: 12 dB, got {gated[:3]}")
        _, direct = plot_sets.mic_curve(directory, "loud-late", 0, {}, 1000, 10000, gate_ms=3.0)
        check(np.allclose(direct, 20 * np.log10(2.0), atol=0.1), f"gate keeps the peak: 6 dB, got {direct[:3]}")
        check(plot_sets.difference_bound([("x", None, np.array([-0.5, 7.2]), None, False)]) == 9.0,
              "difference panel: largest deviation rounded up to 3 dB")
        check(plot_sets.difference_bound([("x", None, np.array([1.0]), None, False)]) == 6.0,
              "difference panel: at least 6 dB")
        print("mic_curve: a difference reads 12 dB, also gated, and skips the calibration")

        out = Path(directory, "plot.png")
        result = subprocess.run(
            [sys.executable, "-I", str(Path(__file__).parent / "plot_sets.py"), str(out), "--title", "self-check",
             "--dir", directory, "--split", "2510", "--row", "row|M1|M2|M3", "loud=loud", "quiet=quiet@dashed"],
            capture_output=True, text=True, check=False,
        )
        check(result.returncode == 0, f"plot run failed: {result.stderr[-400:]}")
        check(out.exists() and out.read_bytes()[:8] == b"\x89PNG\r\n\x1a\n", "PNG written")
        out.unlink()
        result = subprocess.run(
            [sys.executable, "-I", str(Path(__file__).parent / "plot_sets.py"), str(out), "--title", "self-check",
             "--dir", directory, "--low", "1000", "--row", "row|M1|M2|M3", "full=loud-late~quiet-late",
             "direct=loud-late~quiet-late@gate3@dashed"],
            capture_output=True, text=True, check=False,
        )
        check(result.returncode == 0 and out.exists(), f"difference plot failed: {result.stderr[-400:]}")
        missing = subprocess.run(
            [sys.executable, "-I", str(Path(__file__).parent / "plot_sets.py"), str(out), "--title", "x",
             "--dir", directory, "--row", "row|M1|M2|M3", "gone=gone"],
            capture_output=True, text=True, check=False,
        )
        check(missing.returncode != 0 and "STOP: no takes gone" in missing.stderr, "missing set stops")
        print("end to end: PNG written; a missing set stops with STOP")
    print("OK")


if __name__ == "__main__":
    main()
