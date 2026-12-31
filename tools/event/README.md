# Event scripts

Scripts for an event with the rig, first Krampustek on 2026-12-19 ([event runbook](../../docs/event-runbook.md)).
Takes live in the git-ignored `files/measurements/<date>-<venue>/` of the notebook checkout. Each script's header or
docstring holds its full usage and options.

| Script | Does |
|---|---|
| `band_levels.py <take dir> <set> [options]` | Third-octave band levels of a take set per mic: power mean over the takes, relative to each mic's mean over 1–4 kHz or in dBFS, optionally beside a second set paired by spot. For reverberant venues, where the transfer functions of `tools/hall/` lose coherence |
| `test-band-levels.py` | Self-check of `band_levels.py` on synthetic take JSONs: options, take order, calibration, power mean, reference range and a compared run |
| `krampustek_page.py [<out.html>]` | Writes `docs/krampustek-sessions.html` from the takes of 2026-12-19 and the hall takes of 2026-12-16/18, without section and figure numbers: `tools/render-docs.sh` runs it and adds them |
| `test-krampustek-page.py` | Self-check of the chart helpers of `krampustek_page.py` on synthetic filter paths: the range a group plays between its crossover corners, its text, the legend's reasons for faint lines, a chart over a delay with its marks, the order of the sections and the wide tables on a phone |
| `krampustek_room.py [<take dir>]` | Walls and ceiling of the room at Krampustek from their echoes in the takes: moves a plane through the room and shows where an echo arrives on every path from a top to a mic at once |
| `test-krampustek-room.py` | Self-check of `krampustek_room.py` in a made-up room: finds its four surfaces and no wall where none stands |

[Krampustek measurements](../../docs/krampustek-sessions.html) compares the takes with the hall's `stack-final` by spot,
measures the phase of every speaker group and holds the settings the session ended with. Its band levels come from
`band_levels.py`, everything else from `krampustek_page.py`.

`band_levels.py` and its self-check need only the Python standard library; the other scripts and their self-checks
need NumPy and SciPy like the hall scripts. CI runs the first self-check, the others wait for a CI job with NumPy
and SciPy ([TODO](../../TODO.md)):

```bash
python3 -I tools/event/test-band-levels.py
python3 -I tools/event/test-krampustek-page.py
python3 -I tools/event/test-krampustek-room.py
```
