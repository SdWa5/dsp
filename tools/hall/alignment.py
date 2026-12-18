"""Shared maths of the hall delay scripts (pair_*.py, sub_top*.py, stack_verify.py, group_response.py, delays.py).

Not a script of its own: the entry points import it from their own folder. A set is <set>-r1 … -rN.wav in a take
directory, each WAV holding IN1 to IN6 at 48 kHz; IN1 to IN3 are the mics M1 to M3 and IN6 the reference loopback
of OUT7. The transfer of a mic is H = Gxy / Gxx against IN6 (Welch/CSD, SEGMENT samples, Hann, half overlap),
averaged as complex values over the repeats of a set; its coherence is the smallest γ² of any repeat per bin.

Sum loss of two parts a and b, in dB: 20 log10((|a| + |b|) / |a + b|), 0 where they add in phase, averaged over the
bins of a region with a weight. A delay d of a part multiplies it by e^(−jωd).
"""

from pathlib import Path

import numpy as np
from scipy.io import wavfile
from scipy.signal import csd, welch

RATE = 48000
REFERENCE = 5
MICS = (0, 1, 2)
SEGMENT = 65536
MIN_COHERENCE = 0.9
CALIBRATION_DIR = Path(__file__).resolve().parents[2] / "files" / "calibration"
CALIBRATION_FILES = {1: "match-r1-in2.txt", 2: "match-r1-in3.txt"}

#: Sets of the delay work of 2026-12-18 (docs: the take log context.md of the take directory)
SKRAM = "skram-both-wiz"
FLEXY = "flexy-both-wiz"
SUBS_NOW = "subs-both-wiz"
SUBS_PICK = "subs-cand-i"
TOPS_BEFORE_CUT = "tops-again"
TOPS = "tops-eq-wiz"
STACK = "stack-wiz-aligned"

#: SKRAM's LR24 high-pass on OUT3 and the one candidate H moved it to, Flexy's, in Hz
SKRAM_HIGHPASS = 19.7
FLEXY_HIGHPASS = 35.1

#: Sub pair candidates against the state of subs-both-wiz (SKRAM 192 samples, Flexy normal): extra SKRAM delay in
#: samples, Flexy polarity, SKRAM high-pass. I is the pick (8x8 SKRAM 302 samples, Flexy inverted).
CANDIDATES = {
    "I": dict(delay=110, flexy=-1, highpass=None),
    "N": dict(delay=-106, flexy=1, highpass=None),
    "H": dict(delay=-72, flexy=1, highpass=FLEXY_HIGHPASS),
}

#: Tops delay of the final stack in samples (8.0 ms), and the tops' PEQ cut of tops-eq-wiz
TOPS_DELAY = 384
TOPS_CUT = dict(hz=396.9, db=-6.0, q=0.90)


def set_paths(directory, name):
    """The WAV takes of a set, sorted; stops the script when there is none."""
    paths = sorted(Path(directory).glob(f"{name}-r[0-9].wav"))
    if not paths:
        raise SystemExit(f"STOP: no takes {name}-r*.wav in {directory}")
    return paths


def set_transfer(paths, mic):
    """Frequencies, complex mean transfer over the takes and smallest coherence of any take, for one mic."""
    transfers = []
    coherences = []
    for path in paths:
        rate, data = wavfile.read(path)
        data = data.astype(np.float64)
        reference = data[:, REFERENCE]
        signal = data[:, mic]
        freqs, cross = csd(reference, signal, fs=rate, nperseg=SEGMENT)
        _, auto_reference = welch(reference, fs=rate, nperseg=SEGMENT)
        _, auto_signal = welch(signal, fs=rate, nperseg=SEGMENT)
        transfers.append(cross / auto_reference)
        coherences.append(np.abs(cross) ** 2 / (auto_reference * auto_signal))
    return freqs, np.mean(transfers, axis=0), np.min(coherences, axis=0)


class Takes:
    """Transfers of the sets of one take directory, each set and mic read once."""

    def __init__(self, directory):
        self.directory = Path(directory)
        self._cache = {}

    def transfer(self, name, mic):
        """(freqs, transfer, coherence) of a set and mic, as set_transfer() gives them."""
        key = (name, mic)
        if key not in self._cache:
            self._cache[key] = set_transfer(set_paths(self.directory, name), mic)
        return self._cache[key]


def centres(low, high):
    """Exact third-octave centres 1000 · 2^(n/3) from ca. 1 Hz to 16 kHz within low · 0.95 … high · 1.05."""
    return [1000 * 2 ** (n / 3) for n in range(-30, 14) if low * 0.95 <= 1000 * 2 ** (n / 3) <= high * 1.05]


def band(freqs, centre):
    """The bins of the third octave around centre."""
    return (freqs >= centre * 2 ** (-1 / 6)) & (freqs < centre * 2 ** (1 / 6))


def level(values, mask):
    """Mean power of the masked bins in dB."""
    return 10 * np.log10(np.mean(np.abs(values[mask]) ** 2))


def load_calibration(directory=CALIBRATION_DIR):
    """M2 and M3 onto M1: {mic index: array of [Hz, dB]} from the take-0 match files, as --cal reads them."""
    calibration = {}
    for mic, file_name in CALIBRATION_FILES.items():
        points = []
        for line in Path(directory, file_name).read_text().splitlines():
            parts = line.split()
            if len(parts) == 2 and not line.startswith("*"):
                points.append((float(parts[0]), float(parts[1])))
        calibration[mic] = np.array(points)
    return calibration


def correction(calibration, mic, hz):
    """The dB to subtract from a mic's level at hz, log-interpolated; 0 for M1."""
    if mic not in calibration:
        return 0.0
    table = calibration[mic]
    return float(np.interp(np.log10(hz), np.log10(table[:, 0]), table[:, 1]))


def lr24_highpass(freqs, corner):
    """Linkwitz-Riley 24 dB/oct high-pass: two cascaded 2nd-order Butterworth sections."""
    s = 1j * freqs / corner
    section = s**2 / (s**2 + np.sqrt(2) * s + 1)
    return section**2


def peaking_cut(freqs, hz, db, q):
    """Peaking cut of |db| dB at hz with quality q (a cut only: db ≤ 0)."""
    gain = 10 ** (abs(db) / 20)
    s = 1j * freqs / hz
    return (s**2 + s / q + 1) / (s**2 + s * gain / q + 1)


def delayed(values, freqs, delay_ms):
    """values · e^(−jωd) for a delay d in ms."""
    return values * np.exp(-2j * np.pi * freqs * delay_ms / 1000)


def coherent_weight(*coherences):
    """γ² as weight where every part reaches MIN_COHERENCE, else 0."""
    weight = np.minimum.reduce(coherences)
    return np.where(weight >= MIN_COHERENCE, weight, 0.0)


def loss(a, b, weight):
    """Weighted mean sum loss of a + b in dB."""
    return np.average(20 * np.log10((np.abs(a) + np.abs(b)) / np.abs(a + b)), weights=weight)


def loss_curve(moving, fixed, freqs, weight, delays_ms, polarity=1):
    """Sum loss over the delays: moving delayed by each d (ms) and turned by polarity, against fixed."""
    magnitude = np.abs(moving) + np.abs(fixed)
    omega = 2 * np.pi * freqs
    losses = []
    for delay in delays_ms:
        total = polarity * moving * np.exp(-1j * omega * delay / 1000) + fixed
        losses.append(np.average(20 * np.log10(magnitude / np.abs(total)), weights=weight))
    return np.array(losses)


def local_minima(delays_ms, losses, below):
    """Local minima under a loss as "+d.dd:l.ll" strings."""
    return [
        f"{delays_ms[i]:+.2f}:{losses[i]:.2f}"
        for i in range(1, len(delays_ms) - 1)
        if losses[i] < losses[i - 1] and losses[i] <= losses[i + 1] and losses[i] < below
    ]


def gate(impulse, start, length_ms):
    """Window of the direct sound: 1 ms Hann fade-in ending at start, flat, half-Hann fade over the last third."""
    window = np.zeros(len(impulse))
    fade_in = int(1.0 * RATE / 1000)
    fade_out = int(length_ms / 3 * RATE / 1000)
    flat = int(length_ms * RATE / 1000) - fade_out
    window[start - fade_in:start] = 0.5 * (1 - np.cos(np.pi * np.arange(fade_in) / fade_in))
    window[start:start + flat] = 1.0
    window[start + flat:start + flat + fade_out] = 0.5 * (1 + np.cos(np.pi * np.arange(fade_out) / fade_out))
    return impulse * window


def gate_start(tops_impulse):
    """The gate start of a mic: 3 ms before the tops' peak in the first 100 ms."""
    return int(np.argmax(np.abs(tops_impulse[: RATE // 10]))) - int(3 * RATE / 1000)


def gated(transfer, start, length_ms):
    """A transfer with its impulse response gated."""
    return np.fft.rfft(gate(np.fft.irfft(transfer), start, length_ms))


def pair_parts(takes, mic):
    """Sub pair parts of one mic: freqs, SKRAM, Flexy and their coherences, the pair as set (subs-both-wiz)."""
    freqs, skram, coherence_skram = takes.transfer(SKRAM, mic)
    _, flexy, coherence_flexy = takes.transfer(FLEXY, mic)
    _, now, coherence_now = takes.transfer(SUBS_NOW, mic)
    return dict(freqs=freqs, a=skram, b=flexy, coh_a=coherence_skram, coh_b=coherence_flexy, now=now, coh_now=coherence_now)


def candidate_prediction(parts, setting):
    """The sub pair of a candidate setting, from the measured parts."""
    freqs = parts["freqs"]
    shaped = parts["a"] * np.exp(-1j * 2 * np.pi * freqs * setting["delay"] / RATE)
    if setting["highpass"]:
        with np.errstate(divide="ignore", invalid="ignore"):
            shaped = shaped * lr24_highpass(freqs, setting["highpass"]) / lr24_highpass(freqs, SKRAM_HIGHPASS)
    return shaped + setting["flexy"] * parts["b"]


def sub_top_views(takes, mic, lengths=(15.0, 20.0, 30.0), subs_set=SUBS_PICK, tops_set=TOPS):
    """S (subs_set) and T (tops_set) of one mic, full and gated: {"full" or "20 ms": (S, T)}, freqs, start."""
    freqs, subs, _ = takes.transfer(subs_set, mic)
    _, tops, _ = takes.transfer(tops_set, mic)
    subs_impulse = np.fft.irfft(subs)
    tops_impulse = np.fft.irfft(tops)
    start = gate_start(tops_impulse)
    views = {"full": (subs, tops)}
    for length in lengths:
        views[f"{length:.0f} ms"] = (np.fft.rfft(gate(subs_impulse, start, length)), np.fft.rfft(gate(tops_impulse, start, length)))
    return freqs, views, start
