# Event runbook: Krampustek 2026-12-19

Setup, restore of the show base, pre-event check and event wizard of the SdWa5 rig at Krampustek, in that order.
The cabling is on the [Wiring](wiring.html) page and the signal flow in [Routing](routing.md#krampustek-2026-12-19);
how a preset is loaded is in [files/presets/README.md](../files/presets/README.md). Placeholders in angle brackets
are decided by the hall run of 2026-12-17 and filled in before the rehearsal.

The show base is the preset pair `<show 8x8>.bin` and `<show dcx>.dcx.json` in `files/presets/`, named in the
states table of [files/presets/README.md](../files/presets/README.md#states) once the hall wizard has stored it.
Until then it is `2026-12-17-named.bin` and `2026-12-17-links.dcx.json`. The board runs the event tag
`event-2026-12-19` at version `<tag version>`.

| Board address | Network |
|---|---|
| `khadas@192.168.68.11` | crew wifi |
| `khadas@10.42.0.69` | notebook cable ([docs/vim3.md](vim3.md#network)) |

## Packing list

Both RS-232 adapters, VIM3 and its USB-C supply, UMC1820 with its own power strip (dead socket at MARK), M1–M3 with
stands, clips and XLR cables, true-RMS meter, labelled NL4 cables, Deco, notebook charger, a stick with the preset
and calibration files.

## Setup order

The pop at MARK is not explained, so the inputs of the DJ mixer stay muted until it is connected, and the
amplifiers are switched on last and off first.

1. Cable everything per the labels and [Wiring](wiring.html), amplifiers off.
2. UMC1820 on its own power strip, then the 8x8, the DCX2496 and the VIM3. Notebook on the crew wifi or the cable.
3. Restore the show base (next section).
4. Pre-event check.
5. Mute the DJ mixer inputs: `$console mute in3` and `$console mute in4`.
6. Mic check.
7. Amplifiers on, one after the other.
8. Event wizard.
9. DJ mixer connected: `$console unmute in3` and `$console unmute in4`.

At the end the amplifiers go off first, then the rest.

## Restore the show base

1. 8x8: in the editor File > Open preset file `<show 8x8>.bin`, then Apply to device.
2. DCX2496, on the board: `$console dcx restore files/presets/<show dcx>.dcx.json`.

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
| 1 | `grep '"version"' composer.json` | `"version": "<tag version>",` |
| 2 | `pgrep -af 'sdwa5-dsp[: ](measure\|tune\|autoeq)'` | no output, no take is running |
| 3 | `$console measure --restore` | `Nothing to restore.`; anything else means a take was cut off and has just been put back |
| 4 | `$console dump /tmp/pre-event.bin`, then `cmp /tmp/pre-event.bin files/presets/<show 8x8>.bin` | `cmp` prints nothing; byte-equal covers routing, gains, filters, polarity, limiters, mutes and names of the 8x8 |
| 5 | `$console dcx state --save=/tmp/pre-event.dcx.json`, then `jq -r .sha256 /tmp/pre-event.dcx.json files/presets/<show dcx>.dcx.json` | two equal lines |
| 6 | `systemctl is-active sdwa5-dsp-bridge php8.4-fpm caddy` | `active` three times |
| 7 | On the notebook: `curl -skI https://<board ip>/login \| head -n 1` | `HTTP/2 200` |
| 8 | On the notebook: `nmcli -g NAME,TYPE,AUTOCONNECT connection show \| grep ':802-11-wireless:yes'` | only the crew wifi `SdWa5`; the notebook joined `MARK Guest` by itself at MARK |

Lines 4 and 5 hold only right after the restore, before IN3/IN4 are muted. A line that fails stops the setup until
it is explained.

`tools/event/pre-event-check.sh` runs lines 1 to 7 from the notebook and stops at the first that fails. It changes
nothing, so a pending restore (line 3) is reported, not replayed:

```bash
tools/event/pre-event-check.sh khadas@192.168.68.11 <tag version> <show 8x8> <show dcx>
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
$console measure -c 1,2,3,6 --reference=6 --relative=1 --save=krampustek-match-r1   # then -r2, -r3
$console mic-match var/measure/krampustek-match-r1.json      # files/calibration/krampustek-match-r1-in2.txt and -in3.txt
```

`mic-match` runs on each of the three takes. The three files of a mic agree within 1.0 dB per band, as a take set
of `tools/hall/take-ways.sh` must; otherwise the capsules are placed again and the takes repeated under new names.
Read the first and last line of each file and the left-out bands `mic-match` prints, because the outermost value
is held beyond the file's range. Then the files are made read only and are never rewritten during the session:

```bash
sudo -u sdwa5-dsp chmod 444 files/calibration/<take>-in2.txt files/calibration/<take>-in3.txt
```

Then the mics are spread over the audience area as site time allows, and the wizard starts:

```bash
$console tune start --rig=device --mic-channel=1,2,3 \
    --cal=2:files/calibration/<take>-in2.txt \
    --cal=3:files/calibration/<take>-in3.txt \
    <groups of the hall run>
```

- `tune check` with `--expect` first: every output plays alone, so listen that only its box plays and check the
  polarity per mic.
- Polarity, sub/top alignment (`align`, `phase`) and levels (`gains`, `level`) first, room EQ (`eq`, `system`)
  last.
- From 1.64.0 the two sub groups share 40 to 160 Hz, so they get a given region:
  `tune align <skram group> <flexy group> --from=40 --to=160 --runs=5`, then
  `tune phase <skram group> <flexy group> --from=40 --to=160`. Read the printed region and both losses before
  `apply`.
- Groups hold 8x8 outputs only (out3, out4, out5 with out6), never DCX outputs directly. No `--mic-map`.
- `apply` only right after a fresh proposal that ran without an error or refusal; otherwise propose again.
- A `verify` counts only with real levels on all three mics.
- From 1.63.1 the wizard drops an align proposal itself when a repeat hears no arrival, and gives no verify
  verdict on bands no mic heard; the two rules above still hold for 1.61.1 on the board.
- If the three-mic run fails, the wizard runs on M1 alone (`--mic-channel=1`, no `--cal`), and M2 and M3 are
  still recorded with a take set of all outputs after each applied step:
  `tools/hall/take-ways.sh <step> all --single` (inputs 1, 2, 3 and 6, three takes; [tools/hall/README.md](../tools/hall/README.md)).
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
| Restore the show base | | | | |
| Pre-event check | | | | |
| Mic check | | | | |
| Mic matching | | | | |
| Total | | | | |
