"""Quality of a DJ library: loudness, true peak, clipping and lossy sources per track.

Usage: python3 -I tools/library/quality.py <library root> <output dir> [--jobs=N] [--top-hz=<csv>] [--limit=N]

Finds the audio files below <library root> like low_end.py (rekordbox metadata skipped) and reads each once with
ffmpeg, which runs its ebur128 filter (peak=true) and passes the decoded PCM through at the source rate as float
(no resampling, no temp files). Per track:

- integrated loudness (LUFS), loudness range (LU) and true peak (dBTP) from the ebur128 summary (ITU-R BS.1770 /
  EBU R128; a mono file counts as one channel, not as dual mono);
- sample peak (dBFS) and clip runs: runs of at least 3 consecutive frames in which some channel reaches
  |x| >= 0.999 of full scale, per minute of audio;
- PLR = true peak - integrated loudness (dB); a low PLR means a brickwall-limited master;
- top_hz, the highest band with content, taken from the CSV of low_end.py for the same path (--top-hz, default
  docs/library/low-end-2026-12-18-tracks.csv of this repository), never recomputed.

Flags (a track can carry several):

- lossy: top_hz < 17000 Hz at a source rate >= 44100 Hz (made from an MP3 or similar);
- clipped: >= 10 clip runs per minute;
- hot: true peak > +0.5 dBTP;
- crushed: PLR < 6 dB;
- quiet / loud: integrated loudness more than 6 LU below / above the library median.

Writes quality.csv (one row per file; a decode error is a row with the error text, never a stop) and summary.md
(method, counts per flag, medians, distributions of LUFS and PLR, the loudest and quietest tracks and every flagged
track by flag). --jobs defaults to 3, because reading from USB sets the pace. --limit processes only the first N
files, for a speed test. Needs Python 3, NumPy and ffmpeg.
"""

import csv
import math
import re
import subprocess
import sys
import threading
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import low_end  # noqa: E402

CLIP_LEVEL = 0.999
CLIP_RUN = 3
CLIPPED_PER_MINUTE = 10
HOT_DBTP = 0.5
CRUSHED_PLR_DB = 6
LEVEL_OUTLIER_LU = 6
LOSSY_HZ = low_end.LOSSY_SIGN_HZ
LOSSY_MIN_RATE = 44100
JOBS = 3
CHUNK_FRAMES = 1 << 18
TOP_HZ_CSV = Path(__file__).resolve().parents[2] / "docs" / "library" / "low-end-2026-12-18-tracks.csv"
TOP_LIST = 10
FLAGS = ["lossy", "clipped", "hot", "crushed", "quiet", "loud"]
RULES = {
    "lossy": f"top_hz < {LOSSY_HZ / 1000:g} kHz at a source rate ≥ {LOSSY_MIN_RATE / 1000:g} kHz",
    "clipped": f"≥ {CLIPPED_PER_MINUTE} clip runs per minute (≥ {CLIP_RUN} frames at ≥ {CLIP_LEVEL} of full scale)",
    "hot": f"true peak > +{HOT_DBTP} dBTP",
    "crushed": f"PLR < {CRUSHED_PLR_DB} dB",
    "quiet": f"more than {LEVEL_OUTLIER_LU} LU below the library median",
    "loud": f"more than {LEVEL_OUTLIER_LU} LU above the library median",
}
FIELDS = [
    "path", "artist", "title", "duration_s", "codec", "sample_rate", "channels", "lufs", "lra", "true_peak_dbtp",
    "sample_peak_dbfs", "clip_runs", "clip_runs_per_min", "plr_db", "top_hz", "flags", "error",
]
SUMMARY_VALUES = {
    "lufs": r"\bI:\s+(\S+) LUFS",
    "lra": r"\bLRA:\s+(\S+) LU\b",
    "true_peak_dbtp": r"\bPeak:\s+(\S+) dBFS",
}


class ClipCounter:
    """Sample peak and clip runs of interleaved float frames, fed chunk by chunk.

    A frame clips when its largest |sample| over all channels reaches CLIP_LEVEL; a run of at least CLIP_RUN such
    frames counts once, also when it spans two chunks.
    """

    def __init__(self):
        self.runs = 0
        self.frames = 0
        self.peak = 0.0
        self.open = 0

    def feed(self, frames):
        if not len(frames):
            return
        level = np.abs(frames).max(axis=1)
        self.peak = max(self.peak, float(np.nanmax(level)))
        self.frames += len(level)
        edges = np.flatnonzero(np.diff(np.concatenate(([0], (level >= CLIP_LEVEL).astype(np.int8), [0]))))
        starts, ends = edges[0::2], edges[1::2]
        lengths = list(ends - starts)
        if self.open:
            if len(starts) and starts[0] == 0:
                lengths[0] += self.open
            else:
                self.runs += self.open >= CLIP_RUN
            self.open = 0
        if len(ends) and ends[-1] == len(level):
            self.open = int(lengths.pop())
        self.runs += sum(1 for length in lengths if length >= CLIP_RUN)

    def finish(self):
        self.runs += self.open >= CLIP_RUN
        self.open = 0


def parse_summary(text):
    """Integrated loudness, loudness range and true peak from the last ebur128 summary in ffmpeg's stderr."""
    start = text.rfind("Summary:")
    if start < 0:
        raise RuntimeError("no ebur128 summary: " + text.strip()[-300:])
    values = {}
    for key, pattern in SUMMARY_VALUES.items():
        match = re.search(pattern, text[start:])
        if not match:
            raise RuntimeError(f"no {key} in ebur128 summary")
        values[key] = float(match.group(1))
    return values


def measure(path, channels):
    """One ffmpeg pass: the ebur128 summary values plus sample peak, clip runs and seconds of the decoded PCM."""
    command = [
        "ffmpeg", "-v", "info", "-hide_banner", "-nostdin", "-nostats", "-i", str(path), "-map", "0:a:0",
        "-af", "ebur128=peak=true:framelog=verbose", "-f", "f32le", "-",
    ]
    process = subprocess.Popen(command, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    errors = []
    reader = threading.Thread(target=lambda: errors.append(process.stderr.read()))
    reader.start()
    counter = ClipCounter()
    frame_bytes = 4 * channels
    while chunk := process.stdout.read(CHUNK_FRAMES * frame_bytes):
        usable = len(chunk) - len(chunk) % frame_bytes
        counter.feed(np.frombuffer(chunk[:usable], dtype=np.float32).reshape(-1, channels))
    counter.finish()
    process.wait()
    reader.join()
    text = errors[0].decode(errors="replace")
    if process.returncode != 0:
        raise RuntimeError(text.strip()[-300:] or f"ffmpeg exit {process.returncode}")
    values = parse_summary(text)
    values.update(peak=counter.peak, clip_runs=counter.runs, frames=counter.frames)
    return values


def finite(value, digits=2):
    """value rounded (never -0.0), or empty for a missing, infinite or NaN value."""
    return "" if value is None or not math.isfinite(value) else round(float(value), digits) + 0.0


def process(path, root):
    """One CSV row for one file; any failure becomes the row's error text."""
    row = {field: "" for field in FIELDS}
    row["path"] = str(path.relative_to(root))
    try:
        row.update((key, value) for key, value in low_end.probe(path).items() if key in row)
        rate = int(row["sample_rate"])
        values = measure(path, int(row["channels"]))
    except Exception as error:  # noqa: BLE001 - every failure is one error row, never a stop
        row["error"] = f"{type(error).__name__}: {error}".replace("\n", " ")
        return row
    minutes = values["frames"] / rate / 60
    row["lufs"] = finite(values["lufs"], 1)
    row["lra"] = finite(values["lra"], 1)
    row["true_peak_dbtp"] = finite(values["true_peak_dbtp"], 1)
    row["sample_peak_dbfs"] = finite(20 * math.log10(values["peak"]) if values["peak"] > 0 else None)
    row["clip_runs"] = values["clip_runs"]
    row["clip_runs_per_min"] = finite(values["clip_runs"] / minutes if minutes else 0.0)
    row["plr_db"] = finite(values["true_peak_dbtp"] - values["lufs"], 1)
    return row


def load_top_hz(path):
    """top_hz per path from a low_end.py CSV, or nothing when the file is missing."""
    if not path or not Path(path).is_file():
        return {}
    with open(path, newline="", encoding="utf-8") as handle:
        return {row["path"]: int(row["top_hz"]) for row in csv.DictReader(handle) if row["top_hz"]}


def assign_flags(rows, top_hz):
    """Fill top_hz and flags of every row in place; return the median integrated loudness or None."""
    levels = [row["lufs"] for row in rows if row["lufs"] != ""]
    median = float(np.median(levels)) if levels else None
    for row in rows:
        row["top_hz"] = top_hz.get(row["path"], "")
        if row["error"]:
            continue
        flags = []
        if row["top_hz"] != "" and int(row["sample_rate"]) >= LOSSY_MIN_RATE and row["top_hz"] < LOSSY_HZ:
            flags.append("lossy")
        if row["clip_runs_per_min"] != "" and row["clip_runs_per_min"] >= CLIPPED_PER_MINUTE:
            flags.append("clipped")
        if row["true_peak_dbtp"] != "" and row["true_peak_dbtp"] > HOT_DBTP:
            flags.append("hot")
        if row["plr_db"] != "" and row["plr_db"] < CRUSHED_PLR_DB:
            flags.append("crushed")
        if median is not None and row["lufs"] != "":
            if row["lufs"] < median - LEVEL_OUTLIER_LU:
                flags.append("quiet")
            if row["lufs"] > median + LEVEL_OUTLIER_LU:
                flags.append("loud")
        row["flags"] = " ".join(flags)
    return median


def has(row, flag):
    return flag in row["flags"].split()


def median_of(rows, key, unit):
    values = [row[key] for row in rows if row[key] != ""]
    return f"{np.median(values):.1f} {unit}".rstrip() if values else "—"


def distribution(rows, key, edges, unit):
    """Table lines counting the rows whose key falls in each bin between edges (open ends below and above)."""
    values = [row[key] for row in rows if row[key] != ""]
    lines = [f"| {unit} | Tracks |", "|---|---:|"]
    bounds = [-math.inf, *edges, math.inf]
    for low, high in zip(bounds, bounds[1:]):
        label = f"< {high:g}" if low == -math.inf else f"≥ {low:g}" if high == math.inf else f"{low:g} to < {high:g}"
        lines.append(f"| {label} | {sum(1 for value in values if low <= value < high)} |")
    return lines


FLAG_VALUE = {
    "lossy": ("top_hz", "top_hz (Hz)", False),
    "clipped": ("clip_runs_per_min", "Clip runs/min", True),
    "hot": ("true_peak_dbtp", "True peak (dBTP)", True),
    "crushed": ("plr_db", "PLR (dB)", False),
    "quiet": ("lufs", "LUFS", False),
    "loud": ("lufs", "LUFS", True),
}

METHOD = """## Method

Every file was read once with ffmpeg: its `ebur128` filter (`peak=true`, ITU-R BS.1770 / EBU R128) gave the
integrated loudness, the loudness range and the true peak, and the decoded PCM, passed through at the source rate
as float, gave the sample peak and the clip runs: runs of at least 3 consecutive frames in which some channel
reaches 0.999 of full scale. PLR is true peak minus integrated loudness. `top_hz` comes from the low-end run of the
same library ([low-end-2026-12-18.md](low-end-2026-12-18.md)). Tool: `tools/library/quality.py`.
"""


def summary(rows, median):
    """The Markdown summary: method, flag counts, medians, distributions, extremes and every flagged track."""
    total = len(rows)
    measured = [row for row in rows if not row["error"]]
    lines = ["# Quality of the DJ library", "", f"Files: {total}, measured: {len(measured)}", "", METHOD]
    lines += ["## Flags", "", "A track can carry several flags.", "",
              "| Flag | Rule | Tracks | Share |", "|---|---|---:|---:|"]
    for flag in FLAGS:
        count = sum(1 for row in measured if has(row, flag))
        lines.append(f"| {flag} | {RULES[flag]} | {count} | {100 * count / max(total, 1):.1f} % |")
    clean = sum(1 for row in measured if not row["flags"])
    lines.append(f"| none | no flag | {clean} | {100 * clean / max(total, 1):.1f} % |")
    lossy = [row for row in measured if has(row, "lossy")]
    lines += ["", f"Of the {len(lossy)} `lossy` tracks, {sum(1 for row in lossy if has(row, 'crushed'))} are also "
              f"`crushed`, {sum(1 for row in lossy if has(row, 'clipped'))} also `clipped`, and "
              f"{sum(1 for row in lossy if has(row, 'crushed') or has(row, 'clipped'))} one of the two."]

    lines += ["", "## Medians", "", "| Value | Median |", "|---|---:|"]
    lines.append(f"| Integrated loudness | {median_of(measured, 'lufs', 'LUFS')} |")
    lines.append(f"| Loudness range | {median_of(measured, 'lra', 'LU')} |")
    lines.append(f"| True peak | {median_of(measured, 'true_peak_dbtp', 'dBTP')} |")
    lines.append(f"| Sample peak | {median_of(measured, 'sample_peak_dbfs', 'dBFS')} |")
    lines.append(f"| PLR | {median_of(measured, 'plr_db', 'dB')} |")
    lines.append(f"| Clip runs per minute | {median_of(measured, 'clip_runs_per_min', '')} |")
    if median is not None:
        lines += ["", f"`quiet` lies below {median - LEVEL_OUTLIER_LU:.1f} LUFS, `loud` above "
                  f"{median + LEVEL_OUTLIER_LU:.1f} LUFS."]

    lines += ["", "## Distribution", "", "Integrated loudness:", ""]
    lines += distribution(measured, "lufs", [-18, -14, -12, -10, -8, -6], "LUFS")
    lines += ["", "PLR:", ""]
    lines += distribution(measured, "plr_db", [4, 6, 8, 10, 12, 14], "PLR (dB)")

    ranked = sorted((row for row in measured if row["lufs"] != ""), key=lambda row: -row["lufs"])
    for heading, group in ((f"{TOP_LIST} loudest", ranked[:TOP_LIST]), (f"{TOP_LIST} quietest", ranked[::-1][:TOP_LIST])):
        lines += ["", f"## The {heading} tracks", "", "| # | Track | LUFS | True peak | PLR | Flags |",
                  "|---:|---|---:|---:|---:|---|"]
        for index, row in enumerate(group, 1):
            lines.append(f"| {index} | {low_end.track_name(row)} | {row['lufs']} | {row['true_peak_dbtp']} "
                         f"| {row['plr_db']} | {row['flags']} |")

    lines += ["", "## Flagged tracks", ""]
    for flag in FLAGS:
        key, label, descending = FLAG_VALUE[flag]
        group = sorted((row for row in measured if has(row, flag)), key=lambda row: row[key], reverse=descending)
        lines += [f"### {flag} ({len(group)})", "", RULES[flag].capitalize() + ".", ""]
        if not group:
            lines += ["None.", ""]
            continue
        lines += [f"| Track | {label} | Flags |", "|---|---:|---|"]
        lines += [f"| {low_end.track_name(row)} | {row[key]} | {row['flags']} |" for row in group]
        lines.append("")

    errors = [row for row in rows if row["error"]]
    if errors:
        lines += ["## Errors", ""] + [f"- `{row['path']}`: {row['error']}" for row in errors]
    return "\n".join(lines).rstrip("\n") + "\n"


def main(arguments):
    root, output, jobs, options = low_end.parse_arguments(arguments, __doc__, JOBS, ("top-hz", "limit"))
    tracks = low_end.find_tracks(root)
    if "limit" in options:
        tracks = tracks[: int(options["limit"])]
    rows = low_end.analyse_library(tracks, root, process, jobs)
    median = assign_flags(rows, load_top_hz(options.get("top-hz", TOP_HZ_CSV)))
    low_end.write_csv(rows, output / "quality.csv", FIELDS)
    (output / "summary.md").write_text(summary(rows, median), encoding="utf-8")
    print(f"wrote {output}/quality.csv, summary.md", file=sys.stderr, flush=True)


if __name__ == "__main__":
    main(sys.argv[1:])
