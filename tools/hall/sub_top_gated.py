"""Sub/top alignment on gated responses: the direct sound only, so the result belongs to the stack, not the hall.

Usage: python3 -I tools/hall/sub_top_gated.py <take dir> [<subs set> <tops set>]
       e.g. python3 -I tools/hall/sub_top_gated.py files/measurements/2026-12-19-krampustek subs-before tops-before

S = the subs set, T = the tops set; without names subs-cand-i (sub pair in state I) and tops-eq-wiz (tops after the
cut, no delay yet). Both impulse responses (irfft of the transfer averaged over the repeats) get the same window
(alignment.gate): a 1 ms fade-in ending 3 ms before the tops' peak, flat, then a half-Hann fade over the last third;
15, 20 and 30 ms. Loss 20 log10((|S| + |T|) / |S + pT e^−jωd|) over 100-350 Hz, weight 1/f. Phase T − S at d = 0 for
the crossover bands. Hall reflections (side walls, back wall, far wall) arrive 17-21 ms after the direct sound at the
stands, so windows up to 20 ms keep them out.

Named sets end with the check of the tops delay they were recorded with (docs/event-runbook.md, Delay check): the
extra delay with the lowest mean loss of the mics at the 20 ms gate, the same from every repeat alone, whether it is
worth setting, and the change of the stack to expect at each mic in the whole room, for the take that confirms it.
The search stays within the cycle of the set delay (param_checks.EXTRA_DELAYS), because the next cycle can sum as well
and the loss alone cannot choose between cycles.
"""

import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402
from param_checks import EXTRA_DELAYS  # noqa: E402

DELAYS = np.round(np.arange(-10.0, 20.0001, 0.05), 2)
LENGTHS = (15.0, 20.0, 30.0)
CHECK_LENGTH = 20.0

#: A delay that lowers the mean loss by less stays, in dB: the hall kept its 8.00 ms, 0.15 dB above the best
WORTH_SETTING = 0.2


def loss_curves(subs_paths, tops_paths, delays_ms):
    """Sum loss of the direct sound in dB over extra tops delays: a row for every mic, and last their mean."""
    curves = []
    for mic in al.MICS:
        freqs, subs, _ = al.set_transfer(subs_paths, mic)
        _, tops, _ = al.set_transfer(tops_paths, mic)
        start = al.gate_start(np.fft.irfft(tops))
        region = (freqs >= 100) & (freqs <= 350)
        s, t = (al.gated(part, start, CHECK_LENGTH)[region] for part in (subs, tops))
        curves.append(al.loss_curve(t, s, freqs[region], 1 / freqs[region], delays_ms))
    return np.array([*curves, np.mean(curves, axis=0)])


def best_delays(curves, delays_ms):
    """The best extra delay within the cycle of the set one as (ms, loss as set, loss there), per row of curves."""
    zero = int(np.where(delays_ms == 0)[0][0])
    near = np.flatnonzero((delays_ms >= EXTRA_DELAYS[0]) & (delays_ms <= EXTRA_DELAYS[-1]))
    best = [near[np.argmin(curve[near])] for curve in curves]
    return [(float(delays_ms[at]), float(curve[zero]), float(curve[at])) for at, curve in zip(best, curves)]


def delay_check(subs_paths, tops_paths):
    """best_delays() of two sets, for every mic and last for the mean loss of the mics."""
    return best_delays(loss_curves(subs_paths, tops_paths, EXTRA_DELAYS), EXTRA_DELAYS)


def stack_change(takes, subs_set, tops_set, mic, delay_ms):
    """What an extra tops delay changes in the stack at a mic in the whole room, as [(third-octave centre, dB)]."""
    freqs, subs, _ = takes.transfer(subs_set, mic)
    _, tops, _ = takes.transfer(tops_set, mic)
    moved = subs + al.delayed(tops, freqs, delay_ms)
    bands = ((centre, al.band(freqs, centre)) for centre in al.centres(160, 400))
    return [(centre, al.level(moved, mask) - al.level(subs + tops, mask)) for centre, mask in bands]


def print_check(takes, subs_set, tops_set):
    """The check of the delay the tops set was recorded with."""
    subs_paths, tops_paths = (al.set_paths(takes.directory, name) for name in (subs_set, tops_set))
    *mics, (best, now, there) = delay_check(subs_paths, tops_paths)
    repeats = [delay_check([subs], [tops])[-1][0] for subs, tops in zip(subs_paths, tops_paths)]
    print(f"check of the tops delay in {tops_set}, {CHECK_LENGTH:.0f} ms, best extra delay within its cycle:")
    for mic, (delay, loss_now, loss_there) in enumerate(mics):
        print(f"  M{mic + 1}: {delay:+.2f} ms, loss {loss_now:.2f} -> {loss_there:.2f} dB")
    print(f"  all mics: {best:+.2f} ms, loss {now:.2f} -> {there:.2f} dB, each repeat alone {' '.join(f'{delay:+.2f}' for delay in repeats)} ms")
    if now - there < WORTH_SETTING:
        print(f"  keep the delay: a change gains less than {WORTH_SETTING} dB")
        return
    print(f"  set the tops delay {best * al.RATE / 1000:+.0f} samples; change to expect in a stack take, in dB:")
    for mic in al.MICS:
        change = stack_change(takes, subs_set, tops_set, mic, best)
        print(f"  M{mic + 1}: " + ", ".join(f"{centre:.0f} Hz {db:+.1f}" for centre, db in change))


def main():
    if len(sys.argv) not in (2, 4):
        raise SystemExit(__doc__)
    takes = al.Takes(sys.argv[1])
    sets = sys.argv[2:] or [al.SUBS_PICK, al.TOPS]
    totals = {}
    for mic in al.MICS:
        freqs, views, start = al.sub_top_views(takes, mic, LENGTHS, *sets)
        subs_impulse = np.fft.irfft(views["full"][0])
        peak = start + int(3 * al.RATE / 1000)
        subs_peak = np.argmax(np.abs(subs_impulse[: al.RATE // 10]))
        print(f"M{mic + 1}: tops peak {peak / al.RATE * 1000:.2f} ms, subs peak {subs_peak / al.RATE * 1000:.2f} ms")
        region = (freqs >= 100) & (freqs <= 350)
        f = freqs[region]
        weight = 1 / f
        for length in LENGTHS:
            s, t = (values[region] for values in views[f"{length:.0f} ms"])
            parts = []
            for polarity in (1, -1):
                losses = al.loss_curve(t, s, f, weight, DELAYS, polarity)
                totals.setdefault((length, polarity), np.zeros(len(DELAYS)))
                totals[(length, polarity)] += losses
                best = int(np.argmin(losses))
                minima = al.local_minima(DELAYS, losses, 1.5)
                parts.append(f"p {polarity:+d} best {DELAYS[best]:+.2f} ms {losses[best]:.2f} dB [{' '.join(minima)}]")
            phases = []
            for centre in (160, 200, 250, 315):
                mask = al.band(f, centre)
                ratio = np.sum(t[mask] * np.conj(s[mask]))
                phases.append(f"{centre}:{np.degrees(np.angle(ratio)):+.0f}")
            print(f"  {length:.0f} ms: now {al.loss(s, t, weight):.2f} dB, phase T-S {' '.join(phases)}; " + "; ".join(parts))

    print("all mics (mean loss):")
    zero = int(np.where(DELAYS == 0)[0][0])
    for (length, polarity), total in sorted(totals.items()):
        mean = total / len(al.MICS)
        best = int(np.argmin(mean))
        minima = al.local_minima(DELAYS, mean, 1.5)
        print(f"  {length:.0f} ms p {polarity:+d}: best {DELAYS[best]:+.2f} ms {mean[best]:.2f} dB, at 0 ms {mean[zero]:.2f} dB [{' '.join(minima)}]")
    if len(sys.argv) == 4:
        print_check(takes, *sets)


if __name__ == "__main__":
    main()
