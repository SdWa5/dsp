"""Do the group takes add up to the whole-stack take? A check that nothing changed between the takes of one block.

Usage: python3 -I sum_check.py <take dir> <whole set> <part set>...
       e.g. python3 -I tools/hall/sum_check.py files/measurements/2026-12-16-egitlweg-6-hall \
                stack-raw-floor skram-both-floor flexy-both-floor tops-floor

A set is every <set>-rN.wav (or <set>.wav) in the take directory. Each WAV holds IN1 to IN6; IN1 to IN3 are the
mics and IN6 is the reference loopback, as in box_phase.py. For each mic H = Gxy / Gxx against the reference,
averaged as complex values over the repeats of a set. The prediction is the complex sum of the parts' H, so it
keeps every phase and polarity difference between the groups; the incoherent sum (power sum) is printed beside it
as the value a check without phase would expect. Each third-octave band compares the mean power of the bins where
the whole and every part that carries at least SHARE of the power sum reach MIN_COHERENCE in every take; a part
below that share is filtered out there (subs above their low-pass, tops below their high-pass), so its noisy H
moves the sum by less than 1 dB. SEGMENT is 1.4 s at 48 kHz, longer than the hall's decay: with 0.34 s the
reverberant tail drops the coherence of the floor takes of 2026-12-18 below 0.9 in most bands. Within ca. 1 dB
the parts and the whole were played in the same state; a larger gap in a band means a changed gain, filter, polarity or delay between the takes, or an output that
only the whole played.
"""

import glob
import os
import sys

import numpy as np
from scipy import signal
from scipy.io import wavfile

MICS = 3
REFERENCE = 5
SEGMENT = 65536
MIN_COHERENCE = 0.9
SHARE = 0.01
BANDS = [25, 31.5, 40, 50, 63, 80, 100, 125, 160, 200, 250, 315, 400, 500, 630, 800, 1000, 1250, 1600, 2000,
         2500, 3150, 4000, 5000, 6300, 8000]
PASS_DB = 1.0


def read_take(path):
    rate, data = wavfile.read(path)
    if data.dtype.kind == "i":
        data = data.astype(np.float64) / float(2 ** (8 * data.dtype.itemsize - 1))
    return rate, data.astype(np.float64)


def takes_of(directory, name):
    paths = sorted(glob.glob(os.path.join(directory, f"{name}-r[0-9].wav")))
    if not paths:
        single = os.path.join(directory, f"{name}.wav")
        paths = [single] if os.path.isfile(single) else []
    if not paths:
        sys.exit(f"STOP: no take of {name} in {directory}")
    return paths


def transfer(rate, reference, mic):
    frequencies, gxy = signal.csd(reference, mic, fs=rate, nperseg=SEGMENT)
    _, gxx = signal.welch(reference, fs=rate, nperseg=SEGMENT)
    _, coherence = signal.coherence(reference, mic, fs=rate, nperseg=SEGMENT)
    return frequencies, gxy / gxx, coherence


def set_transfer(paths, mic):
    """Complex mean of H over the repeats, and the lowest coherence of any repeat per bin."""
    responses = []
    coherences = []
    frequencies = None
    for path in paths:
        rate, data = read_take(path)
        frequencies, response, coherence = transfer(rate, data[:, REFERENCE], data[:, mic])
        responses.append(response)
        coherences.append(coherence)
    return frequencies, np.mean(responses, axis=0), np.min(coherences, axis=0)


def band_db(values, pick):
    return 10 * np.log10(np.mean(np.abs(values[pick]) ** 2))


def main():
    if len(sys.argv) < 4:
        sys.exit(__doc__.split("\n\n")[1])
    directory, whole_name, part_names = sys.argv[1], sys.argv[2], sys.argv[3:]
    whole_paths = takes_of(directory, whole_name)
    parts_paths = [takes_of(directory, name) for name in part_names]
    print(f"whole: {whole_name} ({len(whole_paths)} takes); parts: "
          + ", ".join(f"{name} ({len(paths)})" for name, paths in zip(part_names, parts_paths)))

    worst = 0.0
    for mic in range(MICS):
        frequencies, whole, coherence = set_transfer(whole_paths, mic)
        parts = [set_transfer(paths, mic)[1:] for paths in parts_paths]
        predicted = np.sum([part for part, _ in parts], axis=0)
        power = np.sum([np.abs(part) ** 2 for part, _ in parts], axis=0)
        for part, part_coherence in parts:
            carries = np.abs(part) ** 2 >= SHARE * power
            coherence = np.where(carries, np.minimum(coherence, part_coherence), coherence)

        print(f"\nIn{mic + 1}  band Hz   measured  predicted  diff dB  power sum  bins used")
        gaps = []
        for centre in BANDS:
            band = (frequencies >= centre / 2 ** (1 / 6)) & (frequencies < centre * 2 ** (1 / 6))
            pick = band & (coherence >= MIN_COHERENCE)
            if not pick.any():
                print(f"     {centre:>7}        -          -        -          -   0/{band.sum()}")
                continue
            measured_db = band_db(whole, pick)
            predicted_db = band_db(predicted, pick)
            power_db = 10 * np.log10(np.mean(power[pick]))
            gap = measured_db - predicted_db
            gaps.append(gap)
            flag = "" if abs(gap) <= PASS_DB else "  <-"
            print(f"     {centre:>7}  {measured_db:8.1f}  {predicted_db:9.1f}  {gap:+7.2f}  {power_db:9.1f}"
                  f"   {pick.sum()}/{band.sum()}{flag}")
        if gaps:
            largest = max(gaps, key=abs)
            worst = max(worst, abs(largest))
            print(f"In{mic + 1}: largest gap {largest:+.2f} dB, RMS {np.sqrt(np.mean(np.square(gaps))):.2f} dB "
                  f"over {len(gaps)} bands")

    print(f"\n{'PASS' if worst <= PASS_DB else 'CHECK'}: largest gap {worst:.2f} dB (limit {PASS_DB:.1f} dB)")


if __name__ == "__main__":
    main()
