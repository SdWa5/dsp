"""Compare two takes of the same output and spot: band response per mic, level and arrival.

Usage: python3 -I compare_takes.py <take-a.wav> <take-b.wav>
Each WAV holds IN1 to IN6; IN1 to IN3 are the mics and IN6 is the reference loopback.
The band response is the mic's third-octave level minus the reference's, so a different drive cancels out.
"""

import sys

import numpy as np
from scipy import signal
from scipy.io import wavfile

MICS = 3
REFERENCE = 5
CENTRES = [25, 31.5, 40, 50, 63, 80, 100, 125, 160, 200, 250, 315, 400]
SUMMARY_LOW = 40
SUMMARY_HIGH = 250


def read_take(path):
    rate, data = wavfile.read(path)
    if data.dtype.kind == "i":
        data = data.astype(np.float64) / float(2 ** (8 * data.dtype.itemsize - 1))
    return rate, data.astype(np.float64)


def band_levels(rate, column):
    frequencies, power = signal.welch(column, fs=rate, nperseg=rate)
    step = frequencies[1] - frequencies[0]
    levels = []
    for centre in CENTRES:
        pick = (frequencies >= centre / 2 ** (1 / 6)) & (frequencies < centre * 2 ** (1 / 6))
        levels.append(10 * np.log10(power[pick].sum() * step + 1e-20))
    return np.array(levels)


def correlation_peak(mic, reference, rate, max_seconds=0.2):
    sos = signal.butter(4, [30, 300], btype="bandpass", fs=rate, output="sos")
    mic_band = signal.sosfiltfilt(sos, mic)
    reference_band = signal.sosfiltfilt(sos, reference)
    full = signal.correlate(mic_band, reference_band, mode="full", method="fft")
    lags = signal.correlation_lags(len(mic_band), len(reference_band), mode="full")
    keep = np.abs(lags) <= int(max_seconds * rate)
    full = full[keep]
    lags = lags[keep]
    norm = np.sqrt(np.sum(mic_band ** 2) * np.sum(reference_band ** 2))
    best = int(np.argmax(np.abs(full)))
    return int(lags[best]), float(full[best] / norm)


def rms_db(column):
    return 20 * np.log10(np.sqrt(np.mean(column ** 2)) + 1e-12)


def main():
    rate_a, take_a = read_take(sys.argv[1])
    rate_b, take_b = read_take(sys.argv[2])
    if rate_a != rate_b:
        sys.exit("sample rates differ")
    rate = rate_a

    print(f"reference RMS: A {rms_db(take_a[:, REFERENCE]):.2f} dBFS, B {rms_db(take_b[:, REFERENCE]):.2f} dBFS")

    reference_a = band_levels(rate, take_a[:, REFERENCE])
    reference_b = band_levels(rate, take_b[:, REFERENCE])
    summary_pick = [SUMMARY_LOW <= centre <= SUMMARY_HIGH for centre in CENTRES]

    for mic in range(MICS):
        response_a = band_levels(rate, take_a[:, mic]) - reference_a
        response_b = band_levels(rate, take_b[:, mic]) - reference_b
        difference = response_b - response_a
        print(f"\nIn{mic + 1}: band response (mic minus reference), dB")
        print("   band       A       B   B - A")
        for index, centre in enumerate(CENTRES):
            print(f"{centre:>7}  {response_a[index]:6.1f}  {response_b[index]:6.1f}  {difference[index]:+6.1f}")
        chosen = difference[summary_pick]
        print(
            f"In{mic + 1} {SUMMARY_LOW}-{SUMMARY_HIGH} Hz: mean B - A {chosen.mean():+.2f} dB, "
            f"spread {chosen.min():+.1f} to {chosen.max():+.1f} dB"
        )
        lag_a, r_a = correlation_peak(take_a[:, mic], take_a[:, REFERENCE], rate)
        lag_b, r_b = correlation_peak(take_b[:, mic], take_b[:, REFERENCE], rate)
        print(
            f"In{mic + 1} 30-300 Hz correlation: A lag {lag_a} ({lag_a / rate * 1000:.2f} ms) r {r_a:+.3f}, "
            f"B lag {lag_b} ({lag_b / rate * 1000:.2f} ms) r {r_b:+.3f}"
        )


if __name__ == "__main__":
    main()
