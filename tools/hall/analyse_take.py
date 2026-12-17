"""Look inside a measure take: level over time, crackle, correlation and coherence per input.

Usage: python3 -I analyse_take.py <take.wav>
The WAV holds the recorded inputs in the order of --channels, the reference last.
"""

import sys

import numpy as np
from scipy import signal
from scipy.io import wavfile

NAMES = ["In1 (M1)", "In2 (M2)", "In3 (M3)", "In4", "In5", "In6 (ref)"]
REFERENCE = 5


def read_take(path):
    rate, data = wavfile.read(path)
    if data.dtype.kind == "i":
        data = data.astype(np.float64) / float(2 ** (8 * data.dtype.itemsize - 1))
    else:
        data = data.astype(np.float64)
    return rate, data


def print_rms_per_second(rate, data):
    print("\nRMS per second, dBFS")
    print("sec  " + "  ".join(f"{name:>10}" for name in NAMES))
    for start in range(0, data.shape[0] - rate + 1, rate):
        segment = data[start:start + rate]
        rms = np.sqrt(np.mean(segment ** 2, axis=0))
        values = "  ".join(f"{20 * np.log10(value + 1e-12):>10.1f}" for value in rms)
        print(f"{start // rate:>3}  {values}")


def print_jumps(data):
    print("\nlargest sample-to-sample jump against the median jump")
    for index, name in enumerate(NAMES):
        jumps = np.abs(np.diff(data[:, index]))
        ratio = jumps.max() / (np.median(jumps) + 1e-12)
        print(f"{name}: max {jumps.max():.5f}, median {np.median(jumps):.6f}, ratio {ratio:.0f}")


def correlation_peak(first, second, rate, max_seconds=0.2):
    full = signal.correlate(first, second, mode="full", method="fft")
    lags = signal.correlation_lags(len(first), len(second), mode="full")
    keep = np.abs(lags) <= int(max_seconds * rate)
    full = full[keep]
    lags = lags[keep]
    norm = np.sqrt(np.sum(first ** 2) * np.sum(second ** 2))
    best = int(np.argmax(np.abs(full)))
    return int(lags[best]), float(full[best] / norm)


def print_correlations(rate, data):
    sos = signal.butter(4, [30, 300], btype="bandpass", fs=rate, output="sos")
    band = signal.sosfiltfilt(sos, data, axis=0)
    print("\n30-300 Hz correlation peak (lag, normalised r)")
    for index in range(3):
        lag, value = correlation_peak(band[:, index], band[:, REFERENCE], rate)
        print(f"{NAMES[index]} vs ref: lag {lag:>6} ({lag / rate * 1000:7.2f} ms), r {value:+.3f}")
    for index in (1, 2):
        lag, value = correlation_peak(band[:, index], band[:, 0], rate)
        print(f"{NAMES[index]} vs In1: lag {lag:>6} ({lag / rate * 1000:7.2f} ms), r {value:+.3f}")


def print_coherence(rate, data):
    segment_length = 16384
    frequencies, in2_in1 = signal.coherence(data[:, 1], data[:, 0], fs=rate, nperseg=segment_length)
    _, in3_in1 = signal.coherence(data[:, 2], data[:, 0], fs=rate, nperseg=segment_length)
    _, in2_ref = signal.coherence(data[:, 1], data[:, REFERENCE], fs=rate, nperseg=segment_length)
    _, in1_ref = signal.coherence(data[:, 0], data[:, REFERENCE], fs=rate, nperseg=segment_length)
    _, in3_ref = signal.coherence(data[:, 2], data[:, REFERENCE], fs=rate, nperseg=segment_length)
    print(f"\ncoherence (segments of {segment_length} samples)")
    print("  Hz   In2-In1  In3-In1  In1-ref  In2-ref  In3-ref")
    for centre in (40, 50, 63, 80, 100, 125, 160, 200, 250):
        pick = (frequencies > centre / 1.12) & (frequencies < centre * 1.12)
        print(
            f"{centre:>4}     {in2_in1[pick].mean():.2f}     {in3_in1[pick].mean():.2f}"
            f"     {in1_ref[pick].mean():.2f}     {in2_ref[pick].mean():.2f}     {in3_ref[pick].mean():.2f}"
        )


def print_spectrum_peaks(rate, data):
    print("\nstrongest spectral lines of In2 below 400 Hz (Welch, 1 Hz resolution)")
    frequencies, power = signal.welch(data[:, 1], fs=rate, nperseg=rate)
    pick = (frequencies >= 20) & (frequencies <= 400)
    order = np.argsort(power[pick])[::-1][:8]
    for frequency, value in zip(frequencies[pick][order], power[pick][order]):
        print(f"  {frequency:6.1f} Hz  {10 * np.log10(value + 1e-20):7.1f} dB")


def main():
    rate, data = read_take(sys.argv[1])
    seconds = data.shape[0] / rate
    print(f"rate {rate}, samples {data.shape[0]}, seconds {seconds:.2f}, channels {data.shape[1]}")
    print_rms_per_second(rate, data)
    print_jumps(data)
    print_correlations(rate, data)
    print_coherence(rate, data)
    print_spectrum_peaks(rate, data)


if __name__ == "__main__":
    main()
