"""Walls and ceiling of the room at Krampustek, from their echoes in the takes of 2026-12-19.

Usage: python3 -I tools/event/krampustek_room.py [<take dir>]

A wall mirrors a top, and the mirror image reaches every mic a known time after the top itself. The script moves a
plane through the room in steps of 1 cm, reads the envelope of each impulse response at those times and averages over
every pair of top and mic. Only a surface that is really there has an echo on all paths at once. The floor is the
check: it has to come out near 0.

- Impulse response: the inverse FFT of `alignment.set_transfer()`, against the reference IN6, band-passed without
  phase shift. The two outer tops play 1.5 to 9 kHz, the centre top 500 Hz to 1.6 kHz, because its horn way was silent
  that evening.
- Level: dB above the median of the envelope 4 ms around, the highest value within the reach of a path. Below ca. 10 dB
  a plane may be chance.
- Coordinates in cm: x to the right as seen from the mics, y ahead of the stack front, z up.
- Tops: the mid horns of the stack as built (docs/krampustek-rig.html). `top-l` holds the right top as seen from the
  mics, `tops-after` minus `top-l` the left one (venue log, 2026-12-19 18:25).
- Mics: where the arrivals of both tops put them at 340 m/s (venue log, 2026-12-22). At 337 or 343 m/s the wall ahead
  moves by ca. 8 cm and the ceiling by 1 cm.
"""

import sys
from pathlib import Path

import numpy as np
from scipy import signal

REPO = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(REPO / 'tools' / 'hall'))
import alignment  # noqa: E402

TAKES = REPO / 'files' / 'measurements' / '2026-12-19-krampustek'
SPEED = 34000.0
RATE = alignment.RATE
#: Samples on each side of a point that make up its surroundings
SURROUNDINGS = int(0.004 * RATE)

TOPS = {'right': (155.4, -2.3, 256.0), 'left': (-155.4, -2.3, 256.0), 'centre': (0.0, 2.4, 262.0)}
#: Input of each mic, counted from 0, and its capsule
MICS = {'P1': (0, (-15.0, 494.0, 160.0)), 'P2': (1, (214.0, 438.6, 130.0)), 'P3': (2, (-10.0, 901.0, 160.0))}
#: Axis a plane stands square to, and the range it is searched in
PLANES = {
    'floor': (2, -20, 20),
    'ceiling': (2, 340, 480),
    'wall ahead': (1, 1000, 1500),
    'surface behind the stack front': (1, -400, -100),
    'left wall': (0, -330, -200),
    'right wall': (0, 1000, 1200),
}


def echo_levels(transfer, band, reach):
    """Level of the envelope above its surroundings per sample, in dB, and the sample of the direct sound.

    reach is the time in s on each side of a sample within which the highest value counts."""
    samples = 2 * (len(transfer) - 1)
    section = signal.butter(4, band, btype='bandpass', fs=RATE, output='sos')
    _, gain = signal.sosfreqz(section, worN=np.fft.rfftfreq(samples, 1 / RATE), fs=RATE)
    envelope = np.abs(signal.hilbert(np.fft.irfft(transfer * np.abs(gain) ** 2)))[: RATE // 4]
    direct = int(np.argmax(envelope[: RATE // 10]))
    level = 20 * np.log10(envelope / envelope[direct] + 1e-9)
    above = level - signal.medfilt(level, 2 * SURROUNDINGS + 1)
    width = 2 * int(reach * RATE) + 1

    return np.lib.stride_tricks.sliding_window_view(np.pad(above, width // 2, mode='edge'), width).max(axis=1), direct


def plane_scores(paths, axis, positions):
    """Level per position of a plane square to axis and path. paths holds (top, mic, levels, direct sample)."""
    scores = []
    for top, mic, levels, direct in paths:
        mirrored = np.tile(np.array(top, dtype=float), (len(positions), 1))
        mirrored[:, axis] = 2 * positions - mirrored[:, axis]
        detour = np.linalg.norm(mirrored - np.array(mic), axis=1) - np.linalg.norm(np.array(top) - np.array(mic))
        scores.append(levels[np.clip(direct + np.round(detour / SPEED * RATE).astype(int), 0, len(levels) - 1)])

    return np.array(scores)


def find_plane(paths, name):
    """(position, mean level, lowest level of any path) of the best place for a plane of PLANES."""
    axis, low, high = PLANES[name]
    positions = np.arange(low, high + 1, dtype=float)
    scores = plane_scores(paths, axis, positions)
    best = int(np.argmax(scores.mean(axis=0)))

    return positions[best], scores[:, best].mean(), scores[:, best].min()


def read_paths(directory):
    """The paths of the two outer tops, and those of the centre top."""
    def transfers(name):
        takes = sorted(directory.glob(f'{name}-r?.wav'))
        if not takes:
            raise SystemExit(f'no takes {name}-r?.wav in {directory}')
        return {mic: alignment.set_transfer(takes, channel)[1] for mic, (channel, _) in MICS.items()}

    right, both, centre = transfers('top-l'), transfers('tops-after'), transfers('center')
    outer = []
    middle = []
    for mic, (_, capsule) in MICS.items():
        outer.append((TOPS['right'], capsule, *echo_levels(right[mic], (1500, 9000), 0.00012)))
        outer.append((TOPS['left'], capsule, *echo_levels(both[mic] - right[mic], (1500, 9000), 0.00012)))
        middle.append((TOPS['centre'], capsule, *echo_levels(centre[mic], (500, 1600), 0.0003)))

    return outer, middle


def main():
    outer, middle = read_paths(Path(sys.argv[1]) if len(sys.argv) > 1 else TAKES)
    print('cm from the middle of the stack front; dB above the surroundings, mean of the paths and the lowest path')
    for name in PLANES:
        results = [
            f'{label} {position:5.0f} ({mean:4.1f} dB, lowest {lowest:4.1f})'
            for label, paths in (('outer tops', outer), ('centre top', middle))
            for position, mean, lowest in [find_plane(paths, name)]
        ]
        print(f'{name:31} ' + '   '.join(results))


if __name__ == '__main__':
    main()
