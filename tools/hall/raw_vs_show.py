"""Compare a raw take (low-pass off) with the show take of the same box, and show the raw take's SNR.

Usage: python3 -I raw_vs_show.py <show.wav> <raw.wav> <silence.wav>
Each take WAV holds IN1 to IN6; IN1 to IN3 are the mics and IN6 is the reference loopback.
The band response is the mic's third-octave level minus the reference's, so the drive cancels out.
"""

import sys

import numpy as np
from scipy import signal
from scipy.io import wavfile

MICS = 3
REFERENCE = 5
CENTRES = [25, 31.5, 40, 63, 100, 160, 200, 250, 315, 400, 500, 630, 800, 1000, 1600, 2500, 4000, 6300]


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


def main():
    rate, show = read_take(sys.argv[1])
    _, raw = read_take(sys.argv[2])
    _, silence = read_take(sys.argv[3])

    show_reference = band_levels(rate, show[:, REFERENCE])
    raw_reference = band_levels(rate, raw[:, REFERENCE])

    raw_response = []
    difference = []
    snr = []
    for mic in range(MICS):
        raw_mic = band_levels(rate, raw[:, mic])
        raw_response.append(raw_mic - raw_reference)
        difference.append(raw_response[-1] - (band_levels(rate, show[:, mic]) - show_reference))
        snr.append(raw_mic - band_levels(rate, silence[:, mic]))

    print("band      raw response (In1 In2 In3)     raw minus show (In1 In2 In3)     raw SNR (In1 In2 In3)")
    for index, centre in enumerate(CENTRES):
        response_row = " ".join(f"{raw_response[mic][index]:6.1f}" for mic in range(MICS))
        difference_row = " ".join(f"{difference[mic][index]:+6.1f}" for mic in range(MICS))
        snr_row = " ".join(f"{snr[mic][index]:6.1f}" for mic in range(MICS))
        print(f"{centre:>6}    {response_row}           {difference_row}            {snr_row}")


if __name__ == "__main__":
    main()
