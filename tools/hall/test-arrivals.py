"""Run the arrival cross-check self-check with python3 -I tools/hall/test-arrivals.py."""

import json
import struct
import sys
import tempfile
from pathlib import Path

import numpy as np
from scipy.io import wavfile

sys.path.insert(0, str(Path(__file__).parent))
import arrivals  # noqa: E402

RATE = arrivals.al.RATE
MIC_DELAYS = (96, 240, 480)
ECHO_DELAY = 150
ECHO_GAIN = 0.3


def check(condition, message):
    if not condition:
        raise SystemExit(f"FAIL: {message}")


def delayed(source, samples):
    out = np.zeros(len(source))
    out[samples:] = source[: len(source) - samples]
    return out


def write_take(path, source):
    """IN1 to IN3 the reference delayed by MIC_DELAYS plus a weaker echo ECHO_DELAY later, IN6 the reference."""
    data = np.zeros((len(source), 6), dtype=np.float32)
    data[:, 5] = source
    for mic, samples in enumerate(MIC_DELAYS):
        data[:, mic] = 0.5 * delayed(source, samples) + ECHO_GAIN * 0.5 * delayed(source, samples + ECHO_DELAY)
    wavfile.write(path, RATE, data)


def check_arrivals(directory):
    source = np.random.default_rng(11).standard_normal(3 * arrivals.al.SEGMENT)
    paths = []
    for repeat in (1, 2):
        path = Path(directory, f"synthetic-r{repeat}.wav")
        write_take(path, source)
        paths.append(path)
    found = arrivals.set_arrivals(paths)
    one_sample = 1000 / RATE
    for mic, samples in enumerate(MIC_DELAYS):
        expected = samples / RATE * 1000
        for band in ("full", "3-12k"):
            measured = found[mic][band]["ms"]
            check(abs(measured - expected) < one_sample, f"M{mic + 1} {band}: {measured:.4f} ms, expected {expected:.4f}")
        check(found[mic]["coherence"] > 0.9, f"M{mic + 1} coherence {found[mic]['coherence']}")
    print("set_arrivals: three mics at 2, 5 and 10 ms with a weaker echo, found within one sample in full and 3-12 kHz")


def check_dump(directory):
    data = bytearray(1277)
    struct.pack_into("<H", data, 606 + 76 * 2 + 72, 302)
    struct.pack_into("<H", data, 606 + 76 * 5 + 72, 384)
    path = Path(directory, "8x8-test.bin")
    path.write_bytes(bytes(data))
    delays = arrivals.output_delays(path)
    check(abs(delays["Out3"] - 302 / 48) < 1e-9 and abs(delays["Out6"] - 8.0) < 1e-9 and delays["Out1"] == 0, f"dump delays {delays}")
    print("output_delays: Out3 302 and Out6 384 samples decoded from a dump")


def dcx_state(muted):
    return {"values": {"outputs": {str(n): {"mute": str(n) in muted} for n in range(1, 7)}}}


def check_classify(directory):
    directory = Path(directory)
    linked = {"played": ["Out5", "Out6", "Out7"], "notes": ["Out5, Out6 are linked and play together."]}
    kind = arrivals.classify("tec-9", linked, directory)
    check(kind["linked"] and kind["mixed"] and "no dcx-before-tec-9.json" in kind["note"], f"link note flags a mix {kind}")

    unnoted = {"played": ["Out5", "Out6", "Out7"], "notes": []}
    kind = arrivals.classify("tec-8", unnoted, directory)
    check(kind["linked"] and kind["mixed"], f"a tec set playing two box outputs is linked {kind}")

    tops = arrivals.classify("tops-9", unnoted, directory)
    check(not tops["linked"], f"tops play two outputs by name {tops}")

    (directory / "dcx-before-tec-7.json").write_text(json.dumps(dcx_state({"3", "4"})))
    kind = arrivals.classify("tec-7", linked, directory)
    check(kind["linked"] and not kind["mixed"] and kind["single_by_dcx"] and kind["sounding"] == ["Out5"], f"DCX mutes Top R {kind}")

    (directory / "dcx-before-tec-6.json").write_text(json.dumps(dcx_state({"1"})))
    kind = arrivals.classify("tec-6", linked, directory)
    check(kind["mixed"], f"one muted way leaves both boxes {kind}")

    (directory / "dcx-tec-5-hf.json").write_text(json.dumps(dcx_state({"1", "3", "4"})))
    kind = arrivals.classify("tec-5-hf", linked, directory)
    check(kind["single_by_dcx"] and kind["sounding"] == ["Out5"] and "dcx-tec-5-hf.json" in kind["note"], f"way-run state of -hf {kind}")
    (directory / "dcx-tec-5-full.json").write_text(json.dumps(dcx_state({"1", "2"})))
    kind = arrivals.classify("tec-5", linked, directory)
    check(kind["single_by_dcx"] and kind["sounding"] == ["Out6"] and "dcx-tec-5-full.json" in kind["note"], f"way-run state of the full set {kind}")
    print("classify: link note and extra outputs flag a mix; DCX mutes of the other box make it a single box,"
          " also from the way-run state names")


def check_fit():
    truth = dict(c=338.0, latency={"16./17.12.": 1.5, "18.12.": 1.3}, P2=(-262.0, 410.0), P3=(0.0, 985.0))
    sources = [(0.0, 0.0, 36.0), (-25.0, 0.0, 156.1), (25.0, 0.0, 156.1), (-116.4, 0.0, 78.6)]
    real = dict(arrivals.POSITIONS)
    real["P2"] = (*truth["P2"], 160.0)
    real["P3"] = (*truth["P3"], 160.0)
    observations = []
    for day, positions in (("16./17.12.", ("F1", "F2", "F3")), ("18.12.", ("take 0", "P1", "P2", "P3"))):
        for index, source in enumerate(sources):
            for mic, position in enumerate(positions):
                distance = np.linalg.norm(np.array(real[position]) - np.array(source))
                delay = 8.0 if index % 2 else 0.0
                measured = distance / (truth["c"] * 100) * 1000 + delay + truth["latency"][day]
                observations.append(arrivals.Observation(f"s{index}", mic % 3, measured, [source], position, delay, day))
    mixed = arrivals.Observation("mixed", 0, 99.0, [sources[0]], "P1", 0.0, "18.12.", fitted=False)
    values, _, rms = arrivals.fit(observations + [mixed])
    check(abs(values["c"] - truth["c"]) < 0.05, f"c {values['c']:.3f}")
    for day, latency in truth["latency"].items():
        check(abs(values[f"latency {day}"] - latency) < 0.001, f"latency {day} {values[f'latency {day}']:.4f}")
    p2 = np.array([values["P2 x"], values["P2 y"]])
    check(np.linalg.norm(p2 - np.array(truth["P2"])) < 1.0, f"P2 {p2}")
    check(abs(values["P3 y"] - truth["P3"][1]) < 1.0, f"P3 y {values['P3 y']:.2f}")
    check(rms < 1e-4 and mixed.residual > 50, f"rms {rms}, unfitted residual {mixed.residual}")
    print(f"fit: c, two latencies and P2 moved 43 cm recovered (P2 within {np.linalg.norm(p2 - np.array(truth['P2'])):.3f} cm); unfitted rows only get residuals")


def main():
    with tempfile.TemporaryDirectory() as directory:
        check_arrivals(directory)
        check_dump(directory)
        check_classify(directory)
    check_fit()
    print("OK")


if __name__ == "__main__":
    main()
