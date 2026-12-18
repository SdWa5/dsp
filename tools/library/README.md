# Library scripts

Scripts that analyse the owner's DJ library rather than the rig. The script's docstring holds its full usage.

| Script | Does |
|---|---|
| `low_end.py <library root> <output dir> [--jobs=N]` | Per track the third-octave levels at 16–80 Hz of the whole track and of its loudest 10 s block, L20 − L50, a class (`strong`, `some`, `little`, `none`), and `top_hz`, the highest band with content, as a sign of a lossy source; writes `low-end.csv`, `summary.md` and `low-end.png` |
| `test-low-end.py` | Synthetic self-check: L20 − L50 of sine mixes within 0.5 dB, the loudest block, class edges, silence, `top_hz`, and an end-to-end run with an error row |

The scripts run with `python3 -I tools/library/<script>.py …` and need NumPy, SciPy, Matplotlib and ffmpeg. The
library is only read. Reading from a USB stick sets the pace, so `--jobs=3` is enough there; the stick of
2026-12-18 gave about 150 MB/s.

The run of 2026-12-18 on the rekordbox export of the XDJ-RR, which asked whether the library uses 20 Hz at all
after the hall measurement with two of SKRAM's vents blocked, is in
[docs/library/low-end-2026-12-18.md](../../docs/library/low-end-2026-12-18.md):

```bash
python3 -I tools/library/low_end.py /media/$USER/VENTOY/Contents ~/Documents/dj/library-low-end-2026-12-18 --jobs=3
python3 -I tools/library/test-low-end.py
```
