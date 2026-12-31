# Presets

States of the rig's two processors, kept in git. Add the files of a state after every change worth returning to.

| File | Device | Saved with |
|---|---|---|
| `<date>-<label>.bin` | 8x8 | Card Show pair on the Event page, or `bin/console sdwa5-dsp:dump <file>` |
| `<date>-<label>.dcx.json` | DCX2496 | Card Show pair on the Event page, Save on the DCX2496 page, or `bin/console sdwa5-dsp:dcx state --save=<file>` |
| `<date>-<label>.review.json` | — | By hand: per parameter `parameter`, `value`, `set_by`, `basis`, `certainty` (`high`, `medium` or `low`) and `note`, with `reviewed` and `about`; the Settings tab draws it as Parameter certainty |

The date is the day of the readback. The table of states below says which files belong together.

## Load a preset

- 8x8: the editor's Event page, card Show base, compares a file of this directory, writes it and reads it back. On the
  console it is `bin/console sdwa5-dsp:apply <file>`. File > Open preset file shows and sends a file of the browser's
  computer. A dump holds no groups, so
  those stay as they are, and so do phantom power and the test tone. Applying it stops the gain riders, mutes
  every output first and gives each its own mute back at the end. If it fails halfway, the outputs stay muted.
- DCX2496: the card Show base does the same, as does the card Write of the DCX2496 page; a file saved from
  another port needs its checkbox. On the console it is `bin/console sdwa5-dsp:dcx restore <file>`, with `--any-target`
  from another port. Every playing output is muted while it writes, ca. 5 s, so never during a show. If it fails, the
  outputs stay muted.

## States

| 8x8 | DCX2496 | Content |
|---|---|---|
| `2026-12-19-krampustek` | `2026-12-19-krampustek` | The state Krampustek ended with on 2026-12-19, also in the 8x8 user slot U03 "Krampustek"; copies of the last readbacks `8x8-trim2.bin` and `dcx-before-stack-ear.json` of the take folder (DCX sha256 `bd7cb6a1`). Against `2026-12-18-hall-tuned`: both tops (OUT5, OUT6) +3 dB with the compressor at Limit, threshold +20 dB; SKRAM and Flexy PEQ 4 at 161 Hz, −4 dB, Q 1.0; mixer inputs IN3 and IN4 unmuted; DCX input sum A+B at −6 dB each, Out5 and Out6 from the sum and muted for the centre top; Out1 and Out2 from input B and Out3 and Out4 from A, since the venue's cabling mirrored the tops. With the tops cabled as on the Wiring tab, the DCX sources of the hall pair apply. Reasons: [Krampustek measurements](../../docs/krampustek-sessions.html) |
| `2026-12-18-hall-tuned` | `2026-12-18-hall-tuned` | Start for the next event: the show base stored after the hall wizard of 2026-12-18, with which Krampustek began. Flexy (OUT4) −6 dB at 104 Hz and inverted, SKRAM (OUT3) delayed by 302 samples, both tops (OUT5, OUT6) −6 dB at 397 Hz and delayed by 384 samples (8.0 ms), subs at 0 dB; DCX with the tops' high-pass at 184 Hz as LR24 (sha256 `d322a1db`). |
| `2026-12-17-named` | `2026-12-17-links` | Krampustek: as the row below, with names for every 8x8 channel and the DCX's stereo link A+B and crossover link on; the stereo link copied the ways to the muted DCX outputs 5 and 6 |
| `2026-12-17-optimal-order` | `2026-12-17-optimal-order` | Krampustek: 8x8 OUT3 SKRAM, OUT4 Flexy, OUT5 left and OUT6 right to the DCX; DCX outputs Left Low, Left Hi, Right Low, Right Hi, links off |
