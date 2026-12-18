# Presets

States of the rig's two processors, kept in git. Add the files of a state after every change worth returning to.

| File | Device | Saved with |
|---|---|---|
| `<date>-<label>.bin` | 8x8 | `bin/console sdwa5-dsp:dump <file>` |
| `<date>-<label>.dcx.json` | DCX2496 | `bin/console sdwa5-dsp:dcx state --save=<file>` |
| `<date>-<label>.review.json` | — | By hand: per parameter `parameter`, `value`, `set_by`, `basis`, `certainty` (`high`, `medium` or `low`) and `note`, with `reviewed` and `about`; the Stack tab draws it as Parameter certainty |

The date is the day of the readback. The table of states below says which files belong together.

## Load a preset

- 8x8: File > Open preset file in the editor shows the settings, Apply to device sends them. A dump holds no groups, so
  those stay as they are, and so do phantom power and the test tone. Applying it stops the gain riders, mutes
  every output first and gives each its own mute back at the end. If it fails halfway, the outputs stay muted.
- DCX2496: `bin/console sdwa5-dsp:dcx restore <file>`, with `--any-target` from another port. Every
  output is muted while it writes, ca. 5 s. If it fails, the outputs stay muted.

## States

| 8x8 | DCX2496 | Content |
|---|---|---|
| `2026-12-18-hall-tuned` | `2026-12-18-hall-tuned` | Krampustek, current: the show base of the event, stored after the hall wizard of 2026-12-18. Flexy (OUT4) −6 dB at 104 Hz and inverted, SKRAM (OUT3) delayed by 302 samples, both tops (OUT5, OUT6) −6 dB at 397 Hz and delayed by 384 samples (8.0 ms), subs at 0 dB; DCX with the tops' high-pass at 184 Hz as LR24 (sha256 `d322a1db`). |
| `2026-12-17-named` | `2026-12-17-links` | Krampustek: as the row below, with names for every 8x8 channel and the DCX's stereo link A+B and crossover link on; the stereo link copied the ways to the muted DCX outputs 5 and 6 |
| `2026-12-17-optimal-order` | `2026-12-17-optimal-order` | Krampustek: 8x8 OUT3 SKRAM, OUT4 Flexy, OUT5 left and OUT6 right to the DCX; DCX outputs Left Low, Left Hi, Right Low, Right Hi, links off |
