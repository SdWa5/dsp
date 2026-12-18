"""Generate hires-2026-12-18.json from paired hall WAVs and measure fixtures.

Usage: python3 -I tools/hall/hires.py <measurement dir> <fixture dir>

Transfer and calibration follow alignment.py and delays.py. Welch segment
length varies by frequency range. Power is averaged
over ISO-style bands, weighting FFT bins by their overlap with each band.
Coherence is the smallest of the contributing bins and of all repeats.
"""

import json
import re
import sys
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).parent))
import alignment as al  # noqa: E402

OUTPUT = "hires-2026-12-18.json"
THIRDS = 1000 * 10 ** (np.arange(-17, 14) / 10)
NARROW = 1000 * 10 ** (np.arange(-136, 105) / 80)
COMPARISON = slice(2, -1)  # nominal centres 31.5 Hz through 16 kHz
MIN_COHERENCE = 0.5
MAX_DIFFERENCE_DB = 1.5
SEGMENTS = ((0, 200, al.SEGMENT), (200, 1000, 16384), (1000, np.inf, 4096))


def take_sets(measurements, fixtures):
    """Group available speaker takes by repeat suffix and collect skip reasons."""
    sets, skipped = {}, {}
    for path in sorted(fixtures.glob("*.json")):
        take = json.loads(path.read_text())
        if "wav" not in take:
            continue
        wav = measurements / Path(take["wav"]).name
        if take["signal"] == "Analog Input" or path.stem.endswith("-nosignal"):
            skipped[path.stem] = "noise floor"
        elif take.get("reference_input") is None and "1" not in take["channels"]:
            skipped[path.stem] = "bench loopback without IN6 as reference"
        elif take["reference_input"] != al.REFERENCE + 1:
            raise ValueError(f"{path}: unexpected reference input")
        elif not wav.is_file():
            skipped[path.stem] = f"WAV missing: {wav.name}"
        else:
            name = re.sub(r"-r[1-9][0-9]*$", "", path.stem)
            sets.setdefault(name, []).append((wav, take["channels"]))
    return sets, skipped


def bin_power(spectrum, lo, hi):
    """Power integral and minimum coherence over the part of the bins in [lo, hi)."""
    freqs, power, coherence = spectrum
    half_bin = (freqs[1] - freqs[0]) / 2
    first = np.searchsorted(freqs, lo - half_bin, side="right")
    last = np.searchsorted(freqs, hi + half_bin)
    bins = freqs[first:last]
    weights = np.minimum(bins + half_bin, hi) - np.maximum(bins - half_bin, lo)
    return np.dot(power[first:last], weights), np.min(coherence[first:last])


def band_levels(spectra, centres, divisions, stitch):
    """Average power and take minimum coherence in each band."""
    half_band = 10 ** (1 / (20 * divisions))
    levels, minimum = [], []
    for centre in centres:
        lo, hi = centre / half_band, centre * half_band
        power, gamma = 0.0, 1.0
        for (start, end, _), spectrum in zip(SEGMENTS, spectra):
            if stitch:
                left, right = max(lo, start), min(hi, end)
                if left >= right:
                    continue
            elif start <= centre < end:
                left, right = lo, hi
            else:
                continue
            total, band_gamma = bin_power(spectrum, left, right)
            power += total
            gamma = min(gamma, band_gamma)
        levels.append(10 * np.log10(power / (hi - lo)))
        minimum.append(gamma)
    return np.array(levels), np.array(minimum)


def compare(computed, channels, coherence):
    """Fit the offset on the shared coherent bands and measure residuals there."""
    rows = [channel["bands"] for channel in channels]
    labels = [band["label"] for band in rows[0]]
    if any(not np.allclose([band["hz"] for band in row], THIRDS, rtol=0.005) for row in rows):
        raise ValueError("stored third-octave grid differs")
    eligible = coherence[COMPARISON] >= MIN_COHERENCE
    indices = np.arange(len(THIRDS))[COMPARISON]
    for channel in channels:
        coherent = (channel.get("transfer") or {}).get("coherent")
        if coherent is None:
            eligible[:] = False
            break
        first = labels.index(coherent["from"])
        last = labels.index(coherent["to"])
        eligible &= (indices >= first) & (indices <= last)
    if not np.any(eligible):
        return dict(offset_db=None, max_db=None, rms_db=None, max_band=None, bands=0, finding=False)

    stored = np.mean([[band["db"] for band in row] for row in rows], axis=0)
    indices = indices[eligible]
    difference = stored[indices] - computed[indices]
    offset = np.mean(difference)
    residual = np.abs(difference - offset)
    peak = np.argmax(residual)
    return {
        "offset_db": round(float(offset), 2),
        "max_db": round(float(residual[peak]), 2),
        "rms_db": round(float(np.sqrt(np.mean(residual**2))), 2),
        "max_band": labels[indices[peak]],
        "bands": len(indices),
        "finding": bool(residual[peak] > MAX_DIFFERENCE_DB),
    }


def rounded(values, places):
    return [round(float(value), places) + 0.0 for value in values]


def analyse(sets):
    calibration = al.load_calibration()
    curves, comparisons = {}, {}
    for name, takes in sets.items():
        curves[name], comparisons[name] = {}, {}
        paths = [path for path, _ in takes]
        for mic in al.MICS:
            channel = str(mic + 1)
            key = f"M{channel}"
            spectra = []
            for _, _, segment in SEGMENTS:
                freqs, transfer, coherence = al.set_transfer(paths, mic, segment)
                spectra.append((freqs, np.abs(transfer) ** 2, coherence))

            db, gamma = band_levels(spectra, NARROW, 8, stitch=False)
            db -= [al.correction(calibration, mic, hz) for hz in NARROW]
            curves[name][key] = {
                "hz": rounded(NARROW, 3),
                "db": rounded(db, 2),
                "coherence": rounded(gamma, 3),
            }

            computed, third_gamma = band_levels(spectra, THIRDS, 1, stitch=True)
            computed -= [al.correction(calibration, mic, hz) for hz in THIRDS]
            try:
                comparisons[name][key] = compare(computed, [channels[channel] for _, channels in takes], third_gamma)
            except (KeyError, ValueError) as error:
                raise ValueError(f"{name} {key}: {error}") from error
    return curves, comparisons


def main():
    if len(sys.argv) != 3:
        raise SystemExit(__doc__)
    measurements, fixtures = map(Path, sys.argv[1:])
    if not measurements.is_dir() or not fixtures.is_dir():
        raise SystemExit("Both the measurement directory and fixture directory must exist.")
    sets, skipped = take_sets(measurements, fixtures)
    for name, reason in skipped.items():
        print(f"Skip {name}: {reason}")
    if not sets:
        raise SystemExit("No speaker take sets with WAVs and reference IN6.")
    curves, comparison = analyse(sets)
    data = {"sets": curves, "comparison": comparison, "skipped": skipped}
    payload = json.dumps(data, ensure_ascii=False, allow_nan=False, separators=(",", ":")) + "\n"
    if len(payload.encode()) >= 3_000_000:
        raise SystemExit("Hi-res fixture must be smaller than 3 MB.")
    out = fixtures / OUTPUT
    out.write_text(payload)
    findings = sum(any(mic["finding"] for mic in row.values()) for row in comparison.values())
    print(f"{out}: {out.stat().st_size} bytes, {findings}/{len(sets)} sets with findings")


if __name__ == "__main__":
    main()
