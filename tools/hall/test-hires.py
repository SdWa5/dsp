"""Run the hall resolution self-check with python3 -I tools/hall/test-hires.py."""

import json
import subprocess
import sys
import tempfile
from pathlib import Path

import numpy as np
from scipy.io import wavfile

sys.path.insert(0, str(Path(__file__).parent))
import hires  # noqa: E402


def main():
    rate = hires.al.RATE
    source = np.random.default_rng(42).standard_normal(2 * hires.al.SEGMENT)
    data = np.zeros((len(source), 6), dtype=np.float32)
    data[:, 5] = source
    data[:, :3] = 2 * source[:, None]
    bands = [{"hz": float(hz), "label": f"band-{i}", "db": -30} for i, hz in enumerate(hires.THIRDS)]
    transfer = {"coherent": {"from": "band-5", "to": "band-26"}}
    channels = {str(mic): {"bands": bands, "transfer": transfer} for mic in (1, 2, 3)}
    channels["2"] = {"bands": bands, "transfer": {"coherent": None}}

    with tempfile.TemporaryDirectory() as directory:
        root = Path(directory)
        for name, gain in (("speaker-r1", 1), ("speaker-r2", 2), ("single", 1)):
            data[:, :3] = 2 * gain * source[:, None]
            wavfile.write(root / f"{name}.wav", rate, data)
            take = {
                "wav": f"{name}.wav",
                "time": "2026-12-18T23:10:00+00:00" if name == "single" else "2026-12-17T10:00:00+00:00",
                "signal": "Pink Noise",
                "reference_input": 6,
                "channels": channels,
            }
            if name == "single":
                single_bands = [band.copy() for band in bands]
                single_bands[17]["db"] += 6
                take["channels"] = {**channels, "1": {"bands": single_bands, "transfer": transfer}}
            (root / f"{name}.json").write_text(json.dumps(take))
        for name, signal, inputs in (
            ("floor", "Analog Input", {}),
            ("muted-nosignal", "Pink Noise", channels),
            ("bench", "Pink Noise", {"5": {}, "6": {}}),
        ):
            take = {"wav": f"{name}.wav", "signal": signal, "channels": inputs}
            (root / f"{name}.json").write_text(json.dumps(take))
        subprocess.run(
            [sys.executable, "-I", str(Path(hires.__file__)), str(root), str(root)],
            check=True,
        )
        result = json.loads((root / "hires-2026-12-18.json").read_text())

    assert set(result["sets"]) == {"speaker", "single"}
    assert set(result["skipped"]) == {"floor", "muted-nosignal", "bench"}
    for name, gain in (("speaker", 3), ("single", 2)):
        curve = result["sets"][name]["M1"]
        assert len(curve["hz"]) == len(curve["db"]) == len(curve["coherence"]) == 241
        assert curve["hz"] == sorted(set(curve["hz"]))
        assert np.allclose(curve["db"], 20 * np.log10(gain), atol=0.005)
        assert np.allclose(curve["coherence"], 1)
        comparison = result["comparison"][name]["M1"]
        assert comparison["bands"] == 22
        assert result["comparison"][name]["M2"]["max_db"] is None
        if name == "single":
            assert comparison["finding"]
            assert comparison["max_db"] > 5
            assert comparison["max_band"] == "band-17"
        else:
            assert comparison["rms_db"] == 0
            assert not comparison["finding"]
            assert np.isclose(comparison["offset_db"], -30 - 20 * np.log10(gain), atol=0.005)


if __name__ == "__main__":
    main()
