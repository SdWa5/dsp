"""Third-octave band SNR of a take against a silence recording, per mic.

Usage: python3 -I band_snr.py <take.wav> <silence.wav>
Both WAVs hold the inputs from IN1 upwards; the mics are IN1 to IN3.
"""

import sys

import numpy as np
from scipy import signal
from scipy.io import wavfile

CENTRES = [25, 31.5, 40, 50, 63, 80, 100, 125, 160, 200, 250, 315, 400, 500, 630, 800, 1000]
MICS = 3


def read_wav(path):
    rate, data = wavfile.read(path)
    if data.dtype.kind == "i":
        data = data.astype(np.float64) / float(2 ** (8 * data.dtype.itemsize - 1))
    return rate, data.astype(np.float64)


def band_levels(rate, column):
    frequencies, power = signal.welch(column, fs=rate, nperseg=rate)
    levels = []
    for centre in CENTRES:
        low = centre / 2 ** (1 / 6)
        high = centre * 2 ** (1 / 6)
        pick = (frequencies >= low) & (frequencies < high)
        band_power = power[pick].sum() * (frequencies[1] - frequencies[0])
        levels.append(10 * np.log10(band_power + 1e-20))
    return np.array(levels)


def main():
    take_rate, take = read_wav(sys.argv[1])
    silence_rate, silence = read_wav(sys.argv[2])
    if take_rate != silence_rate:
        sys.exit("sample rates differ")

    print("band     take dBFS (In1 In2 In3)     silence dBFS (In1 In2 In3)     SNR dB (In1 In2 In3)")
    take_levels = [band_levels(take_rate, take[:, mic]) for mic in range(MICS)]
    silence_levels = [band_levels(silence_rate, silence[:, mic]) for mic in range(MICS)]
    for index, centre in enumerate(CENTRES):
        take_row = " ".join(f"{take_levels[mic][index]:6.1f}" for mic in range(MICS))
        silence_row = " ".join(f"{silence_levels[mic][index]:6.1f}" for mic in range(MICS))
        snr_row = " ".join(f"{take_levels[mic][index] - silence_levels[mic][index]:6.1f}" for mic in range(MICS))
        print(f"{centre:>7}  {take_row}       {silence_row}       {snr_row}")


if __name__ == "__main__":
    main()
