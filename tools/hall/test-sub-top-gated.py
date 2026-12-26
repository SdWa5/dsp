"""Run the self-check of the tops delay check with python3 -I tools/hall/test-sub-top-gated.py.

Synthetic takes of an LR24 crossover at 185 Hz, whose two ways add without loss when they arrive together: the check
finds by how much the tops come late or early, per mic and from every repeat, keeps a delay that already fits, and
its predicted change of the stack is the one of the shifted takes.
"""

import contextlib
import io
import sys
import tempfile
from pathlib import Path

import numpy as np
from scipy.io import wavfile

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402
import sub_top_gated as tool  # noqa: E402
from param_checks import lr24_lowpass  # noqa: E402

CROSSOVER = 185.0
ARRIVAL_MS = 20.0
REPEATS = 3


def check(condition, text):
    if not condition:
        raise SystemExit(f"FAIL: {text}")
    print(f"ok: {text}")


def write_set(directory, name, way, late_ms):
    """Takes of one way of the crossover, late by the given ms at each mic, each repeat with noise of its own."""
    for repeat in range(1, REPEATS + 1):
        source = np.random.default_rng(repeat).standard_normal(3 * al.SEGMENT)
        spectrum = np.fft.rfft(source)
        freqs = np.fft.rfftfreq(len(source), 1 / al.RATE)
        data = np.zeros((len(source), al.REFERENCE + 1), dtype=np.float32)
        data[:, al.REFERENCE] = source
        for mic, late in zip(al.MICS, late_ms):
            data[:, mic] = np.fft.irfft(al.delayed(spectrum * way(freqs, CROSSOVER), freqs, ARRIVAL_MS + late))
        wavfile.write(Path(directory) / f"{name}-r{repeat}.wav", al.RATE, data)


def printed(directory, *sets):
    """What the script prints for named sets."""
    output = io.StringIO()
    arguments, sys.argv = sys.argv, ["sub_top_gated.py", str(directory), *sets]
    try:
        with contextlib.redirect_stdout(output):
            tool.main()
    finally:
        sys.argv = arguments
    return output.getvalue()


def check_cycle():
    """Losses with a deeper dip one cycle before the set delay, as in the graph of the Krampustek page"""
    delays = np.round(np.arange(-7.0, 3.0001, 0.05), 2)
    losses = np.minimum(1 + np.abs(delays + 1), np.abs(delays + 5.5))
    check(tool.best_delays([losses], delays) == [(-1.0, 2.0, 1.0)], "the best delay stays within the cycle of the set one")


def main():
    check_cycle()
    with tempfile.TemporaryDirectory() as directory:
        write_set(directory, "subs", lr24_lowpass, (0.0, 0.0, 0.0))
        write_set(directory, "tops-late", al.lr24_highpass, (1.0, 2.0, 1.5))
        write_set(directory, "tops-fit", al.lr24_highpass, (0.0, 0.0, 0.0))
        subs, late, fit = (al.set_paths(directory, name) for name in ("subs", "tops-late", "tops-fit"))

        rows = tool.delay_check(subs, late)
        check(np.allclose([row[0] for row in rows], (-1.0, -2.0, -1.5, -1.5), atol=0.1), "late tops: each mic and the mean ask for them earlier by as much")
        check(all(now > there for _, now, there in rows), "the loss falls at the best delay")
        check(all(abs(delay) <= 0.05 and now < 0.1 for delay, now, _ in tool.delay_check(subs, fit)), "tops in time: no change and no loss")

        takes = al.Takes(directory)
        change = dict(tool.stack_change(takes, "subs", "tops-late", 0, -1.0))
        freqs, low, _ = takes.transfer("subs", 0)
        _, late_way, _ = takes.transfer("tops-late", 0)
        _, fitting_way, _ = takes.transfer("tops-fit", 0)
        for centre, db in change.items():
            mask = al.band(freqs, centre)
            measured = al.level(low + fitting_way, mask) - al.level(low + late_way, mask)
            check(abs(db - measured) < 0.1, f"{centre:.0f} Hz: the predicted change is the one of the takes in time")

        text = printed(directory, "subs", "tops-late")
        check("set the tops delay -72 samples" in text, "late tops: the script names the change in samples")
        check(text.count("-1.50") >= 1 + REPEATS, "it shows the result of every repeat")
        text = printed(directory, "subs", "tops-fit")
        check("keep the delay" in text and "set the tops delay" not in text, "tops in time: the script keeps the delay")

        for sets, reason in ((("subs",), "Usage"), (("subs", "tops-missing"), "no takes tops-missing")):
            try:
                printed(directory, *sets)
            except SystemExit as stop:
                check(reason in str(stop), f"{len(sets)} set(s), one missing: it stops with the reason")
            else:
                check(False, f"stops without the sets {sets}")
    print("all checks passed")


if __name__ == "__main__":
    main()
