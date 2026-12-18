"""Run the library low-end self-check with python3 -I tools/library/test-low-end.py."""

import csv
import subprocess
import sys
import tempfile
from pathlib import Path

import numpy as np
from scipy.io import wavfile

sys.path.insert(0, str(Path(__file__).parent))
import low_end  # noqa: E402

RATE = low_end.RATE


def sines(seconds, parts):
    """Sum of sines; parts maps frequency to amplitude."""
    time = np.arange(int(seconds * RATE)) / RATE
    return sum(amplitude * np.sin(2 * np.pi * frequency * time) for frequency, amplitude in parts.items())


def check_difference():
    for target in (0.0, -9.0, -18.0, 4.0):
        samples = sines(30, {20: 0.3 * 10 ** (target / 20), 50: 0.3}).astype(np.float32)
        result = low_end.analyse(samples)
        for prefix in ("track_diff", "block_diff"):
            measured = result[prefix][0]
            assert abs(measured - target) <= 0.5, (prefix, target, measured)
    print("L20 - L50 within 0.5 dB of 0, -9, -18 and +4 dB")


def check_loudest_block():
    quiet = sines(40, {50: 0.3})
    drop = sines(10, {20: 0.5, 50: 0.5})
    samples = np.concatenate([quiet, drop, quiet]).astype(np.float32)
    result = low_end.analyse(samples)
    assert result["block_start_s"] == 40.0, result["block_start_s"]
    assert result["class"] == "strong", result["class"]
    assert result["track_diff"][0] < result["block_diff"][0] - 3, result
    print("loudest block found, a short drop counts as strong")


def check_classes():
    assert low_end.classify(-5.9) == "strong"
    assert low_end.classify(-6.1) == "some"
    assert low_end.classify(-12.0) == "some"
    assert low_end.classify(-19.9) == "little"
    assert low_end.classify(-20.1) == "none"
    assert low_end.classify(None) == "silent"
    print("class edges")


def check_silence_and_short():
    result = low_end.analyse(np.zeros(5 * RATE, dtype=np.float32))
    assert result["class"] == "silent" and result["block_diff"] == [None, None, None], result
    result = low_end.analyse(sines(0.5, {20: 0.3, 50: 0.3}).astype(np.float32))
    assert result["class"] in ("strong", "some"), result["class"]
    print("silence and a 0.5 s file do not crash")


def check_top_hz():
    noise = np.random.default_rng(7).standard_normal(20 * RATE)
    full = low_end.analyse(noise.astype(np.float32) * 0.1)["top_hz"]
    spectrum = np.fft.rfft(noise)
    spectrum[np.fft.rfftfreq(len(noise), 1 / RATE) > 15500] = 0
    cut = low_end.analyse((np.fft.irfft(spectrum, len(noise)) * 0.1).astype(np.float32))["top_hz"]
    assert full >= 22000, full
    assert 15000 <= cut < 17000, cut
    capped = low_end.analyse(noise.astype(np.float32) * 0.1, 44100)["top_hz"]
    assert 21000 <= capped <= 22050, capped
    print(f"top_hz: full band {full:.0f} Hz, cut at 15.5 kHz {cut:.0f} Hz, 44.1 kHz source {capped:.0f} Hz")


def check_end_to_end():
    with tempfile.TemporaryDirectory() as directory:
        root = Path(directory) / "library"
        (root / "Artist A" / "PIONEER").mkdir(parents=True)
        wavfile.write(root / "Artist A" / "deep.wav", 44100, (sines(12, {20: 0.3, 50: 0.3}) * 32000).astype(np.int16))
        wavfile.write(root / "Artist A" / "silent.wav", 44100, np.zeros(44100, dtype=np.int16))
        (root / "Artist A" / "broken.wav").write_bytes(b"not audio")
        (root / "Artist A" / "PIONEER" / "skipped.wav").write_bytes(b"metadata")
        (root / "notes.txt").write_text("not audio")
        output = Path(directory) / "out"
        subprocess.run(
            [sys.executable, "-I", str(Path(low_end.__file__)), str(root), str(output), "--jobs=2"],
            check=True,
            capture_output=True,
        )
        with open(output / "low-end.csv", newline="", encoding="utf-8") as handle:
            rows = {row["path"]: row for row in csv.DictReader(handle)}
        summary = (output / "summary.md").read_text()
        assert (output / "low-end.png").stat().st_size > 0

    assert set(rows) == {"Artist A/deep.wav", "Artist A/silent.wav", "Artist A/broken.wav"}, set(rows)
    assert rows["Artist A/deep.wav"]["class"] == "strong", rows["Artist A/deep.wav"]
    assert rows["Artist A/deep.wav"]["codec"] == "pcm_s16le"
    assert rows["Artist A/silent.wav"]["class"] == "silent"
    assert rows["Artist A/broken.wav"]["class"] == "error" and rows["Artist A/broken.wav"]["error"]
    assert "| 1 | deep |" in summary and "`Artist A/broken.wav`" in summary, summary
    assert "## Method" in summary and "![" in summary
    print("end to end: 3 rows, PIONEER skipped, error row, summary with method, image and top list")


def main():
    check_difference()
    check_loudest_block()
    check_classes()
    check_silence_and_short()
    check_top_hz()
    check_end_to_end()
    print("OK")


if __name__ == "__main__":
    main()
