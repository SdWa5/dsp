"""Phase of one box against another, both measured through the same chain at the same spot.

Usage: python3 -I box_phase.py <box-a.wav> <box-b.wav>
Each WAV holds IN1 to IN6; IN1 to IN3 are the mics and IN6 is the reference loopback.
For each mic H = Gxy / Gxx against the reference, then R = H_b / H_a. The chain and most of the room cancel in R,
so its phase is the boxes' difference: a straight line whose slope is a delay difference and whose offset at the
line's origin is 0° for the same polarity and 180° for opposite polarity. The fit runs over FIT_LOW..FIT_HIGH and
weights every bin by the product of both coherences.
"""

import sys

import numpy as np
from scipy import signal
from scipy.io import wavfile

MICS = 3
REFERENCE = 5
SEGMENT = 16384
FIT_LOW = 40.0
FIT_HIGH = 150.0
REPORT = [40, 50, 63, 80, 100, 125, 160]


def read_take(path):
    rate, data = wavfile.read(path)
    if data.dtype.kind == "i":
        data = data.astype(np.float64) / float(2 ** (8 * data.dtype.itemsize - 1))
    return rate, data.astype(np.float64)


def transfer(rate, reference, mic):
    frequencies, gxy = signal.csd(reference, mic, fs=rate, nperseg=SEGMENT)
    _, gxx = signal.welch(reference, fs=rate, nperseg=SEGMENT)
    _, coherence = signal.coherence(reference, mic, fs=rate, nperseg=SEGMENT)
    return frequencies, gxy / gxx, coherence


def main():
    rate, take_a = read_take(sys.argv[1])
    _, take_b = read_take(sys.argv[2])

    for mic in range(MICS):
        frequencies, h_a, coherence_a = transfer(rate, take_a[:, REFERENCE], take_a[:, mic])
        _, h_b, coherence_b = transfer(rate, take_b[:, REFERENCE], take_b[:, mic])
        ratio = h_b / h_a
        pick = (frequencies >= FIT_LOW) & (frequencies <= FIT_HIGH)
        weights = coherence_a[pick] * coherence_b[pick]
        phase = np.unwrap(np.angle(ratio[pick]))
        slope, offset = np.polyfit(frequencies[pick], phase, 1, w=weights)
        delay_ms = -slope / (2 * np.pi) * 1000
        offset_deg = (np.degrees(offset) + 180) % 360 - 180
        residual = np.degrees(phase - (slope * frequencies[pick] + offset))
        spread = np.sqrt(np.average(residual ** 2, weights=weights))

        print(f"In{mic + 1}: B later than A by {delay_ms:+.2f} ms, phase offset {offset_deg:+.0f}°, "
              f"fit residual {spread:.0f}° RMS over {FIT_LOW:.0f}-{FIT_HIGH:.0f} Hz")
        cells = []
        for centre in REPORT:
            index = int(np.argmin(np.abs(frequencies - centre)))
            wrapped = (np.degrees(np.angle(ratio[index])) + 180) % 360 - 180
            cells.append(f"{centre} Hz {wrapped:+4.0f}°")
        print("     raw phase of B/A: " + ", ".join(cells))


if __name__ == "__main__":
    main()
