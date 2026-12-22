# Event runbook: Krampustek 2026-12-19

Setup, restore of the show base, pre-event check and event wizard of the SdWa5 rig at Krampustek, in that order.
The cabling is on the [Wiring](wiring.html) page and the signal flow in [Routing](routing.md#krampustek-2026-12-19);
how a preset is loaded is in [files/presets/README.md](../files/presets/README.md). Placeholders in angle brackets
are chosen on site.

The show base is the preset pair `2026-12-18-hall-tuned.bin` and `2026-12-18-hall-tuned.dcx.json` in
`files/presets/`, stored by the hall wizard on 2026-12-18 ([states](../files/presets/README.md#states)). The board
runs the event tag `event-2026-12-19` at version `1.73.1`.

The event ran on 2026-12-19 without the wizard, measured and tuned from the notebook: the
[Krampustek sessions](krampustek-sessions.html) tab holds its takes, results and decisions, and the preset pair
`2026-12-19-krampustek` the state it ended with.

| Board address | Network |
|---|---|
| `khadas@192.168.68.11` | crew wifi |
| `khadas@10.42.0.69` | notebook cable ([docs/vim3.md](vim3.md#network)) |

## Packing list

Both RS-232 adapters, VIM3 and its USB-C supply, UMC1820 with its own power strip (dead socket at MARK), M1–M3 (M3
is Sepp's Superlux ECM999) with stands, clips and XLR cables, a tape measure, the thermo-hygrometer, true-RMS meter, labelled NL4 cables, Deco, notebook charger. The preset pair and the
calibration files need no stick: they are in this repository (`files/presets/`, `files/calibration/`) and on the
board.

## Setup order

The pop at MARK is not explained, so the inputs of the DJ mixer stay muted until it is connected, and the
amplifiers are switched on last and off first.

1. Cable everything per the labels and [Wiring](wiring.html), amplifiers off.
2. UMC1820 on its own power strip, then the 8x8, the DCX2496 and the VIM3. Notebook on the crew wifi or the cable.
3. Restore the show base (next section).
4. Pre-event check.
5. Mute the DJ mixer inputs: `$console mute in3` and `$console mute in4`.
6. Mic check.
7. Amplifiers on, one after the other, gain knobs fully up: the levels of `2026-12-19-krampustek` were set that way.
8. Event wizard.
9. DJ mixer connected: `$console unmute in3` and `$console unmute in4`.

At the end the amplifiers go off first, then the rest.

## Restore the show base

1. 8x8: in the editor File > Open preset file `2026-12-18-hall-tuned.bin`, then Apply to device.
2. DCX2496, on the board: `$console dcx restore files/presets/2026-12-18-hall-tuned.dcx.json`.

Both mute their outputs while they write and stay muted if a write fails; the details are in
[files/presets/README.md](../files/presets/README.md#load-a-preset).

## Pre-event check

On the board, after `ssh -i ~/.ssh/id_ed25519_vim3 <board address>`:

```bash
cd /srv/sdwa5-dsp
console="sudo -u sdwa5-dsp php bin/sdwa5-dsp"
```

| # | Command | Expected |
|---|---|---|
| 1 | `grep '"version"' composer.json` | `"version": "1.73.1",` |
| 2 | `pgrep -af 'sdwa5-dsp[: ](measure\|tune\|autoeq)'` | no output, no take is running |
| 3 | `$console measure --restore` | `Nothing to restore.`; anything else means a take was cut off and has just been put back |
| 4 | `$console dump /tmp/pre-event.bin`, then `cmp /tmp/pre-event.bin files/presets/2026-12-18-hall-tuned.bin` | `cmp` prints nothing; byte-equal covers routing, gains, filters, polarity, limiters, mutes and names of the 8x8 |
| 5 | `$console dcx state --save=/tmp/pre-event.dcx.json`, then `jq -r .sha256 /tmp/pre-event.dcx.json files/presets/2026-12-18-hall-tuned.dcx.json` | two equal lines |
| 6 | `systemctl is-active sdwa5-dsp-bridge php8.4-fpm caddy` | `active` three times |
| 7 | On the notebook: `curl -skI https://<board ip>/login \| head -n 1` | `HTTP/2 200` |
| 8 | On the notebook: `nmcli -g NAME,TYPE,AUTOCONNECT connection show \| grep ':802-11-wireless:yes'` | only the crew wifi `SdWa5`; the notebook joined `MARK Guest` by itself at MARK |

Lines 4 and 5 hold only right after the restore, before IN3/IN4 are muted. A line that fails stops the setup until
it is explained.

`tools/event/pre-event-check.sh` runs lines 1 to 7 from the notebook and stops at the first that fails. It changes
nothing, so a pending restore (line 3) is reported, not replayed:

```bash
tools/event/pre-event-check.sh khadas@192.168.68.11 1.73.1 2026-12-18-hall-tuned 2026-12-18-hall-tuned
```

## Mic check

M1–M3 are on the UMC1820 inputs 1–3 with 48 V on for the group 1–4. The reference loopback of 8x8 OUT7 is on
input 6 with 48 V off for the group 5–8.

1. Trace the cable from 8x8 OUT7 to UMC1820 input 6, because the wizard takes `out7` as its reference by default.
2. Editor, tab Analyzer: Mic 1, Reference 6, start.
3. Tap M1: the spectrum rises; tapping M2 or M3 does not move it.
4. The same with Mic 2 for M2 and Mic 3 for M3, in this order.

A mic that stays silent is checked for its cable, its input and the 48 V of its group before the wizard.

## Event wizard

Mic matching first, with the capsules of M1–M3 side by side, three takes in a row (`<take>` below is one of them):

```bash
$console measure -c 1,2,3,6 --reference=6 --relative=1 --reference-output=out7 --save=krampustek-match-r1   # then -r2, -r3
$console mic-match var/measure/krampustek-match-r1.json      # files/calibration/krampustek-match-r1-in2.txt and -in3.txt
```

`mic-match` runs on each of the three takes. The three files of a mic agree within 1.0 dB per band, as a take set
of `tools/hall/take-ways.sh` must; otherwise the capsules are placed again and the takes repeated under new names.
Read the first and last line of each file and the left-out bands `mic-match` prints, because the outermost value
is held beyond the file's range. Then the files are made read only and are never rewritten during the session:

```bash
sudo -u sdwa5-dsp chmod 444 files/calibration/<take>-in2.txt files/calibration/<take>-in3.txt
```

Then M1 goes to P1, M2 to P2 and M3 to P3 of [Krampustek rig](krampustek-rig.html), with the distances taped and logged, the 8x8 and the DCX2496 get the preset pair
`2026-12-18-hall-tuned` ([files/presets/README.md](../files/presets/README.md)), and the wizard starts:

```bash
$console tune start --rig=device --device=plughw:CARD=UMC1820,DEV=0 --mic-channel=1,2,3 \
    --reference-input=6 --reference-output=out7 \
    --cal=2:files/calibration/<take>-in2.txt \
    --cal=3:files/calibration/<take>-in3.txt \
    --group=skram:out3 --group=flexy:out4 --group=tops:out5,out6
```

- `tune check` with `--expect` first: every output plays alone, so listen that only its box plays. With the stack
  built as in the hall, its polarity column is no reason to flip anything: in the hall rehearsal on 2026-12-18 it read
  SKRAM (out3) "inverted" at 5 m in both runs, Flexy (out4, inverted on purpose) and the tops mostly "unclear",
  and SKRAM at 10 m once "normal" and once "dead", while the pair's polarity and delays come from measured sums. When
  one mic reads "normal" where the others read "inverted", the check refuses and prints no table (TODO); run it once
  more or go on, because the later steps do not need it.
  A sub take misses its lag on one mic now and then (7.4 % of the sub mic-takes in the hall on 2026-12-18), which
  reads as "dead" or a flipped polarity at that mic only. Repeat such a single-mic reading once before changing
  anything.
- The hall-tuned pair already holds what belongs to the boxes and the stack, measured in the hall on 2026-12-18:
  Flexy −6 dB at 104 Hz and inverted, SKRAM delayed by 302 samples, both tops −6 dB at 397 Hz and delayed by
  384 samples. With the stack built as in the hall, skip `eq` per group, `align` and `phase`. With the printed HF
  horns on the tops, measure the tops alone first (plan step 5.5). An `eq tops` proposal starts at ca. 70 Hz,
  because the tops' 184 Hz high-pass sits in the DCX2496, which the wizard does not read (TODO), so its bands
  below 200 Hz are set to 0 dB with `edit` before `apply`.
- The sub level is set by hand, not with `level`, which moves only its second group, while SKRAM and Flexy are
  two groups. Judge it with music and move both subs by the same amount,
  `tune set outputs.2.gain=<raw> outputs.3.gain=<raw>`, where raw 280 is 0 dB and 10 raw steps are 1 dB. At 0 dB
  the subs sat 9.9 dB over the tops in the hall at 5 m (50 to 100 Hz against 1 to 4 kHz).
- The room EQ (`system`) comes last, after the sub level. Without it, `system` spent a band on the sub excess in the
  hall rehearsal (−9.0 dB at 67 Hz on every output, beside +3.0 dB at 281 Hz), and `verify system` missed at 250 Hz by
  2.8 and 2.4 dB in two runs (limit 1 dB, cause open, TODO) while its other bands held.
- Keep room EQ centres at the built-in 40 Hz floor or higher, since `system` read 8.74 dB low at 29.11 Hz on M2.
- `align` between the two sub groups refused in the hall: its transfer windows of 0.34 s are shorter than the
  room's reverberation, so the mic at 10 m read the subs as incoherent (TODO). Run it only when the stack
  changes, and read every mic's polarity before `apply`.
- Groups hold 8x8 outputs only (out3, out4, out5 with out6), never DCX outputs directly. No `--mic-map`.
- `apply` only right after a fresh proposal that ran without an error or refusal; otherwise propose again.
  `tune apply <step>` asks before it writes (`--yes` skips the question), and `verify` names its step, such as
  `tune verify system`.
- A `verify` counts only with real levels on all three mics.
- From 1.63.1 the wizard drops an align proposal itself when a repeat hears no arrival, and gives no verify
  verdict on bands no mic heard.
- If the three-mic run fails, the wizard runs on M1 alone (`--mic-channel=1`, no `--cal`), and M2 and M3 are
  still recorded with a take set of all outputs after each applied step:
  `tools/hall/take-ways.sh <step> all --single` (inputs 1, 2, 3 and 6, three takes; [tools/hall/README.md](../tools/hall/README.md)).
- The session stays open afterwards: `discard` refuses while something is touched, and `revert` would undo the
  tuning.
- After the wizard, the state is stored as a new preset pair `2026-12-19-krampustek` per
  [files/presets/README.md](../files/presets/README.md).

## Logging

The log is `files/measurements/2026-12-19-krampustek/context.md`, laid out like the MARK log
`files/measurements/2026-12-12-mark-salzburg/context.md` (both git-ignored): Host and versions, Rig, then a table
Time | Step | Note. Every take notes its context: notebook fans and temperature
(`journalctl -u thermal-log`), load, mixer and amplifier levels, mic positions and the room noise. A bad take is
marked in the log, never deleted or overwritten.

## Fallbacks

- A blocker found on Friday gets a fix tagged `event-2026-12-19.1` only if it is small and retested in the hall
  the same day; otherwise its workaround, or 1.50.0.
- Rollback archives on the board, newest first: `/var/backups/sdwa5-dsp-1.61.0-full.tgz`, `-1.60.0-full.tgz`,
  `-1.58.0-full.tgz`, `-1.51.0-app.tgz`. Extract one over `/srv/sdwa5-dsp` as an update does
  ([docs/vim3.md](vim3.md#update)), restart the services, then run the pre-event check again.
- 1.50.0 is the version that ran at MARK.

## Rehearsal timing

Filled in at the rehearsal on 2026-12-18; the total is the setup budget for Saturday.

| Step | Start | End | Minutes | Note |
|---|---|---|---|---|
| Restore the show base | – | – | 0 | the board already held the pair (lines 4 and 5 of the pre-event check) |
| Pre-event check | 16:52 | 16:52 | 0.1 | 4 s, passed |
| Mic check | – | – | – | not rehearsed, it needs hands at the mics |
| Mic matching | – | – | – | not rehearsed, the hall's `match-r1` files were used |
| `tune start` and `check` | 16:54:38 | 16:55:30 | 0.9 | 52 s in run 2; run 1 refused, run 2 passed |
| `system` | 16:56:48 | 16:57:02 | 0.2 | 13 s in run 2 |
| `apply` and `verify system` | 16:57:25 | 16:57:43 | 0.3 | 15 s in run 2; 250 Hz missed in both |
| `revert` and `discard` | 16:57:52 | 16:57:55 | 0.1 | then the pre-event check passed again |
| Total | 16:52 | 16:58 | 6 | ca. 1.5 minutes of it played or wrote; mic check, matching and sub level come on top |
