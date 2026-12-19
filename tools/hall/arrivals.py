"""Cross-check every hall set's box and mic positions against its arrival times.

Usage: python3 -I tools/hall/arrivals.py <take dir> [--json <out>] [--md <out>]
       e.g. python3 -I tools/hall/arrivals.py files/measurements/2026-12-16-egitlweg-6-hall \
                --md files/measurements/2026-12-16-egitlweg-6-hall/arrivals-2026-12-18.md

Arrival: per set and mic, the impulse response is the inverse FFT of `alignment.set_transfer` (complex mean over
the repeats, against the reference IN6). Its Hilbert envelope over the first 100 ms peaks at the arrival, refined
by a parabola through the three samples around the maximum. Bands: full; 3-12 kHz (4th-order Butterworth band-pass
run forwards and backwards, so no phase shift), the tweeter band of the tops; 30-150 Hz for the subs, picked the
same way. A sub peak is 4-26 ms wide (half-power width of the envelope, reported) and moves by up to 9 ms between
two mics at the same distance, so sub sets are listed but never checked: only peaks narrower than WIDE_MS (3 ms)
are. Two tops 0.8 ms apart widen a 3-12 kHz peak to 2 ms, which stays checked.

Model: expected arrival = distance(source, mic) / c + 8x8 output delay + latency of the session day.
- c is fitted; 343.2 m/s (20 °C) is the start value, and the report gives the temperature c implies by
  c = 331.3 · sqrt(1 + T / 273.15). One latency per session day (16./17.12. and 18.12.) for the DCX path of the
  tops: the UMC and the 8x8 cancel against IN6, the DCX2496 adds its own; the DCX output delays are all 0.
- Output delays: decoded from `8x8-before-<set>*.bin` or `8x8-after-<set>*.bin` beside the takes (u16 LE at
  606 + 76 · output + 72, samples at 48 kHz), else from the dump named for the take's time in STATES.
- Sources (1 unit = 1 cm; x to the right as seen from the mics, y ahead of the S line, z up), each box with its
  front on the S line: a box alone on S centred at x 0 on the floor (16./17.12.); the stack (18.12.) with
  Tecnare 1 (Top L, out5) at x −25 and Tecnare 2 (Top R, out6) at x +25 on the Flexy pair, base 120.1; from
  2026-12-18 21:45 UTC Tecnare 3 on the floor touching SKRAM 1's left side, centre x −116.4, on out5, and from
  22:40 UTC (after the last Tecnare 3 take at 22:38, before `tec-1-solo` at 22:57) Tecnare 1 on out5 again. Way
  centres from docs/hall-rig.html (spec estimates): the 3-12 kHz centre of an original Tecnare at 36.0 above its
  base (between the HF plugs at 50.6 and 21.4), of the self-build at 78.6 (mid horn; its own crossover sends
  3-6.5 kHz there); depth 0. Of the spec heights tried (orig 78.6, 50.6, 36.0, 21.4; self 78.6, 50.6) these fit
  best. A set of several tops is predicted by its earliest box, which holds for the pair of equal originals; a
  mixed set's residual shows how far it is from that. A stack set holds only the tops in the 3-12 kHz band.
- Mics (capsules): F1 (0, 200, 1), F2 (0, 400, 1), F3 (−200, 346.4, 1) lying on the floor until take 0;
  take 0 (0, 200, 160) for all three; then stands 160 high, M1 on P1 (0, 500), M3 on P2 (drawn −250, 433,
  fitted x and y), M2 on P3 (0, 1000, y fitted), and from 18:30 UTC M1 a few cm off P1 (x and y fitted).
- Fit: least squares over every checked mic of every set with known placement, for c, the latencies and the
  free mic coordinates. P2 and the moved M1 are each seen by two independent arrivals (the tops pair and
  Tecnare 3 alone), as many as they have coordinates, so their own residuals are no check on them.

Flags: a residual above FLAG_MS (0.1 ms, 3.4 cm) on a checked mic; every linked set, where `notes` says "are
linked and play together" or `played` holds more box outputs than the name implies. A linked set whose saved DCX
state (`dcx-before-<set>.json` of a --single run, or the `dcx-<set>.json` and `dcx-<set>-full.json` of a way run)
mutes both DCX outputs of the other box is a single-box set: fitted, noted, and not flagged for the link; without
such a file a linked set stays mixed. For every flagged set the spots of SPOTS with
the models that stood there, and the pair on the stack, are tried with the fitted values, and the best one is
named.

Exclusions, every one reported, checked in this order: subs (broad peaks); the low way alone (`-lf` sets); tops
sets without signal (median γ² over 0-24 kHz below 0.5 on every mic: the silent probes). Not fitted but
checked: the floor sets of the stack, 18.12. 00:30-04:50 UTC (mics on the floor 37° and 21° below the tops'
horns, where another driver leads: full band and 3-12 kHz peak 1 ms apart at F1), and linked sets that mix two
boxes. M1 is left out of the near-field set (18:15-18:30 UTC, 3 cm in front of the Flexy mouths). The pop
captures, bench, silence and mic-check takes are never read.
"""

import argparse
import json
import re
import struct
import sys
from collections import defaultdict
from dataclasses import dataclass, field
from datetime import datetime, timezone
from pathlib import Path

import numpy as np
from scipy import signal
from scipy.optimize import least_squares

sys.path.insert(0, str(Path(__file__).resolve().parent))

import alignment as al  # noqa: E402

C_START = 343.2
WINDOW = al.RATE // 10
FLAG_MS = 0.1
WIDE_MS = 3.0
MIN_SIGNAL_COHERENCE = 0.5
LINK_NOTE = "are linked and play together"
HF_BAND = signal.butter(4, [3000, 12000], btype="bandpass", fs=al.RATE, output="sos")
LF_BAND = signal.butter(4, [30, 150], btype="bandpass", fs=al.RATE, output="sos")
BANDS = {"full": None, "3-12k": HF_BAND, "30-150": LF_BAND}
CHECK_BAND = "3-12k"
SKIPPED = ("pop-", "b1-", "silence-", "mic-check")

#: Box outputs; Out7 is the reference, Out1/Out2 are bus loops and Out8 the loop output, none of them a box
BOX_OUTPUTS = ("Out3", "Out4", "Out5", "Out6")
#: How many box outputs a set name implies (None: all of them)
NAME_OUTPUTS = (("tec-", 1), ("skram", 1), ("flexy", 1), ("ident-", 1), ("subs", 2), ("tops", 2), ("stack", None), ("match", None))
#: DCX outputs per 8x8 output since 2026-12-17 12:50: input A (out5) Out1 + Out2, input B (out6) Out3 + Out4
DCX_OUTPUTS = {"Out5": ("1", "2"), "Out6": ("3", "4")}

#: Way centres above the box base, 3-12 kHz band; depth behind the front is 0
CENTRES = {"tecnare": 36.0, "tecnare-3": 78.6}
MIC_HEIGHT_FLOOR = 1.0
MIC_HEIGHT_STAND = 160.0
POSITIONS = {
    "F1": (0.0, 200.0, MIC_HEIGHT_FLOOR),
    "F2": (0.0, 400.0, MIC_HEIGHT_FLOOR),
    "F3": (-200.0, 346.4, MIC_HEIGHT_FLOOR),
    "take 0": (0.0, 200.0, MIC_HEIGHT_STAND),
    "P1": (0.0, 500.0, MIC_HEIGHT_STAND),
    "P2": (-250.0, 433.0, MIC_HEIGHT_STAND),
    "P3": (0.0, 1000.0, MIC_HEIGHT_STAND),
    "P1 moved": (0.0, 500.0, MIC_HEIGHT_STAND),
}
#: Coordinates the fit may move, per position
FREE = {"P2": ("x", "y"), "P3": ("y",), "P1 moved": ("x", "y")}

#: (from UTC, M1, M2, M3); None: the mic is left out
LAYOUTS = (
    ("2026-12-16T00:00", "F1", "F2", "F3"),
    ("2026-12-18T04:50", "take 0", "take 0", "take 0"),
    ("2026-12-18T06:40", "P1", "take 0", "P2"),
    ("2026-12-18T07:05", "P1", "P3", "P2"),
    ("2026-12-18T18:15", None, "P3", "P2"),
    ("2026-12-18T18:30", "P1 moved", "P3", "P2"),
)
#: (from UTC, latency day)
DAYS = (("2026-12-16T00:00", "16./17.12."), ("2026-12-18T00:00", "18.12."))
#: (from UTC, why) of sets that are reported but not fitted
UNFITTED = (("2026-12-18T00:30", "2026-12-18T04:50", "floor mics 21-37° below the stack's tops"),)
#: (from UTC, 8x8 dump beside the takes) for sets without a dump of their own
STATES = (
    ("2026-12-16T00:00", "8x8-before-b1.bin"),
    ("2026-12-17T11:54", "8x8-optimal-order.bin"),
    ("2026-12-18T08:40", "8x8-wizard-flexy-cut.bin"),
    ("2026-12-18T09:09", "8x8-wizard-tops-eq.bin"),
    ("2026-12-18T09:28", "8x8-wizard-aligned.bin"),
)
STATE_OF_SET = {"subs-cand-i": "8x8-cand-i.bin", "subs-cand-n": "8x8-cand-n.bin", "subs-cand-h": "8x8-cand-h.bin"}

#: Box spots (x, base) and models
SPOTS = {
    "on S": (0.0, 0.0),
    "stack left (Tecnare 1)": (-25.0, 120.1),
    "stack right (Tecnare 2)": (25.0, 120.1),
    "floor left of the stack (Tecnare 3)": (-116.4, 0.0),
}
#: Which models stood where
SPOT_MODELS = {
    "on S": ("tecnare", "tecnare-3"),
    "stack left (Tecnare 1)": ("tecnare",),
    "stack right (Tecnare 2)": ("tecnare",),
    "floor left of the stack (Tecnare 3)": ("tecnare-3",),
}
BOX_NAMES = {"tecnare": "original Tecnare", "tecnare-3": "self-build Tecnare"}


def utc(text):
    return datetime.fromisoformat(text).replace(tzinfo=timezone.utc) if "+" not in text else datetime.fromisoformat(text)


def at(table, time):
    """The last row of a (from, …) table that starts at or before time."""
    row = None
    for entry in table:
        if utc(entry[0]) <= time:
            row = entry
    return row


def boxes_at(time, name):
    """{8x8 output: (model, spot)} of the boxes at a take's time; the singles from the set name."""
    if time < utc("2026-12-17T11:50"):
        return {"Out4": ("skram" if name.startswith("skram") else "flexy", "on S")}
    if time < utc("2026-12-17T21:00"):
        return {"Out5": ("tecnare-3" if name.startswith("tec-3") else "tecnare", "on S")}
    boxes = {"Out3": ("skram pair", "stack"), "Out4": ("flexy pair", "stack")}
    if time < utc("2026-12-18T21:45") or time >= utc("2026-12-18T22:40"):
        boxes["Out5"] = ("tecnare", "stack left (Tecnare 1)")
    else:
        boxes["Out5"] = ("tecnare-3", "floor left of the stack (Tecnare 3)")
    boxes["Out6"] = ("tecnare", "stack right (Tecnare 2)")
    return boxes


def peak(impulse):
    """(ms, half-power width ms, peak over median dB) of the envelope's maximum in the first 100 ms."""
    envelope = np.abs(signal.hilbert(impulse[:WINDOW]))
    index = int(np.argmax(envelope))
    offset = 0.0
    if 0 < index < WINDOW - 1:
        left, centre, right = envelope[index - 1:index + 2]
        curvature = left - 2 * centre + right
        if curvature != 0:
            offset = 0.5 * (left - right) / curvature
    above = np.nonzero(envelope >= envelope[index] / np.sqrt(2))[0]
    width = (above[-1] - above[0] + 1) / al.RATE * 1000
    return (index + offset) / al.RATE * 1000, width, float(20 * np.log10(envelope[index] / np.median(envelope)))


def set_arrivals(paths):
    """{mic index: {band: {ms, width, snr}, "coherence": median γ²}} of one set."""
    arrivals = {}
    for mic in al.MICS:
        _, transfer, coherence = al.set_transfer(paths, mic)
        impulse = np.fft.irfft(transfer)
        entry = {}
        for band, sos in BANDS.items():
            shaped = impulse if sos is None else signal.sosfiltfilt(sos, impulse)
            ms, width, snr = peak(shaped)
            entry[band] = dict(ms=round(ms, 4), width=round(width, 3), snr=round(snr, 1))
        entry["coherence"] = round(float(np.median(coherence[1:])), 3)
        arrivals[mic] = entry
    return arrivals


def output_delays(dump):
    """8x8 output delays in ms, {"Out1": …}, from a 1277-byte dump."""
    data = Path(dump).read_bytes()
    if len(data) != 1277:
        raise ValueError(f"{dump}: {len(data)} bytes, a dump has 1277")
    return {f"Out{i + 1}": struct.unpack_from("<H", data, 606 + 76 * i + 72)[0] / al.RATE * 1000 for i in range(8)}


def state_dump(directory, name, time):
    """The 8x8 dump that holds a set's delays: its own, else the one of its time."""
    for prefix in ("8x8-before-", "8x8-after-"):
        for candidate in (f"{prefix}{name}-r1.bin", f"{prefix}{name}.bin"):
            if (directory / candidate).exists():
                return directory / candidate
    return directory / STATE_OF_SET.get(name, at(STATES, time)[1])


def implied_outputs(name):
    for prefix, count in NAME_OUTPUTS:
        if name.startswith(prefix):
            return count
    return None


def dcx_state(directory, name):
    """The saved DCX state a set played with: `dcx-before-<set>.json` of a --single run, else the way-run names of
    take-ways.sh (`dcx-<set>.json` for -hf-probe, -hf and -lf, `dcx-<set>-full.json` for the full set); the first
    name when none exists."""
    candidates = [directory / f"dcx-before-{name}.json", directory / f"dcx-{name}.json", directory / f"dcx-{name}-full.json"]
    return next((candidate for candidate in candidates if candidate.exists()), candidates[0])


def classify(name, meta, directory):
    """Which boxes played: {linked, mixed, single_by_dcx, outputs, note}."""
    played = [output for output in meta.get("played", []) if output in BOX_OUTPUTS]
    linked_note = any(LINK_NOTE in note for note in meta.get("notes", []))
    implied = implied_outputs(name)
    linked = linked_note or (implied is not None and len(played) > implied)
    sounding = list(played)
    note = ""
    dcx_file = dcx_state(directory, name)
    if linked:
        if dcx_file.exists():
            outputs = json.loads(dcx_file.read_text())["values"]["outputs"]
            sounding = [
                output
                for output in played
                if output not in DCX_OUTPUTS or not all(outputs[dcx]["mute"] for dcx in DCX_OUTPUTS[output])
            ]
            muted = sorted(set(played) - set(sounding))
            note = f"{', '.join(muted)} muted in {dcx_file.name}" if muted else f"nothing muted in {dcx_file.name}"
        else:
            note = f"no {dcx_file.name} beside the takes"
    single_by_dcx = linked and implied is not None and len(sounding) <= implied
    mixed = linked and not single_by_dcx
    return dict(linked=linked, mixed=mixed, single_by_dcx=single_by_dcx, played=played, sounding=sounding, note=note)


@dataclass
class Observation:
    """One checked mic of one set: measured ms, sources (x, y, z), mic position name, output delay ms, day."""

    set: str
    mic: int
    measured: float
    sources: list
    position: str
    delay: float
    day: str
    fitted: bool = True
    residual: float = field(default=0.0)


def sources_of(boxes, outputs):
    """Source points (x, y, z) of the tops among the sounding outputs, and their model names."""
    points = []
    models = set()
    for output in outputs:
        model, spot = boxes.get(output, (None, None))
        if model in CENTRES:
            x, base = SPOTS[spot]
            points.append((x, 0.0, base + CENTRES[model]))
            models.add(model)
    return points, models


class Model:
    """Parameter vector of the fit: c in m/s, one latency per day, the free mic coordinates."""

    def __init__(self, days, positions):
        self.names = ["c"] + [f"latency {day}" for day in days]
        self.names += [f"{position} {axis}" for position in positions for axis in FREE.get(position, ())]
        self.start = [C_START] + [1.5] * len(days)
        for position in positions:
            for axis in FREE.get(position, ()):
                self.start.append(POSITIONS[position]["xyz".index(axis)])

    def values(self, vector):
        return dict(zip(self.names, vector))

    @staticmethod
    def mic_position(values, position):
        point = list(POSITIONS[position])
        for axis in FREE.get(position, ()):
            key = f"{position} {axis}"
            if key in values:
                point["xyz".index(axis)] = values[key]
        return np.array(point)

    def predict(self, values, observation):
        mic = self.mic_position(values, observation.position)
        times = [np.linalg.norm(mic - np.array(source)) / (values["c"] * 100) * 1000 for source in observation.sources]
        return min(times) + observation.delay + values[f"latency {observation.day}"]


def fit(observations):
    """Least squares over the fitted observations; sets every observation's residual, returns the values."""
    used = [o for o in observations if o.fitted]
    days = sorted({o.day for o in used})
    positions = sorted({o.position for o in used if o.position in FREE})
    model = Model(days, positions)

    def residuals(vector):
        values = model.values(vector)
        return np.array([o.measured - model.predict(values, o) for o in used])

    result = least_squares(residuals, model.start)
    values = model.values(result.x)
    for observation in observations:
        if observation.day in days:
            observation.residual = observation.measured - model.predict(values, observation)
        else:
            observation.residual = float("nan")
    rms = float(np.sqrt(np.mean(result.fun**2))) if len(used) else float("nan")
    return values, model, rms


def temperature(c):
    """°C that a speed of sound in m/s implies."""
    return ((c / 331.3) ** 2 - 1) * 273.15


def best_spot(model, values, observations):
    """The spot (or pair of tops) whose prediction fits a set's checked mics best: (label, rms ms)."""
    candidates = {}
    for spot, (x, base) in SPOTS.items():
        for box, height in CENTRES.items():
            if box in SPOT_MODELS[spot]:
                candidates[f"{BOX_NAMES[box]} {spot}"] = [(x, 0.0, base + height)]
    candidates["Tecnare 1 + 2, the pair on the stack"] = [(-25.0, 0.0, 120.1 + CENTRES["tecnare"]), (25.0, 0.0, 120.1 + CENTRES["tecnare"])]
    scores = {}
    for label, sources in candidates.items():
        errors = []
        for observation in observations:
            trial = Observation(observation.set, observation.mic, observation.measured, sources, observation.position, observation.delay, observation.day)
            errors.append(observation.measured - model.predict(values, trial))
        scores[label] = float(np.sqrt(np.mean(np.square(errors))))
    label = min(scores, key=scores.get)
    return label, scores[label]


def collect(directory):
    """Every set of the directory with its arrivals, classification, state and observations."""
    groups = defaultdict(list)
    for wav in sorted(directory.glob("*.wav")):
        match = re.match(r"(.+)-r\d+$", wav.stem)
        groups[match.group(1) if match else wav.stem].append(wav)
    sets = []
    for name, paths in sorted(groups.items()):
        if name.startswith(SKIPPED):
            continue
        meta_path = paths[0].with_suffix(".json")
        if not meta_path.exists():
            continue
        meta = json.loads(meta_path.read_text())
        time = utc(meta["time"])
        sets.append(dict(name=name, paths=paths, meta=meta, time=time))
    return sets


def analyse(directory, arrivals_of=set_arrivals):
    """Arrivals, classification, observations, fit and flags of a take directory."""
    rows = []
    observations = []
    for entry in collect(directory):
        name, time = entry["name"], entry["time"]
        arrivals = arrivals_of(entry["paths"])
        kind = classify(name, entry["meta"], directory)
        boxes = boxes_at(time, name)
        layout = at(LAYOUTS, time)[1:]
        day = at(DAYS, time)[1]
        dump = state_dump(directory, name, time)
        delays = output_delays(dump) if dump.exists() else None
        points, _ = sources_of(boxes, kind["sounding"])
        excluded = []
        if not points:
            excluded.append("subs only: broad peak, not checked")
        elif name.endswith("-lf"):
            excluded.append("low way alone: broad peak, not checked")
        elif all(arrivals[mic]["coherence"] < MIN_SIGNAL_COHERENCE for mic in al.MICS):
            excluded.append("no signal (median γ² of 0-24 kHz below 0.5 on every mic)")
        elif delays is None:
            excluded.append(f"no 8x8 dump {dump.name}")
        fitted = not kind["mixed"]
        if kind["mixed"]:
            excluded.append("not fitted: two different boxes mixed")
        for start, end, why in UNFITTED:
            if utc(start) <= time < utc(end):
                fitted = False
                excluded.append(f"not fitted: {why}")
        set_observations = []
        if not excluded or all(reason.startswith("not fitted") for reason in excluded):
            delay = max(delays[output] for output in kind["sounding"] if boxes.get(output, (None,))[0] in CENTRES)
            for mic in al.MICS:
                band = arrivals[mic][CHECK_BAND]
                if layout[mic] is None:
                    continue
                if band["width"] >= WIDE_MS or arrivals[mic]["coherence"] < MIN_SIGNAL_COHERENCE:
                    excluded.append(f"M{mic + 1} not checked: 3-12 kHz peak {band['width']:.2f} ms wide, γ² {arrivals[mic]['coherence']}")
                    continue
                set_observations.append(Observation(name, mic, band["ms"], points, layout[mic], delay, day, fitted))
        if layout[0] is None:
            excluded.append("M1 left out: near-field position")
        observations.extend(set_observations)
        rows.append(dict(entry, arrivals=arrivals, kind=kind, boxes=boxes, layout=layout, day=day, dump=dump.name,
                         delays=delays, excluded=excluded, observations=set_observations))
    values, model, rms = fit(observations)
    for row in rows:
        reasons = []
        note = f"; {row['kind']['note']}" if row["kind"]["note"] else ""
        if row["kind"]["mixed"]:
            reasons.append(f"linked: {', '.join(row['kind']['sounding'])} play together{note}")
        elif row["kind"]["single_by_dcx"]:
            row["excluded"].append(f"linked, single box by DCX mutes{note}")
        over = [o for o in row["observations"] if abs(o.residual) > FLAG_MS]
        if over:
            reasons.append("residual " + ", ".join(f"M{o.mic + 1} {o.residual:+.2f} ms" for o in over))
        row["flag"] = reasons
        row["best"] = best_spot(model, values, row["observations"]) if reasons and row["observations"] else None
    return rows, values, rms


def ms(value):
    return "—" if value is None or (isinstance(value, float) and np.isnan(value)) else f"{value:+.3f}"


def summary(values, rms):
    lines = [f"- c {values['c']:.1f} m/s, implying {temperature(values['c']):.1f} °C (start {C_START} m/s at 20 °C)"]
    lines += [f"- {key} {value:.3f} ms" for key, value in values.items() if key.startswith("latency")]
    for position, axes in FREE.items():
        keys = [f"{position} {axis}" for axis in axes]
        if all(key in values for key in keys):
            fitted = Model.mic_position(values, position)
            drawn = np.array(POSITIONS[position])
            angle = np.degrees(np.arctan2(-fitted[0], fitted[1]))
            lines.append(f"- {position}: fitted ({fitted[0]:.1f}, {fitted[1]:.1f}), drawn ({drawn[0]:.1f}, {drawn[1]:.1f}), "
                         f"{np.linalg.norm(fitted[:2] - drawn[:2]):.1f} cm apart; {np.hypot(*fitted[:2]):.1f} from S at {angle:+.1f}° (positive: left)")
    lines.append(f"- RMS of the fitted residuals {rms:.3f} ms")
    return lines


def markdown(rows, values, rms):
    out = ["# Arrival cross-check", "", "Written by `tools/hall/arrivals.py`; model and exclusions in its docstring.", "", "## Fit", ""]
    out += summary(values, rms)
    out += ["", "## Flagged sets", "", "| Set | Mics | Residuals ms | Best-fitting spot | Reason |", "|---|---|---|---|---|"]
    for row in rows:
        if not row["flag"]:
            continue
        checked = row["observations"]
        mics = ", ".join(f"M{o.mic + 1}" for o in checked) or "—"
        residuals = " / ".join(ms(o.residual) for o in checked) or "—"
        best = f"{row['best'][0]} ({row['best'][1]:.3f} ms RMS)" if row["best"] else "—"
        out.append(f"| `{row['name']}` | {mics} | {residuals} | {best} | {'; '.join(row['flag'] + row['excluded'])} |")
    out += ["", "## Every set", "", "| Set | UTC | Played | Mics at | Arrival full / 3-12k / 30-150 ms (width) M1, M2, M3 | Residual M1, M2, M3 | Note |", "|---|---|---|---|---|---|---|"]
    for row in rows:
        cells = []
        for mic in al.MICS:
            a = row["arrivals"][mic]
            cells.append(f"{a['full']['ms']:.2f} / {a['3-12k']['ms']:.2f} ({a['3-12k']['width']:.2f}) / {a['30-150']['ms']:.2f} ({a['30-150']['width']:.1f})")
        residual = {o.mic: o.residual for o in row["observations"]}
        res = ", ".join(ms(residual.get(mic)) for mic in al.MICS)
        out.append(f"| `{row['name']}` | {row['time']:%d.%m. %H:%M} | {','.join(row['kind']['played'])} | {', '.join(p or '—' for p in row['layout'])} | "
                   f"{'<br>'.join(cells)} | {res} | {'; '.join(row['flag'] + row['excluded'])} |")
    return "\n".join(out) + "\n"


def as_json(rows, values, rms):
    return dict(
        about="Written by tools/hall/arrivals.py; model and exclusions in its docstring.",
        fit=dict(values={k: round(float(v), 4) for k, v in values.items()}, temperature_c=round(temperature(values["c"]), 2), rms_ms=round(rms, 4)),
        sets=[dict(
            set=row["name"], time=row["time"].isoformat(), played=row["kind"]["played"], sounding=row["kind"]["sounding"],
            linked=row["kind"]["linked"], mixed=row["kind"]["mixed"], single_by_dcx=row["kind"]["single_by_dcx"],
            layout=list(row["layout"]), day=row["day"], dump=row["dump"],
            arrivals={f"M{mic + 1}": row["arrivals"][mic] for mic in al.MICS},
            residuals={f"M{o.mic + 1}": round(float(o.residual), 4) for o in row["observations"]},
            fitted=bool(row["observations"]) and all(o.fitted for o in row["observations"]),
            flag=row["flag"], excluded=row["excluded"], best=list(row["best"]) if row["best"] else None,
        ) for row in rows],
    )


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("directory", type=Path)
    parser.add_argument("--json", type=Path)
    parser.add_argument("--md", type=Path)
    args = parser.parse_args()
    if not args.directory.is_dir():
        raise SystemExit(f"STOP: no take directory {args.directory}")
    rows, values, rms = analyse(args.directory)
    text = markdown(rows, values, rms)
    if args.md:
        args.md.write_text(text)
    if args.json:
        args.json.write_text(json.dumps(as_json(rows, values, rms), indent=1, ensure_ascii=False) + "\n")
    print("\n".join(summary(values, rms)))
    for row in rows:
        if row["flag"]:
            best = f" -> fits {row['best'][0]} ({row['best'][1]:.3f} ms RMS)" if row["best"] else ""
            print(f"FLAG {row['name']}: {'; '.join(row['flag'])}{best}")


if __name__ == "__main__":
    main()
