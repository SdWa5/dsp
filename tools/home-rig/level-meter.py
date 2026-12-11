#!/usr/bin/env python3
"""Live level-to-target meter: loops a test signal and shows how far the mic level is from a target.

Usage: python3 level-meter.py --reference <wav>... --offset -10 [--signal pink-30.wav]

The target is the mean band level of the reference recordings plus --offset dB. The band (default 100-2000 Hz) stays
below the notebook fan noise. Every 0.5 s it prints the fast (0.5 s) and slow (5 s) level, the trend over 3 s and a deviation bar;
OK needs the slow level within tolerance and steady. The first 2 s of capture are skipped.
Stop with Ctrl+C; the playback stops with it.
"""

import argparse
import subprocess
import sys
import threading
import time
import wave

import numpy as np

RATE = 48000
WINDOW = RATE // 2
DEVICE = "plughw:CARD=PCH,DEV=0"


def band_level(samples, low, high):
    """Band power of a mono block in dB, Hann window, same scale for every block of the same length."""
    spectrum = np.abs(np.fft.rfft(samples * np.hanning(len(samples)))) ** 2
    freqs = np.fft.rfftfreq(len(samples), 1 / RATE)
    return 10 * np.log10(spectrum[(freqs >= low) & (freqs < high)].sum() + 1e-20)


def reference_level(paths, low, high):
    """Power mean of the band level over 0.5 s blocks from 1 s to 10 s of each reference recording."""
    levels = []
    for path in paths:
        with wave.open(path) as w:
            data = np.frombuffer(w.readframes(w.getnframes()), dtype="<i2").reshape(-1, w.getnchannels())
        mono = data[:, 0].astype(float) / 32768
        for start in range(RATE, min(10 * RATE, len(mono)) - WINDOW + 1, WINDOW):
            levels.append(band_level(mono[start:start + WINDOW], low, high))
    return 10 * np.log10(np.mean(10 ** (np.array(levels) / 10)))


def play_loop(signal, stop):
    while not stop.is_set():
        subprocess.run(["aplay", "-q", "-D", DEVICE, signal])


FAST_BLOCK = RATE // 2
SLOW_BLOCKS = 10
TREND_BLOCKS = 7
SKIP_SECONDS = 2.0


def power_mean(levels):
    """Power mean of dB levels."""
    return 10 * np.log10(np.mean(10 ** (np.array(levels) / 10)))


def bar(deviation, width=21):
    """Deviation bar from -5 to +5 dB with the target in the middle."""
    centre = width // 2
    position = centre + int(round(max(-5, min(5, deviation)) * centre / 5))
    cells = ["-"] * width
    cells[centre] = "|"
    cells[position] = "#"
    return "[" + "".join(cells) + "]"


def render(fast, slow, slow_history, filled, target, tolerance):
    """One meter line: fast 0.5 s, slow 5 s, trend over 3 s, bar and hint."""
    if slow is None or fast is None:
        return "\r below the noise: turn UP" + " " * 60
    deviation = slow - target
    trend_text = "  "
    steady = False
    if len(slow_history) == TREND_BLOCKS and None not in slow_history:
        change = slow_history[-1] - slow_history[0]
        trend_text = "v " if change < -0.3 else ("^ " if change > 0.3 else "->")
        steady = abs(change) <= 0.3
    settled = filled == SLOW_BLOCKS
    if abs(deviation) <= tolerance and settled and steady:
        hint = "OK  hold here"
    elif abs(deviation) <= tolerance:
        hint = "near, wait for steady"
    elif deviation > 0:
        hint = "turn DOWN"
    else:
        hint = "turn UP"
    return (
        f"\rfast {fast:6.1f}  slow {slow:6.1f}  target {target:5.1f}  off {deviation:+5.1f}  "
        f"trend {trend_text}  {bar(deviation)}  {hint:<22}"
    )


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--reference", nargs="+", required=True)
    parser.add_argument("--offset", type=float, default=-10.0)
    parser.add_argument("--signal", default="pink-30.wav")
    parser.add_argument("--low", type=float, default=100.0)
    parser.add_argument("--high", type=float, default=2000.0)
    parser.add_argument("--tolerance", type=float, default=0.5)
    parser.add_argument("--noise", help="silence recording; its band power is subtracted from every reading")
    args = parser.parse_args()

    noise = reference_level([args.noise], args.low, args.high) if args.noise else None

    def clean(level):
        """Band level with the noise power subtracted; None when within 1 dB of the noise."""
        if noise is None:
            return level
        if level - noise < 1.0:
            return None
        return 10 * np.log10(10 ** (level / 10) - 10 ** (noise / 10))

    reference = clean(reference_level(args.reference, args.low, args.high))
    target = reference + args.offset
    if noise is not None:
        print(f"Noise {noise:.1f} dB subtracted")
    print(f"Reference {reference:.1f} dB, target {target:.1f} dB ({args.offset:+.1f}), band {args.low:.0f}-{args.high:.0f} Hz")
    print("Turn the knob until the line shows OK. Ctrl+C stops.\n")

    stop = threading.Event()
    player = threading.Thread(target=play_loop, args=(args.signal, stop), daemon=True)
    player.start()
    recorder = subprocess.Popen(
        ["arecord", "-q", "-D", DEVICE, "-c", "2", "-f", "S16_LE", "-r", str(RATE), "-t", "raw"],
        stdout=subprocess.PIPE,
    )
    blocks = []
    slow_history = []
    try:
        # Skip the burst the capture gives when it first opens
        recorder.stdout.read(int(SKIP_SECONDS * RATE) * 4)
        while True:
            raw = recorder.stdout.read(FAST_BLOCK * 4)
            if len(raw) < FAST_BLOCK * 4:
                break
            mono = np.frombuffer(raw, dtype="<i2").reshape(-1, 2)[:, 0].astype(float) / 32768
            blocks = (blocks + [band_level(mono, args.low, args.high)])[-SLOW_BLOCKS:]
            fast = clean(blocks[-1])
            slow = clean(power_mean(blocks))
            slow_history = (slow_history + [slow])[-TREND_BLOCKS:]
            print(render(fast, slow, slow_history, len(blocks), target, args.tolerance), end="", flush=True)
    except KeyboardInterrupt:
        pass
    finally:
        stop.set()
        recorder.terminate()
        subprocess.run(["pkill", "-x", "aplay"])
        print("\nstopped")
    return 0


if __name__ == "__main__":
    sys.exit(main())
