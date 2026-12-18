"""Deep-bass content of a DJ library: which tracks carry real energy at 16-25 Hz, relative to 50 Hz.

Usage: python3 -I tools/library/low_end.py <library root> <output dir> [--jobs=N]

Finds every audio file (mp3, m4a, aac, flac, wav, aiff, aif, ogg) below <library root>, skips rekordbox metadata
(PIONEER folders, ANLZ files), decodes each with ffmpeg to mono 48 kHz float (no temp files) and computes:

- third-octave band levels at 16, 20, 25, 31.5, 40, 50, 63 and 80 Hz (edges centre * 2^(+-1/6)) from a Welch PSD
  (Hann, 65,536 samples) of the whole track, and of its loudest non-overlapping 10 s block (highest RMS);
- L20 - L50, L25 - L50 and L31.5 - L50 for both;
- the class on the loudest block: strong (L20 >= L50 - 6 dB), some (>= -12), little (>= -20), none (below),
  silent (no level at 50 Hz);
- top_hz, the centre of the highest 1/24-octave band from 1 kHz up whose level lies no more than 60 dB below the
  track's 1 kHz band of the same width: a WAV with top_hz under 17 kHz was probably made from a lossy source.

The library is opened read-only. Writes into <output dir>: low-end.csv (one row per file; a decode error is a row
with the error text), summary.md (method, classes, codecs, top_hz, the top 30 with artist and title)
and low-end.png (histogram of the loudest-block L20 - L50). Progress lines
"done/total" go to stderr. --jobs defaults to the number of cores minus one; reading from USB is usually the
bottleneck, so 2 to 4 suffice there.

Needs Python 3, NumPy, SciPy, Matplotlib and ffmpeg (Debian packages python3-numpy, python3-scipy,
python3-matplotlib, ffmpeg).
"""

import csv
import json
import os
import subprocess
import sys
import time
from concurrent.futures import ProcessPoolExecutor, as_completed
from pathlib import Path

import numpy as np
from scipy import signal

RATE = 48000
NPERSEG = 65536
BLOCK_SECONDS = 10
CENTRES = [16, 20, 25, 31.5, 40, 50, 63, 80]
AUDIO_SUFFIXES = {".mp3", ".m4a", ".aac", ".flac", ".wav", ".aiff", ".aif", ".ogg"}
TOP_DROP_DB = 60
TOP_FLOOR_HZ = 1000
LOSSY_SIGN_HZ = 17000
SILENT_DBFS = -120
CLASSES = [("strong", -6), ("some", -12), ("little", -20)]
CLASS_ORDER = ["strong", "some", "little", "none", "silent", "error"]
TOP_LIST = 30

FIELDS = (
    ["path", "artist", "title", "duration_s", "codec", "sample_rate", "error"]
    + [f"track_{label}" for label in ("16", "20", "25", "31.5", "40", "50", "63", "80")]
    + [f"block_{label}" for label in ("16", "20", "25", "31.5", "40", "50", "63", "80")]
    + ["block_start_s", "track_20_50", "track_25_50", "track_31.5_50", "block_20_50", "block_25_50",
       "block_31.5_50", "class", "top_hz"]
)


def band_label(centre):
    return f"{centre:g}"


def find_tracks(root):
    """Return the audio files below root, sorted, without rekordbox metadata."""
    tracks = []
    for directory, subdirectories, files in os.walk(root):
        subdirectories[:] = sorted(name for name in subdirectories if name.upper() != "PIONEER")
        for name in sorted(files):
            if name.startswith("._") or name.upper().startswith("ANLZ"):
                continue
            if Path(name).suffix.lower() in AUDIO_SUFFIXES:
                tracks.append(Path(directory) / name)
    return tracks


def psd(samples):
    """Welch PSD (Hann, NPERSEG) in dBFS-scaled power per Hz; shorter input uses its own length."""
    length = min(NPERSEG, len(samples))
    return signal.welch(samples, fs=RATE, window="hann", nperseg=length)


def band_levels(frequencies, power, centres, fraction=3):
    """Band levels in dB of the power summed over the bins inside centre * 2^(+-1/(2*fraction))."""
    step = frequencies[1] - frequencies[0]
    levels = []
    for centre in centres:
        low = centre / 2 ** (1 / (2 * fraction))
        high = centre * 2 ** (1 / (2 * fraction))
        pick = (frequencies >= low) & (frequencies < high)
        levels.append(10 * np.log10(power[pick].sum() * step + 1e-30))
    return np.array(levels)


def top_hz(frequencies, power, nyquist=RATE / 2):
    """Centre of the highest 1/24-octave band whose level is within TOP_DROP_DB of the 1 kHz band.

    Only bands below the source's Nyquist frequency count: resampling 44.1 kHz to 48 kHz leaves images above
    22.05 kHz that are no content.
    """
    centres = TOP_FLOOR_HZ * 2 ** (np.arange(0, 24 * np.log2(RATE / 2 / TOP_FLOOR_HZ)) / 24)
    centres = centres[centres * 2 ** (1 / 48) <= min(nyquist, RATE / 2)]
    levels = band_levels(frequencies, power, centres, fraction=24)
    above = np.nonzero(levels >= levels[0] - TOP_DROP_DB)[0]
    return float(centres[above[-1]])


def loudest_block(samples):
    """Start index of the loudest non-overlapping 10 s block, and the block; the whole input when shorter."""
    size = BLOCK_SECONDS * RATE
    count = len(samples) // size
    if count < 2:
        return 0, samples
    blocks = samples[: count * size].reshape(count, size)
    index = int(np.argmax(np.mean(blocks.astype(np.float64) ** 2, axis=1)))
    return index * size, blocks[index]


def classify(difference):
    if difference is None:
        return "silent"
    for name, threshold in CLASSES:
        if difference >= threshold:
            return name
    return "none"


def differences(levels):
    """L20 - L50, L25 - L50, L31.5 - L50, or None each when the 50 Hz band is silent."""
    l50 = levels[CENTRES.index(50)]
    if l50 < SILENT_DBFS:
        return [None, None, None]
    return [float(levels[CENTRES.index(centre)] - l50) for centre in (20, 25, 31.5)]


def analyse(samples, source_rate=RATE):
    """All levels of one decoded track (mono float at RATE, decoded from source_rate)."""
    if len(samples) == 0:
        raise ValueError("no audio decoded")
    frequencies, power = psd(samples)
    track = band_levels(frequencies, power, CENTRES)
    start, block = loudest_block(samples)
    block_frequencies, block_power = psd(block)
    block_levels = band_levels(block_frequencies, block_power, CENTRES)
    block_diff = differences(block_levels)
    return {
        "track": track,
        "block": block_levels,
        "block_start_s": start / RATE,
        "track_diff": differences(track),
        "block_diff": block_diff,
        "class": classify(block_diff[0]),
        "top_hz": top_hz(frequencies, power, source_rate / 2),
    }


def probe(path):
    """Codec, sample rate, channels, duration, artist and title from ffprobe."""
    result = subprocess.run(
        [
            "ffprobe", "-v", "error", "-select_streams", "a:0",
            "-show_entries", "stream=codec_name,sample_rate,channels:format=duration:format_tags=artist,title",
            "-of", "json", str(path),
        ],
        capture_output=True,
        text=True,
        check=True,
    )
    data = json.loads(result.stdout)
    stream = (data.get("streams") or [{}])[0]
    form = data.get("format", {})
    tags = {key.lower(): value for key, value in form.get("tags", {}).items()}
    return {
        "codec": stream.get("codec_name", ""),
        "sample_rate": stream.get("sample_rate", ""),
        "channels": stream.get("channels", ""),
        "duration_s": form.get("duration", ""),
        "artist": tags.get("artist", ""),
        "title": tags.get("title", ""),
    }


def decode(path):
    result = subprocess.run(
        ["ffmpeg", "-v", "error", "-nostdin", "-i", str(path), "-ac", "1", "-ar", str(RATE), "-f", "f32le", "-"],
        capture_output=True,
        check=False,
    )
    if result.returncode != 0:
        raise RuntimeError(result.stderr.decode(errors="replace").strip()[:300] or f"ffmpeg exit {result.returncode}")
    return np.frombuffer(result.stdout, dtype=np.float32)


def rounded(value, digits=2):
    return "" if value is None else round(float(value), digits)


def process(path, root):
    """One CSV row for one file; any failure becomes the row's error text."""
    row = {field: "" for field in FIELDS}
    row["path"] = str(path.relative_to(root))
    try:
        row.update((key, value) for key, value in probe(path).items() if key in row)
        result = analyse(decode(path), float(row["sample_rate"] or RATE))
    except Exception as error:  # noqa: BLE001 - every failure is one error row, never a stop
        row["error"] = f"{type(error).__name__}: {error}".replace("\n", " ")
        row["class"] = "error"
        return row
    for prefix in ("track", "block"):
        for centre, level in zip(CENTRES, result[prefix]):
            row[f"{prefix}_{band_label(centre)}"] = rounded(level)
        for centre, value in zip(("20", "25", "31.5"), result[f"{prefix}_diff"]):
            row[f"{prefix}_{centre}_50"] = rounded(value)
    row["block_start_s"] = rounded(result["block_start_s"], 1)
    row["class"] = result["class"]
    row["top_hz"] = round(result["top_hz"])
    return row


def track_name(row):
    if row["artist"] or row["title"]:
        return f"{row['artist'] or '?'} – {row['title'] or Path(row['path']).stem}"
    return Path(row["path"]).stem


METHOD = """## Method

Every file was decoded with ffmpeg to mono 48 kHz float. A Welch PSD (Hann, 65,536 samples, 0.73 Hz bins) gave
third-octave band levels at 16 to 80 Hz (edges centre · 2^±1/6), once over the whole track and once over its
loudest non-overlapping 10 s block (highest RMS), so a drop with a sub glide counts even if the rest of the track
has none. L20 − L50 is the 20 Hz band level against the 50 Hz band level of the same track. `top_hz` is the centre
of the highest 1/24-octave band from 1 kHz up that lies no more than 60 dB below the track's 1 kHz band; a WAV
under 17 kHz was probably made from a lossy source. Tool: `tools/library/low_end.py`.
"""


def summary(rows, image="low-end.png"):
    """The Markdown summary of all rows: method, classes, codecs, top_hz, top list and errors."""
    total = len(rows)
    lines = ["# Low end of the DJ library", "", f"Files: {total}", "", METHOD, "## Classes", ""]
    lines += ["| Class | Rule (loudest 10 s block) | Tracks | Share |", "|---|---|---:|---:|"]
    rules = {
        "strong": "L20 ≥ L50 − 6 dB",
        "some": "L20 ≥ L50 − 12 dB",
        "little": "L20 ≥ L50 − 20 dB",
        "none": "below",
        "silent": "no level at 50 Hz",
        "error": "decode error",
    }
    for name in CLASS_ORDER:
        count = sum(1 for row in rows if row["class"] == name)
        lines.append(f"| {name} | {rules[name]} | {count} | {100 * count / max(total, 1):.1f} % |")

    block = [row["block_20_50"] for row in rows if row["block_20_50"] != ""]
    whole = [row["track_20_50"] for row in rows if row["track_20_50"] != ""]
    lines += [""]
    if block:
        lines.append(f"Median L20 − L50: loudest block {np.median(block):.1f} dB, whole track {np.median(whole):.1f} dB.")
    lines += ["", f"![Histogram of the loudest-block L20 − L50]({image})"]
    lines += ["", "## Classes per codec", "", "| Codec | " + " | ".join(CLASS_ORDER) + " | median block L20 − L50 |",
              "|---|" + "---:|" * (len(CLASS_ORDER) + 1)]
    for codec in sorted({row["codec"] for row in rows}):
        group = [row for row in rows if row["codec"] == codec]
        counts = " | ".join(str(sum(1 for row in group if row["class"] == name)) for name in CLASS_ORDER)
        values = [row["block_20_50"] for row in group if row["block_20_50"] != ""]
        median = f"{np.median(values):.1f} dB" if values else "—"
        lines.append(f"| {codec or '?'} | {counts} | {median} |")

    lossy = [row for row in rows if row["top_hz"] != "" and row["top_hz"] < LOSSY_SIGN_HZ]
    rest = [row for row in rows if row["top_hz"] != "" and row["top_hz"] >= LOSSY_SIGN_HZ]
    lines += ["", f"## Files whose spectrum stops below {LOSSY_SIGN_HZ / 1000:g} kHz (probably lossy source)", ""]
    for label, group in (("top_hz < 17 kHz", lossy), ("top_hz ≥ 17 kHz", rest)):
        values = [row["block_20_50"] for row in group if row["block_20_50"] != ""]
        median = f"{np.median(values):.1f} dB" if values else "—"
        counts = ", ".join(f"{name} {sum(1 for row in group if row['class'] == name)}" for name in CLASS_ORDER[:5])
        lines.append(f"- **{label}**: {len(group)} files; median block L20 − L50 {median}; {counts}")
    lines += ["", "| top_hz | Files |", "|---|---:|"]
    edges = [0, 15000, 16000, 17000, 19000, 21000, RATE]
    for low, high in zip(edges, edges[1:]):
        count = sum(1 for row in rows if row["top_hz"] != "" and low <= row["top_hz"] < high)
        lines.append(f"| {low / 1000:g} – {high / 1000:g} kHz | {count} |")
    lines += ["", "| top_hz | Class | Block L20 − L50 | Track |", "|---:|---|---:|---|"]
    for row in sorted(lossy, key=lambda row: row["top_hz"]):
        lines.append(f"| {row['top_hz']} | {row['class']} | {row['block_20_50']} | {track_name(row)} |")

    ranked = sorted((row for row in rows if row["block_20_50"] != ""), key=lambda row: -row["block_20_50"])
    lines += ["", f"## Top {TOP_LIST} by loudest-block L20 − L50", "",
              "| # | Track | Block L20 − L50 | Track L20 − L50 | Block L25 − L50 | Codec | top_hz |",
              "|---:|---|---:|---:|---:|---|---:|"]
    for index, row in enumerate(ranked[:TOP_LIST], 1):
        lines.append(
            f"| {index} | {track_name(row)} | {row['block_20_50']} | {row['track_20_50']} | {row['block_25_50']} "
            f"| {row['codec']} | {row['top_hz']} |"
        )

    errors = [row for row in rows if row["error"]]
    if errors:
        lines += ["", "## Errors", ""] + [f"- `{row['path']}`: {row['error']}" for row in errors]
    return "\n".join(lines) + "\n"


def histogram(rows, path):
    """Histogram of the loudest-block L20 - L50, one series, 2 dB bins."""
    import matplotlib

    matplotlib.use("Agg")
    from matplotlib import pyplot

    values = np.array([row["block_20_50"] for row in rows if row["block_20_50"] != ""], dtype=float)
    ink, muted = "#191919", "#666666"
    figure, axes = pyplot.subplots(figsize=(9, 4.5), dpi=150, facecolor="white")
    axes.set_facecolor("white")
    if len(values):
        low = 2 * np.floor(min(values.min(), -30) / 2)
        high = 2 * np.ceil(max(values.max(), 6) / 2)
        axes.hist(values, bins=np.arange(low, high + 2, 2), color="#257de0", edgecolor="white", linewidth=2)
    for threshold in (-6, -12, -20):
        axes.axvline(threshold, color=muted, linewidth=1, linestyle=(0, (3, 3)))
    top = axes.get_ylim()[1]
    for x, name in ((-3, "strong"), (-9, "some"), (-16, "little"), (-25, "none")):
        axes.text(x, top * 0.97, name, color=muted, ha="center", va="top", fontsize=9)
    axes.set_xlabel("L20 − L50 in the loudest 10 s block (dB)", color=ink)
    axes.set_ylabel("Tracks", color=ink)
    axes.set_title(f"Energy at 20 Hz against 50 Hz, {len(values)} tracks", color=ink, loc="left")
    axes.tick_params(colors=muted)
    axes.grid(axis="y", color="#e6e6e6", linewidth=0.8)
    axes.set_axisbelow(True)
    for side in ("top", "right"):
        axes.spines[side].set_visible(False)
    for side in ("left", "bottom"):
        axes.spines[side].set_color(muted)
    figure.tight_layout()
    figure.savefig(path, facecolor="white")
    pyplot.close(figure)


def parse_arguments(arguments, usage, jobs, options=()):
    """Library root, output dir, job count and the named --key=value options; exits with the usage on bad input."""
    values = {}
    positional = []
    for argument in arguments:
        key, _, value = argument[2:].partition("=")
        if argument.startswith("--") and value and key in ("jobs", *options):
            values[key] = value
        elif argument.startswith("--"):
            sys.exit(f"unknown option: {argument}\n\n{usage}")
        else:
            positional.append(argument)
    if len(positional) != 2:
        sys.exit(usage)
    root = Path(positional[0])
    if not root.is_dir():
        sys.exit(f"not a directory: {root}")
    output = Path(positional[1])
    output.mkdir(parents=True, exist_ok=True)
    return root, output, int(values.pop("jobs", jobs)), values


def analyse_library(tracks, root, worker, jobs):
    """Rows of worker(path, root) for every track in jobs processes, sorted by path; progress lines go to stderr."""
    total = len(tracks)
    print(f"found {total} audio files, jobs {jobs}", file=sys.stderr, flush=True)
    started = time.monotonic()
    read_bytes = 0
    rows = []
    with ProcessPoolExecutor(max_workers=jobs) as pool:
        futures = {pool.submit(worker, path, root): path for path in tracks}
        for done, future in enumerate(as_completed(futures), 1):
            path = futures[future]
            rows.append(future.result())
            read_bytes += path.stat().st_size
            elapsed = time.monotonic() - started
            speed = read_bytes / elapsed / 1e6 if elapsed else 0
            eta = (total - done) * elapsed / done / 60
            print(f"{done}/{total} {speed:.1f} MB/s eta {eta:.0f} min", file=sys.stderr, flush=True)
    rows.sort(key=lambda row: row["path"])
    return rows


def write_csv(rows, path, fields):
    """One row per track; keys outside fields are left out."""
    with open(path, "w", newline="", encoding="utf-8") as handle:
        writer = csv.DictWriter(handle, fieldnames=fields, lineterminator="\n", extrasaction="ignore")
        writer.writeheader()
        writer.writerows(rows)


def main(arguments):
    root, output, jobs, _ = parse_arguments(arguments, __doc__, max(1, (os.cpu_count() or 2) - 1))
    rows = analyse_library(find_tracks(root), root, process, jobs)
    write_csv(rows, output / "low-end.csv", FIELDS)
    (output / "summary.md").write_text(summary(rows), encoding="utf-8")
    histogram(rows, output / "low-end.png")
    print(f"wrote {output}/low-end.csv, summary.md, low-end.png", file=sys.stderr, flush=True)


if __name__ == "__main__":
    main(sys.argv[1:])
