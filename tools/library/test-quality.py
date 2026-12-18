"""Run the library quality self-check with python3 -I tools/library/test-quality.py."""

import csv
import subprocess
import sys
import tempfile
from pathlib import Path

import numpy as np
from scipy.io import wavfile

sys.path.insert(0, str(Path(__file__).parent))
import quality  # noqa: E402

RATE = 48000


def sine(seconds, frequency, amplitude):
    time = np.arange(int(seconds * RATE)) / RATE
    return amplitude * np.sin(2 * np.pi * frequency * time)


def write(path, samples):
    """A float32 WAV, mono for a 1-D array, one column per channel otherwise."""
    wavfile.write(path, RATE, np.asarray(samples, dtype=np.float32))
    return path


def check_loudness(directory):
    """A 1 kHz sine at full scale (-3.01 dBFS RMS) is -3.0 LUFS mono per BS.1770; -12 dB and stereo shift it."""
    cases = [
        ("full.wav", sine(20, 1000, 1.0), -3.0),
        ("minus12.wav", sine(20, 1000, 10 ** (-12 / 20)), -15.0),
        ("stereo.wav", np.column_stack([sine(20, 1000, 10 ** (-12 / 20))] * 2), -12.0),
    ]
    for name, samples, expected in cases:
        row = quality.process(write(directory / name, samples), directory)
        assert not row["error"], row
        assert abs(row["lufs"] - expected) <= 0.5, (name, expected, row["lufs"])
    print("LUFS of 1 kHz sines within 0.5 LU of -3.0, -15.0 and -12.0 (stereo)")


def check_clipping(directory):
    clipped = quality.process(write(directory / "clipped.wav", np.clip(sine(20, 100, 2.0), -1, 1)), directory)
    clean = quality.process(write(directory / "clean.wav", sine(20, 100, 0.5)), directory)
    rows = [clipped, clean]
    quality.assign_flags(rows, {})
    assert clipped["clip_runs_per_min"] >= 11000, clipped
    assert "clipped" in clipped["flags"].split(), clipped
    assert clean["clip_runs"] == 0 and "clipped" not in clean["flags"].split(), clean
    assert abs(clean["sample_peak_dbfs"] - (-6.02)) <= 0.05, clean
    print(f"clipped sine {clipped['clip_runs_per_min']:.0f} runs/min and flagged, clean sine 0 runs, peak -6.02 dBFS")


def check_counter_chunks():
    """A run split over two chunks counts once; runs shorter than CLIP_RUN do not count."""
    counter = quality.ClipCounter()
    for chunk in ([0, 1, 1], [1, 0, 1, 1], [0, 1], [1, 1]):
        counter.feed(np.array(chunk, dtype=np.float32).reshape(-1, 1))
    counter.finish()
    assert counter.runs == 2 and counter.frames == 11, (counter.runs, counter.frames)
    stereo = quality.ClipCounter()
    stereo.feed(np.array([[1, 0], [0, -1], [1, 0], [0, 0]], dtype=np.float32))
    stereo.finish()
    assert stereo.runs == 1 and stereo.peak == 1.0, stereo.runs
    print("clip runs across chunk edges and channels")


def check_flags():
    def row(**values):
        base = {field: "" for field in quality.FIELDS}
        base.update(path=str(len(values)) + str(values), sample_rate="48000", lufs=-8.0, true_peak_dbtp=-1.0,
                    plr_db=7.0, clip_runs_per_min=0.0)
        base.update(values)
        return base

    rows = [row(), row(), row(), row(lufs=-14.1, plr_db=13.0), row(lufs=-1.9, true_peak_dbtp=0.6, plr_db=2.5),
            row(lufs=-14.0), row(path="cut", sample_rate="44100"), row(path="low rate", sample_rate="32000")]
    median = quality.assign_flags(rows, {"cut": 16000, "low rate": 15000})
    assert median == -8.0, median
    assert [item["flags"] for item in rows] == ["", "", "", "quiet", "hot crushed loud", "", "lossy", ""], rows
    print("flag edges: quiet, loud (6 LU), hot, crushed, lossy only at >= 44.1 kHz")


def check_silence(directory):
    row = quality.process(write(directory / "silence.wav", np.zeros(5 * RATE)), directory)
    assert not row["error"], row
    assert row["clip_runs"] == 0 and row["true_peak_dbtp"] == "" and row["sample_peak_dbfs"] == "", row
    print(f"silence: no crash, LUFS {row['lufs']}, no peak")


def check_end_to_end():
    with tempfile.TemporaryDirectory() as directory:
        root = Path(directory) / "library"
        (root / "Artist A" / "PIONEER").mkdir(parents=True)
        write(root / "Artist A" / "clean.wav", np.column_stack([sine(12, 440, 0.3)] * 2))
        write(root / "Artist A" / "clipped.wav", np.clip(sine(12, 100, 2.0), -1, 1))
        (root / "Artist A" / "broken.wav").write_bytes(b"not audio")
        (root / "Artist A" / "PIONEER" / "skipped.wav").write_bytes(b"metadata")
        top_hz = Path(directory) / "low-end.csv"
        top_hz.write_text("path,top_hz\nArtist A/clean.wav,15000\nArtist A/clipped.wav,23000\n")
        output = Path(directory) / "out"
        subprocess.run(
            [sys.executable, "-I", str(Path(quality.__file__)), str(root), str(output), "--jobs=2",
             f"--top-hz={top_hz}"],
            check=True,
            capture_output=True,
        )
        with open(output / "quality.csv", newline="", encoding="utf-8") as handle:
            rows = {row["path"]: row for row in csv.DictReader(handle)}
        summary = (output / "summary.md").read_text()

    assert set(rows) == {"Artist A/clean.wav", "Artist A/clipped.wav", "Artist A/broken.wav"}, set(rows)
    # A sine's PLR is about 3 dB, so the clean file is also crushed.
    assert rows["Artist A/clean.wav"]["flags"] == "lossy crushed", rows["Artist A/clean.wav"]
    assert "clipped" in rows["Artist A/clipped.wav"]["flags"].split(), rows["Artist A/clipped.wav"]
    assert rows["Artist A/broken.wav"]["error"] and not rows["Artist A/broken.wav"]["flags"]
    assert "| lossy | top_hz < 17 kHz" in summary and "### clipped (1)" in summary, summary
    assert "`Artist A/broken.wav`" in summary and "## Method" in summary, summary
    print("end to end: 3 rows, PIONEER skipped, top_hz from CSV, error row, summary with flags")


def main():
    with tempfile.TemporaryDirectory() as directory:
        check_loudness(Path(directory))
        check_clipping(Path(directory))
        check_silence(Path(directory))
    check_counter_chunks()
    check_flags()
    check_end_to_end()
    print("OK")


if __name__ == "__main__":
    main()
