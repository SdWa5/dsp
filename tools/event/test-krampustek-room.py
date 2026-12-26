"""Run the self-check of krampustek_room.py with python3 -I tools/event/test-krampustek-room.py."""

import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import krampustek_room as room  # noqa: E402

#: A made-up room: axis and position of each surface
SURFACES = {'floor': (2, 0.0), 'ceiling': (2, 415.0), 'wall ahead': (1, 1130.0), 'left wall': (0, -262.0)}
SAMPLES = 65536


def check(condition, message):
    if not condition:
        raise SystemExit(f'FAIL: {message}')


def made_up_transfer(top, mic, generator):
    """Transfer from a top to a mic: direct sound, one echo per surface at a quarter of its level, and noise."""
    freqs = np.fft.rfftfreq(SAMPLES, 1 / room.RATE)
    top, mic = np.array(top), np.array(mic)
    direct = np.linalg.norm(top - mic)
    transfer = np.exp(-2j * np.pi * freqs * direct / room.SPEED)
    for axis, position in SURFACES.values():
        image = top.copy()
        image[axis] = 2 * position - image[axis]
        transfer += 0.25 * np.exp(-2j * np.pi * freqs * np.linalg.norm(image - mic) / room.SPEED)

    return transfer + np.fft.rfft(generator.normal(0, 1e-4, SAMPLES))


generator = np.random.default_rng(1)
paths = [
    (room.TOPS[top], capsule, *room.echo_levels(made_up_transfer(room.TOPS[top], capsule, generator), (1500, 9000), 0.00012))
    for top in ('right', 'left')
    for _, capsule in room.MICS.values()
]

for name, (_, expected) in SURFACES.items():
    position, mean, lowest = room.find_plane(paths, name)
    check(abs(position - expected) <= 3, f'{name} at {position:.0f} instead of {expected:.0f}')
    check(lowest > 10, f'{name}: a path at {lowest:.1f} dB')

position, mean, lowest = room.find_plane(paths, 'right wall')
check(lowest < 10, f'a right wall at {position:.0f} that is not there, {mean:.1f} dB')

print('OK')
