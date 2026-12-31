# Event runbook

What to do with the rig at an event, in this order: setup, restore of the show base, pre-event check, mics, delay check
and event wizard. The last event was Krampustek on 2026-12-19, whose takes, results and decisions are under
[Krampustek measurements](krampustek-sessions.html).

The cabling is on the [Wiring](wiring.html) page, the signal flow on [Routing](routing.md#krampustek-2026-12-19), and
how a preset is loaded in [files/presets/README.md](../files/presets/README.md). Placeholders in angle brackets are
chosen per event: `<event>` is its full name on the Event page, such as `2026-12-19-krampustek`, `<date>` its day,
`<version>` the version on the board. Why the steps measure the way they do is under [Scientific method](method.md).

The show base is the preset pair `2026-12-18-hall-tuned.bin` and `2026-12-18-hall-tuned.dcx.json` in
`files/presets/`, stored by the hall wizard on 2026-12-18 ([states](../files/presets/README.md#states)). The board
runs the event tag `event-<date>` at version `<version>`.

| Board address | Network |
|---|---|
| `khadas@192.168.68.11` | crew wifi |
| `khadas@10.42.0.69` | notebook cable ([docs/vim3.md](vim3.md#network)) |

## Packing list

Both RS-232 adapters, VIM3 and its USB-C supply, UMC1820 with its own power strip (dead socket at MARK), M1–M3 (M3 is
Sepp's Superlux ECM999) with stands, clips and XLR cables, a tape measure, the thermo-hygrometer, true-RMS meter,
labelled NL4 cables, Deco, notebook charger. The preset pair and the calibration files need no stick: they are in this
repository (`files/presets/`, `files/calibration/`) and on the board. The comparison with the hall needs its takes
`stack-final` and `tec-1-final` on the board too.

## Setup order

The pop at MARK is not explained, so the inputs of the DJ mixer stay muted until it is connected, and the
amplifiers are switched on last and off first.

1. Cable everything per the labels and [Wiring](wiring.html), amplifiers off.
2. UMC1820 on its own power strip, then the 8x8, the DCX2496 and the VIM3. Notebook on the crew wifi or the cable.
3. Restore the show base (next section).
4. Pre-event check.
5. Mute the DJ mixer inputs IN3 and IN4 in the editor. The show base stores them muted.
6. Mic placement and mic check.
7. Amplifiers on, one after the other, gain knobs fully up: the levels of `2026-12-19-krampustek` were set that way.
8. Mic matching, then every mic at its spot.
9. [Delay check](#delay-check).
10. Event wizard.
11. DJ mixer connected: unmute IN3 and IN4 in the editor.
12. Once the levels are final, [save the show pair](#save-the-show-pair).

At the end the amplifiers go off first, then the rest.

- The editor runs on the board and needs no laptop: `https://10.42.0.1/` through the Deco, `https://192.168.68.11/` on
  the wifi `SdWa5`. A page opens from its address, such as `#matrix`, `#analyzer` or `#dcx` after it.
- Every channel shows its name in the editor: SKRAM, Flexy, Top L and Top R on the 8x8, Left Low to Right Hi on the
  DCX.
- On the DCX the stereo link carries an edit of Left Low over to Right Low, and the crossover link moves the partner
  way's corner along with it.

## Restore the show base

On the editor's **Event** page, card Show base:

1. 8x8: choose `2026-12-18-hall-tuned`, then Compare and Apply.
2. DCX2496: choose `2026-12-18-hall-tuned`, then Compare and Apply. If it names another port, tick "File from another
   port or device id" and compare again.
3. Compare once more on both: "The device already holds that state."

Both mute their outputs while they write and stay muted if a write fails; the details are in
[files/presets/README.md](../files/presets/README.md#load-a-preset). Every write saves the state before it as a backup,
which the same card lists and writes back.

**During the show nothing is written to the DCX2496**, because every playing output mutes for ca. 5 s. To bring the tops
down, lower them on the 8x8.

## Pre-event check

On the editor's **Event** page, card Pre-event check: choose `2026-12-18-hall-tuned` for both devices, type the version
that was deployed and press Run. It changes nothing, and an open event logs the result. Expected:

| Line | Expected |
|---|---|
| Version | ✓ the typed version runs |
| Take | ✓ no take is running |
| Restore | ✓ nothing to put back; ✗ means a take was cut off, and the red notice at the bottom of the page puts the device back |
| 8x8 | ✓ routing, gains, filters, polarity, limiters, mutes and names equal the file |
| DCX2496 | ✓ every value equals the file |
| Slot | – names the loaded user slot, which the 8x8 boots after a power cut |
| Services | ✓ `active` three times |
| Clock | ✓ the clocks agree; ✗ is harmless for the log, whose times come from the browser, but the board's own files carry the wrong time |

The lines 8x8 and DCX2496 hold only right after the restore, before anything is changed in the editor. A line that fails
stops the setup until it is explained.

Then on the notebook, where only the crew wifi `SdWa5` may join by itself, because it joined `MARK Guest` at MARK:

```bash
nmcli -g NAME,TYPE,AUTOCONNECT connection show | grep ':802-11-wireless:yes'
```

## Mic placement and mic check

Every distance runs from the middle of the stack front, in cm. How the spots stood at past sessions is on
[Krampustek rig](krampustek-rig.html) and [Hall rig](hall-rig.html#stack).

1. Mark the middle of the stack front and run a tape or a string from it straight ahead, square to the front. That is
   the axis.
2. Take 0, for the mic matching: tape M1, M2 and M3 together on one stand on the axis, 200 from the stack front and
   160 high, with the capsule tips within 2 of each other.
3. After take 0 each mic gets a stand of its own:

   | Spot | Mic | Input | Place |
   |---|---|---|---|
   | P1 | M1, Behringer ECM8000 | IN1 | on the axis, 500 from the stack front |
   | P2 | M2, Behringer ECM8000 | IN2 | 500 from the middle of the stack front at 30° from the axis, 433 ahead and 250 to the side, on the side with more room |
   | P3 | M3, Superlux ECM999 | IN3 | on the axis, 1000 from the stack front; when the wall ahead is closer than 1150, two thirds of the depth to that wall, and at least 150 before it |

4. Every capsule sits 160 high and points at the middle of the stack front, with nothing between capsule and stack.
   Every stand keeps at least 150 from a wall, pillar or bar.
5. On the UMC1820 48 V is on for the group 1–4, PAD is off on IN1 to IN3 and the gains are at 12 o'clock. After the
   correction of the first take, tape and photograph the gain knobs.
6. Tape the distance from the middle of the stack front to each capsule, its height, the side of P2 and the walls, and
   log them before the first take.
7. Nobody stands within 1 m of a mic during a take.

For the mic check M1–M3 are on the UMC1820 inputs 1–3. The reference loopback of 8x8 OUT7 is on input 6 with 48 V
off for the group 5–8.

1. Trace the cable from 8x8 OUT7 to UMC1820 input 6, because the wizard takes `out7` as its reference by default.
2. Event page, card Take sets: Mics `1,2,3`, Loopback input 6, Interface UMC1820. The card Mics uses these fields.
3. Card Mics, Mic check: once it records, tap M1, M2 and M3 in this order, a few seconds apart.
4. Every input gets a ✓. The result is logged, and a repeat records under the next number.

After the first take set of one top, such as `top-l`, and before the tuning, the card Arrivals compares that set with the
taped distances. ✗ means that a mic stands elsewhere or two cables are swapped. Correct it and take the set again.

The Analyzer tab shows a single mic live, with Mic 1 and Reference 6. A mic that stays silent is checked for its cable,
its input and the 48 V of its group before the wizard.

## Mic matching

With the capsules of M1–M3 side by side, on the Event page, card Mics:

1. Take the matching set. It plays every output as set at trim −20, three takes of 20 s named `match`.
2. Match. When the takes agree within 1.0 dB per band, it writes the calibration files and names the two to use,
   `<event>-match-r1-in2.txt` and `<event>-match-r1-in3.txt`.
3. When they do not agree, nothing is written. Place the capsules again and take a set under a new name, such as
   `match-2`.
4. Read the first and last band and the left-out bands of each mic, because the outermost value is held beyond the
   file's range.

The files are read only and are never rewritten.

Then M1 goes to P1, M2 to P2 and M3 to P3 ([Mic placement](#mic-placement-and-mic-check)), with the distances taped and
logged, and the 8x8 and the DCX2496 get the preset pair `2026-12-18-hall-tuned`
([files/presets/README.md](../files/presets/README.md)).

## Delay check

The delays of the show base were measured with the stack of the hall: 2 SKRAM, 2 Flexy and both tops side by side in the
middle. Other boxes and places change them, so they are checked at every event, also when the stack looks the same. At
Krampustek SKRAM's delay was checked in time and stayed. The tops' delay came only after the tuning, too late for a
test take, and the takes ask for the tops 1.30 to 1.45 ms earlier ([Krampustek measurements](krampustek-sessions.html#tops)).

1. Before anything is tuned, take the [sets](#take-sets) `skram-before`, `flexy-before`, `subs-before`, `tops-before` and
   `stack-before`.
2. On the notebook, copy them from the board and compare them. `BOARD` names the board when it is not on the notebook
   cable.

   ```bash
   TAKE_DIR=files/measurements/<event> tools/hall/sync-takes.sh '-before-r'
   python3 -I tools/hall/sub_top_gated.py files/measurements/<event> subs-before tops-before
   python3 -I tools/hall/pair_align.py files/measurements/<event> skram-before flexy-before subs-before
   ```

3. Tops: the last lines of `sub_top_gated.py` say whether the delay stays. If not, set it on Out5 and Out6 in the editor
   as they say and take `stack-delay`. Where they expect a rise of 1.5 dB or more, it must lie above `stack-before` by
   at least half of that, otherwise the old delay goes back. Smaller changes prove nothing, because two sets of the same
   state differed by up to 2.0 dB at Krampustek.

   ```bash
   python3 -I tools/event/band_levels.py files/measurements/<event> stack-delay \
       --compare=files/measurements/<event>:stack-before --absolute --from=160 --to=400
   ```

4. Subs: SKRAM's delay stays, unless `pair_align.py` finds one that lowers the sum loss by at least 0.2 dB at all three
   mics.
5. Log the numbers and the decision, also when nothing changes.

## Event wizard

The wizard runs on the Tuning page:

1. Event setup. It fills the device rig, the mics 1 to 3, the reference OUT7 on input 6, trim −20, the groups skram, flexy
   and tops, and the calibration files of the matching set.
2. Capture device: UMC1820. Check that IN2 and IN3 show the files of this evening.
3. Start session.

- Step 1 first, with SKRAM (Out3) and Flexy (Out4) expected low and the tops (Out5, Out6) high: every
  output plays alone, so listen that only its box plays. With the stack
  built as in the hall, its polarity column is no reason to flip anything: in the hall rehearsal on 2026-12-18 it read
  SKRAM (out3) "inverted" at 5 m in both runs, Flexy (out4, inverted on purpose) and the tops mostly "unclear",
  and SKRAM at 10 m once "normal" and once "dead", while the pair's polarity and delays come from measured sums. When
  one mic reads "normal" where the others read "inverted", the check refuses and prints no table (TODO); run it once
  more or go on, because the later steps do not need it.
  A sub take misses its lag on one mic now and then (7.4 % of the sub mic-takes in the hall on 2026-12-18), which
  reads as "dead" or a flipped polarity at that mic only. Repeat such a single-mic reading once before changing
  anything.
- The hall-tuned pair already holds what was measured in the hall on 2026-12-18: Flexy −6 dB at 104 Hz and inverted,
  SKRAM delayed by 302 samples, both tops −6 dB at 397 Hz and delayed by 384 samples. The [Delay check](#delay-check)
  takes the place of `align` and `phase`. With the boxes and places of the hall, skip `eq` per group too. With the
  printed HF horns on the tops, measure the tops alone first. An `eq tops` proposal starts at ca. 70 Hz,
  because the tops' 184 Hz high-pass sits in the DCX2496, which the wizard does not read (TODO), so its bands
  below 200 Hz are set to 0 dB in the column To before "Apply".
- The sub level is set with the row "Level", not with step 4, which moves only its second group, while SKRAM and Flexy
  are two groups. Judge it with music, tick skram and flexy, and move both by the same amount. At 0 dB
  the subs sat 9.9 dB over the tops in the hall at 5 m (50 to 100 Hz against 1 to 4 kHz).
- The room EQ (`system`) comes last, after the sub level. Without it, `system` spent a band on the sub excess in the
  hall rehearsal (−9.0 dB at 67 Hz on every output, beside +3.0 dB at 281 Hz), and `verify system` missed at 250 Hz by
  2.8 and 2.4 dB in two runs (limit 1 dB, cause open, TODO) while its other bands held.
- Keep room EQ centres at the built-in 40 Hz floor or higher, since `system` read 8.74 dB low at 29.11 Hz on M2.
- `align` between the two sub groups refused in the hall: its transfer windows of 0.34 s are shorter than the
  room's reverberation, so the mic at 10 m read the subs as incoherent (TODO). Run it only when the delay check leaves
  a question, and read every mic's polarity before "Apply".
- Groups hold 8x8 outputs only (out3, out4, out5 with out6), never DCX outputs directly.
- "Apply" only right after a fresh proposal that ran without an error or refusal; otherwise "Measure and propose" again.
  Then "Measure again" compares the result with the prediction. It counts only with real levels on all three mics.
- From 1.63.1 the wizard drops an align proposal itself when a repeat hears no arrival, and gives no verify
  verdict on bands no mic heard.
- If the three-mic run fails, the wizard runs on M1 alone ("Mic on inputs" `1`, no calibration), and M2 and M3 are still
  recorded after each applied step with a [take set](#take-sets) of all outputs, which also runs while a tuning session
  is open. This way was not tried on the bench yet (TODO).
- The Event page's card Venue against reference compares the venue with the hall: set `stack-after` with 1 to 4 kHz from
  `top-l`, against `stack-final` with `tec-1-final` of `2026-12-16-egitlweg-6-hall`, inputs `1:1, 2:3, 3:2`. The 1 to
  4 kHz come from one top, not the pair, because two tops that stand far apart add up less than in the hall. That top is
  measured at the same drive as the set it belongs to, and the card warns when it was not.
- A room EQ band of `system` is applied only as a cut, at 40 Hz or higher, and only where the card shows a difference of
  the same sign and at least 2 dB at all three mics. The other bands are set to 0 dB before "Apply".
- "Use the reference as target" writes the hall balance as a target curve, which the Tuning page offers from the next
  session on.
- "End session, keep the changes" ends the wizard. "End session" refuses while something is changed, and "Revert all
  changes" would undo the tuning.

## Save the show pair

Once the levels are final, on the Event page:

1. Final take sets of every box and of all outputs, such as `stack-after`.
2. Card Show pair: Save the pair. It writes `<event>.bin` and `<event>.dcx.json` and logs both sha256.
3. Store in a slot, on the same card: a free slot of the 8x8, never the slot of an older show, because the 8x8 boots the
   slot it last used after a power cut. The question before the store names what the slot holds.
4. Tuning page: "End session, keep the changes", when a session is still open.

After the event copy the pair, the new calibration files and the event's directory from the board into the repository
checkout. The sha256 of the log is the one of the `.bin` file, and for the DCX2496 the value `sha256` inside its file. Then
add the pair to the table of states in [files/presets/README.md](../files/presets/README.md).

## Take sets

The Event page's card Take sets measures every box before and after a change:

- Names: `<box>-before` and `<box>-after`, such as `tops-before`. A name is used once.
- Three takes of 20 s at the trim of the evening, the same for both sets of a comparison. Empty outputs play the whole
  rig as set.
- A set takes ca. 2 minutes 5 seconds plus the countdown. Nobody touches the rig meanwhile, because a changed setting of
  the 8x8 ends the set.
- "accepted" means that the takes of every mic agree within 1 dB. Otherwise the set is repeated under a new name, such as
  `tops-before-2`, and the first one stays.
- A set that something disturbed is flagged as bad with the reason. Nothing is deleted.

## Logging

Open the event on the editor's **Event** page before the first step. The page adds rows with the browser's time, logs the
mic distances, and every DCX2496 write logs itself. The log is `files/measurements/<event>/context.md`, laid out like the one of Krampustek,
`files/measurements/2026-12-19-krampustek/context.md` (both git-ignored): Host and versions, Rig, then a table
Time | Step | Note. Every take notes its context: notebook fans and temperature
(`journalctl -u thermal-log`), load, mixer and amplifier levels, mic positions and the room noise. A bad take is
marked in the log, never deleted or overwritten.

## Fallbacks

On the board, after `ssh -i ~/.ssh/id_ed25519_vim3 <board address>`:

```bash
cd /srv/sdwa5-dsp
console="sudo -u sdwa5-dsp php bin/sdwa5-dsp"
$console pre-event 2026-12-18-hall-tuned 2026-12-18-hall-tuned --expect-version='<version>'   # the pre-event check
```

The inputs are muted in the editor and not on the console, because the console opens the 8x8 beside the running bridge
and the editor then shows the old state for up to 60 s.

- Take set without the Event page:
  `$console measure out5,out6 -c 1,2,3,6 --reference=6 --reference-output=out7 --trim=-20 --seconds=20 --repeats=3
  --save=<box>-before --dir=files/measurements/<event>`. It exits 1 when the takes do not agree.
- Mic matching without the Event page: the take set `match` of all outputs with the capsules side by side, then
  `mic-match` on each of its takes. It writes read-only files and refuses to overwrite one. The three files of a mic must
  agree within 1.0 dB per band.

  ```bash
  $console measure -c 1,2,3,6 --reference=6 --reference-output=out7 --trim=-20 --seconds=20 --repeats=3 \
      --save=<event>-match --dir=files/measurements/<event>
  $console mic-match files/measurements/<event>/<event>-match-r1.json --relative=1      # then -r2 and -r3
  ```
- Wizard start without the Tuning page, with `<take>` as `<event>-match-r1`; `tune check --expect=…` then is step 1:

  ```bash
  $console tune start --rig=device --device=plughw:CARD=UMC1820,DEV=0 --mic-channel=1,2,3 \
      --reference-input=6 --reference-output=out7 \
      --cal=2:files/calibration/<take>-in2.txt \
      --cal=3:files/calibration/<take>-in3.txt \
      --group=skram:out3 --group=flexy:out4 --group=tops:out5,out6
  ```
- Sub level without the Tuning page: `$console tune set outputs.2.gain=<raw> outputs.3.gain=<raw>`, where raw 280 is
  0 dB and 10 raw steps are 1 dB. `$console tune keep` ends the session.
- Venue against the hall without the Event page:
  `python3 -I tools/event/band_levels.py <take dir> <set> --ref-set=<one top> --compare=<hall take dir>:stack-final
  --compare-ref-set=tec-1-final --pair=1:1,2:3,3:2` ([tools/event/README.md](../tools/event/README.md)).
- Show pair without the Event page, both files under a new name:

  ```bash
  $console dump files/presets/<event>.bin
  $console dcx state --save=files/presets/<event>.dcx.json
  ```
- Log without the editor: append `| HH:MM | step | note |` at the end of the event's `context.md`; the log stays its last
  section.
- 8x8 restore without the Event page: in the editor File > Open preset file `2026-12-18-hall-tuned.bin`, then Apply to
  device. Without the editor, on the board: `$console apply files/presets/2026-12-18-hall-tuned.bin`. It asks before it
  writes, reads back and prints its undo.
- DCX2496 restore without the Event page: the page DCX2496, card Write. Without the editor, on the board:
  `$console dcx restore files/presets/2026-12-18-hall-tuned.dcx.json`. It asks before it writes and prints its undo.
- A blocker found on the day before gets a fix tagged `event-<date>.1` only if it is small and retested on the rig the
  same day; otherwise its workaround, or 1.50.0.
- Rollback archives on the board, newest first: `/var/backups/sdwa5-dsp-1.61.0-full.tgz`, `-1.60.0-full.tgz`,
  `-1.58.0-full.tgz`, `-1.51.0-app.tgz`. Extract one over `/srv/sdwa5-dsp` as an update does
  ([docs/vim3.md](vim3.md#update)), restart the services, then run the pre-event check again.
- Roll back to 1.61.0 first. 1.51.0 and 1.50.0, the version that ran at MARK, still carry the four blockers fixed in
  1.52.0, S1 to S4 of the review of 2026-12-16. After a rollback to one of them:
  - Start takes only from the console, on the board inside `tmux`, because a take started in the browser holds back
    every mute of that browser until it ends (S3).
  - Before the show, end the Auto EQ and the tuning session and clear the history, because an undo can switch the test
    tone back on (S2).
  - Switch "Mark changed settings" off on every phone, because a tap on the left edge of a changed field resets it
    without a question (S1).
  - Leave unattended editors on the DCX2496 page, which only reads, because scrolling over a fader or a double click
    changes the device at once (S4).
