# TODO

Items marked `(internal)` are tracked outside this repository.

## Event 2026-12-19

Krampustek, together with PSL and Innschleife, indoors at Gasthof Gut Staudham near Wasserburg; MARK Salzburg
comes before it on 2026-12-12, indoors as well (owner, 2026-12-09). Both run on the VIM3.

Review of 2026-12-16 at 1.51.0, read in the code, not run on the rig. The ids (S1, D1 and so on) are those of its report
`~/.claude/plans/review-sdwa5-dsp-2026-12-16-report.md` on stefan-notebook, which also holds the workarounds; F1 to F10
are the findings of its follow-up of 2026-12-17 at 1.61.1. Decided from its list: 1, no show lock per browser (owner,
2026-12-17); 2, the DCX crossover link and stereo link stay on (hall log 2026-12-17 13:05), since D1's fix compares
the whole state after each step, and only the look at the DCX display for LR24 at 2.5 kHz is open; 3, a cut-off take
gets the notice "Put the device back" (S6, 1.56.0), and the bridge switches no tone off at its start. Decisions 4
(`dcx set --allow-boost`, `bench --yes`) and 5 (Auto EQ level) wait until after the event.

- (very high priority, owner 2026-12-30) **Bug in the event procedure: changes and boxes stay without a take.** The
  runbook asks for final sets of every box before the pair is saved, but nothing checks it, and it names neither
  single ways nor each top.
  Missing at Krampustek (2026-12-19, `docs/krampustek-sessions.html`, Takes and method):
  - no way of a top alone, although the hall had both ways of every Tecnare; so the silent horn way of the centre top
    could not be traced to a way, a channel or a socket
  - only one side top alone (`top-l`, the physically right one), never the other
  - SKRAM and Flexy alone only before the tuning; after the 161 Hz cut and the last −3 dB on the tops only the whole
    stack (`stack-ear`), no group
  - the tops' delay, whose check came after the mics were packed ("Tops 1.30 to 1.45 ms earlier" below)

  To do:
  - runbook: one list of sets per event. Every box alone, each top on its own, both ways of a bi-amped box alone and
    first at −30 dB as in the hall; after a change the group it touches and the stack; the mics stay up until the list
    is complete
  - single ways need the DCX mutes of `tools/hall/take-ways.sh`, whose gate refused every set at the venue (item below),
    so that gate comes first
  - Event page: "Save the pair" names every set that is missing or older than the last change of its outputs, and goes
    on only with a reason, which it logs
- (high priority, owner 2026-12-31) **One routing page for every DSP, the DCX2496 included.** Today the Matrix page
  (`templates/editor/page/_matrix.html.twig`) routes inside one 8x8, and the DCX2496 has a page and a command of its own
  (`_dcx.html.twig`, `sdwa5-dsp:dcx`), so a source that has to reach a top behind the DCX is set in two places.

  To do:
  - the Matrix page becomes the Routing page and shows every connected DSP
  - the owner states the cabling once: which output of which DSP is plugged into which input of which other DSP. It is
    saved with the rig, and a cabling that leads back into itself is refused
  - a DSP that gets a signal from another one adds its outputs to the main matrix, so a stereo source is routed directly
    to an output of the last DSP, and the software sets every matrix on the way (transitive, over any number of DSPs)
  - Preview names every device and value a connection changes before anything is written; when one device fails, the
    others go back. An output in between that also feeds something else gets a warning
  - the DCX controls (sources, crossover, delay, polarity, mute) sit at its outputs on the same page
  - the command line gets the same model: state the cabling, route from source to output, list the paths
  - the bench test of the DCX2496 (item 8) and of several DSPs (item 9) come first for writing to a device; model, page
    and preview need neither
- (proposal) **Merge or drop the parked branches of 2026-12-11, after the event.** 18 branches on `origin` were never
  merged, because 1Password was locked that night: the stack from `feature/tune-compare` (1.50.0) to
  `feature/crossover-pairs` (1.65.0), each on top of the one before, with the analyzer, the wizard analyzer and the take
  countdown, and `feature/dcx2496-review-fixes`. Their version numbers collide with `main`, and the top one conflicts
  in `CHANGELOG.md`, `README.md`, `TODO.md` and `composer.json`. The take countdown of `feature/take-countdown` is in
  `main` through `feature/countdown-ui` (`src/Countdown/`), so that branch's countdown is not merged again. To do:
  merge the stack in one go with new versions, run the CI and the browser checks, delete the branches.
- (proposal) **Left over from the Codex review of 1.52.0.** A logout in one tab during a take in another can be undone,
  because Symfony's `ContextListener` writes the login back when the take answers. `Tuning::apply()` and `revert()`
  lock the measurements of DSP 1 only, not those of a second 8x8. The open event streams and the takes share the 16
  PHP-FPM workers with Mute (`deploy/vim3/php-fpm-sdwa5-dsp.conf:10`), so 15 open editors plus a take leave none. To
  do: no write-back for API answers, the lock of every DSP in a fixed order, a pool of its own for `/api/events`.

- (proposal) **The restore after a take can undo what someone set by hand meanwhile (S24, review of 1.56.0).** A mute
  pressed during a take, or between a cut-off take and "Put the device back", is undone, because the restore writes the
  saved values without a look at the current ones (`Playback::putBack()`). The file also does not name its device, so a
  bridge connected to another 8x8 meanwhile gets the frames. To do: mark the take's mutes in the editor, keep a mute set
  by hand, store the target in the file and refuse another one.
- **Routing in order and known restore points, in the week before 2026-12-19 (owner, 2026-12-12).** At MARK the
  8x8 held only a TEST preset, the show configuration was rebuilt from `sdwa5-3d/docs/signal-chain.md` on site, and
  the DCX had a stray delay, a 100 Hz LF high-pass, inverted polarity on every output, swapped OUT2/OUT3 settings
  and wrong sources; the right Tecnare had LF and HF swapped and the tops left and right swapped, worked around on
  the 8x8 with OUT5 ← IN2, OUT6 ← IN1 (log: `files/measurements/2026-12-12-mark-salzburg/context.md`). The first
  RS-232 read on 2026-12-16 (`files/measurements/2026-12-16-egitlweg-6-hall/dcx-before.json`) has OUT1 (A) and OUT2
  (B) as the low ways and OUT3 (A) and OUT4 (B) as the high ways, which fits only a cabling that crosses OUT2/OUT3,
  and every crossover filter as Butterworth 24, where the MARK log names LR24. To do: fix
  the cabling at the source (DCX straight 1:1 to the TIP10000q and sub order low to high, sdwa5-3d TODO `## SIG`),
  undo the 8x8 workaround, then store the 8x8 show state in a U-slot and as a preset file, read the DCX state
  over RS-232 (`sdwa5-dsp:dcx state`) and store a DCX preset, and commit both under `files/presets/`, which needs
  an exception in `.gitignore` because `/files/` is ignored. Restore and pre-event check:
  [docs/event-runbook.md](docs/event-runbook.md).
- (proposal) **OUT7 and OUT8 cross into the UMC1820's IN6 and IN5 (owner's question, 2026-12-17).** OUT7 goes to IN6
  because IN6 is the reference input that `sdwa5-dsp:tune --rig=device` takes by default since 1.18.0
  (`--reference-input=6`, `docs/routing.md`), and IN5 holds the bench loop of OUT8. To do, after the event and only if
  the owner wants numerical order: OUT7 → IN5 and OUT8 → IN6 together with the reference default, `measure
  --reference`, `tools/hall/take-ways.sh`, the runbook and the wiring page; otherwise keep it. Owner decides.
- **Noise building up slowly to a pop at MARK (19:48, log), cause unknown.** IN3/IN4, open because the DJ mixer
  was not connected yet, were muted as the first suspect, and the noise was not traced further. On the hall rig
  with the amplifiers turned low, run the show configuration idle for ca. 10 minutes with IN3/IN4 open, then with
  the DJ mixer connected, then muted, watch `sdwa5-dsp:meters` and record the outputs, then repeat with the DCX
  alone. A pop can destroy a compression driver, so the cause is found or ruled out before the event.
- (proposal) **The wizard's transfers and align loss fail on sub takes in a reverberant hall (hall measurements,
  2026-12-16 and 2026-12-18).** The
  first pass of `TransferFunction::analyse()` (`src/Measurement/TransferFunction.php:81-84`) finds the lag in a
  SCOT-weighted cross spectrum of two segments (`LAG_SEGMENTS`), so every bin counts alike, and the bins above a
  sub's band, which hold only noise, can outweigh it (inferred from the code; the fixture test below is the check).
  Measured 2026-12-18 over all 432 mic-takes of the hall: the first pass missed the lag in 20 of 270 sub
  mic-takes (7.4 %), with a lag peak of 10 to 27 dB against 33 to 42 dB in the good repeats of the same mic, and in
  none of the 162 tops and stack mic-takes; the missed take's coherence collapses (best γ² 0.06 to 0.66).
  `take-ways.sh` now leaves such a repeat out of a set's agreement (`LAG_OUTLIER_DB`).
  In take `skram-1` (SKRAM on OUT4, MARK cabling) In2 got "no clear peak (lag −4192 samples)" and γ² 0.11 to 0.28
  from 40 to 250 Hz, although its SNR there is 27 to 42 dB and a 30–300 Hz cross correlation with IN6 peaks
  clearly at 1380 samples, 275 samples after In1, which fits F2 lying 2 m behind F1. In1 and In3 read "inverted"
  (peak phase −155° and −161°) at 18.0 and 23.9 ms, while the band-passed correlation peaks positive 5.1 ms later,
  so for a band-passed box the polarity word reflects the filters' phase as much as the wiring. The wizard builds
  on the same transfers (`DeviceRig`, `src/Tuning/ComplexResponse.php:43`), and the item above plans to refuse
  mics that disagree in polarity. To do: weight the first pass by coherence as the second does, or leave out the
  bins without signal; "unclear" instead of a polarity when the coherent band is narrow; a test with a
  band-passed fixture at In2's SNR. The take stays in `files/measurements/2026-12-16-egitlweg-6-hall/` for the
  check. Also measured 2026-12-18 (wizard session `20261218-080030`, `wizard/`): `align flexy skram --from=40
  --to=160 --runs=5` refused in run 1 because M2 at 10 m read SKRAM inverted and M1 not, while `check` had called
  SKRAM "dead" at M2 and its sub coherence there stays at 0.6 to 0.84; a mic should vote on polarity only from
  bins with γ² ≥ 0.9 in both groups, else count as "no solution" (warning) as the docs describe. Measured later
  that day with segments of 65536 samples (`skram-both-wiz`, `flexy-both-wiz`, `subs-both-wiz`): γ² from 40 to
  160 Hz is 0.94 to 0.96 at M2 and 0.98 to 0.99 at M1 and M3, so the low coherence comes from the 16384-sample
  segments of `TransferFunction` (`SIZE`, 0.34 s), which the hall's reverberation outlasts. `Align` adds two
  more: its loss weights every bin alike, so 80 to 160 Hz outweigh 40 to 80 Hz three to one, and SKRAM normal at
  −2.2 ms and inverted at +2.3 ms scored within 0.1 dB of each other, although the measured pairs differ by 7 dB
  at 39 Hz (`subs-cand-i`, `-n`, `-h`); and between groups of different bands the full response puts the best
  sub/top delay at +8.1, +0.9 and +1.65 ms at M1 to M3; with a gate around the tops' arrival the mean over the
  three mics is lowest at +8.15 ms (20 ms gate) and +7.95 ms (30 ms gate), while the gated minima per mic still
  scatter (20 ms: +8.65, +7.80, +12.00 ms; 30 ms: +18.30, −7.45, +8.15 ms), and 8.0 ms was applied
  (`stack-wiz-aligned`). To do as well: segments that outlast the reverberation for sub bands (65536
  samples), the loss weighted by 1/f so that each octave counts alike, and a gate around the direct arrival when
  `align` compares groups of different bands. The magnitude suffers too (2026-12-18 evening, a Python rebuild
  of the wizard's view, not the PHP code): 16384-sample segments over ca. 3 s at 1/12 octave, as `eq` and
  `system` fit (`src/Tuning/Tuning.php:359,487`), against 65536 samples over 20 s at 1/24 octave put
  `subs-now` and `stack-now` 1.2 to 3.0 dB RMS apart from 25 to 250 Hz, lowest at 26 to 30 Hz (−3.8 to
  −11.8 dB, worst at M2). Replaying the same WAVs through PHP against regenerated full 10 s references confirmed
  0.87–2.25 dB RMS for group EQ and 0.98–2.10 dB for system EQ across 25–250 Hz, with M2 on `stack-now`
  reading 9.44 dB and 8.74 dB low, respectively, at 29.11 Hz.
- (proposal) **Check coherence of shorter Welch windows before changing the hall transfer estimator.**
  In `tops-again` from 2–8 kHz, the 65,536-sample estimate reached γ² ≥ 0.5 in 61 of 144 bins over the three
  mics. The 4,096-sample estimate reached 0 bins without delay compensation and 50 bins with it. Compare
  window lengths with sample alignment on more takes before changing the estimator used for the hall plots.
- (proposal) **`eq` and `level` read no DCX2496 crossover (hall review, 2026-12-18).** `Equalise::passband()` reads only
  the 8x8 filters, and the tops (out5, out6) have none there, since their 184 Hz high-pass sits in the DCX, so `eq tops`
  and `level` with the tops count from the coherent start (71 Hz in the hall, where `eq tops` proposed +3 dB at 77 and
  137 Hz). To do: take the DCX crossover into the passband when the session knows the DCX (`--dsp=dcx:…`), or let `eq`
  and `level` take `--from`/`--to` as `align` does. In the hall rehearsal on 2026-12-18 `system` proposed −9.0 dB at
  67 Hz and +3.0 dB at 281 Hz on every output, so also on the subs above their 185 Hz LPF, and `verify system` missed at
  250 Hz by 2.8 and 2.4 dB in two runs (limit 1 dB, sessions `20261218-155439` and `-155929`); whether this gap causes
  the miss is not measured. The runbook works around it (`eq tops` bands below 200 Hz to 0 dB).
- **Hall measurement of a stack and of every box alone, with three mics (owner, 2026-12-14).** The stack is 2
  SKRAM, 2 Flexy and 3 Tecnare: the two factory boxes and the self-build, whose provisional DR7 mid driver
  (inventur B-90) is replaced by a PRV D4400Ti-Nd (owner, 2026-12-16). Takes with `measure --channels=1,2,3,6
  --reference=6 --reference-output=out7`, because the option defaults to out8 and the tuning reference is Out7
  since 1.18.0. Each box alone
  and each Tecnare way alone (DCX mutes) stands on one taped floor spot with only that box plugged in, one
  amplifier chain per box type (all three tops on Tecnare R's NL4) and the mics lying on the floor, at 2 m and 4 m
  on axis and 4 m at 30° off axis (owner, 2026-12-15). Only the box then differs between takes. The asymmetry of
  the tops at Fortnox needs exactly these matched conditions (`docs/measurements.md`). The stack stands on a spot
  of its own, with the mics on stands, for the mic matching, both SKRAM, both Flexy, the tops, the whole stack, the
  wizard on the stack (item 7) and the tuned stack again. Last, every further Flexy is measured alone on the floor
  spot. Log them under
  `files/measurements/<date>-egitlweg-6-hall/` like MARK, with the mic distances, heights and angles, the stack
  layout and the hall dimensions, since the simulations of sdwa5-3d SPEC-22 get compared against these takes.
  The layout and the readings still to take are drawn on the Hall rig page (`docs/hall-rig.html`). The
  self-build's takes against the factory boxes decide whether it goes to Krampustek, which needs a further
  amplifier pair and DCX OUT5/OUT6.

Set by the owner on 2026-11-18. The system tuning (`sdwa5-dsp:tune` and the editor's Tuning page, see
[docs/automation.md](docs/automation.md)) is to measure and tune the whole rig at the event on 2026-12-19, and
it goes before the simulation baseline. The rig is one 8x8, 12 Flexy, 2 SKRAM, 2 Tecnare M2122 and the
UMC1820, without Achenbach 18; MARK Salzburg on 2026-12-12 adds 6 Achenbach 18 (owner, 2026-12-09). The DCX2496 joins the
wizard as a further DSP (`--dsp=dcx:<port>`, 1.50.0) once its bench test passed (item 8); until then its tops are
tuned as one group per 8x8 output. Its remote control over RS-232 was set by the owner on 2026-12-02. The items
are in working order.

From 2026-12-14 to the event the bench and PA items run at the hall, and the Bose home rig
(`sdwa5-dsp:tune --rig=laptop`) is out of reach until then.

3. Measure the 8x8's PEQ, allpass, HPF and LPF shapes on the bench with `sdwa5-dsp:filter-shapes` (Automation).
4. Auto EQ with three mics on the stack in the hall measurement, after the mic matching (`--mic-channel=1,2,3`)
   (Automation).
7. A dry run of the whole wizard before the event (Automation). Steps 1 and 5 ran on the home laptop
   rig with planted polarity and delay errors on 2026-12-09 (session B in docs/measurements.md). At MARK on
   2026-12-12 the bench ran B0 to B3 on the VIM3, B4 to B6 did not run, and no wizard step reached the PA before
   the hard stop (log). The rest of the bench and the PA follow on the hall rig before the event, with the
   browser wizard's live view timed on the laptop and on the VIM3 over the crew WiFi.
8. Bench test of the DCX2496 over RS-232 (Protocol): read the chip of the USB-to-RS-232 adapter
   (SdWa5 ordered two generic ones, owner 2026-12-09), then search, readback, one write and restore with
   `sdwa5-dsp:dcx` as in [docs/automation.md](docs/automation.md#bench-test). ddev opens no tty yet, so run it on
   the host or give `.ddev/docker-compose.hidraw.yaml` the USB serial major. Settle the open questions listed
   there, and preset recall, which no FOSS source covers. Collect from Sepp, by stick or a shared folder: his
   scripts, `part0.syx`, `part1.syx` (into `files/dcx2496/`, a test then checks them), `snapshot.json`, the
   decoder script, the write journals and his Codex sessions. Also capture raw ping and dump answers, ideally of a
   unit set to a nonzero id, as byte fixtures for `tests/Dcx/FakePort.php`, which packs its dumps with the
   production code.
9. Bench check of the multi-DSP session (1.26.0, `--dsp`, docs/automation.md "Several DSPs") on the 8x8 and the
   UMC1820, with a second bridge on the same unit or a second 8x8: check, apply and revert over both sockets.
   A DCX2496 joins as `--dsp=dcx:<port>` once item 8 passed.

- (proposal) **Auto EQ plays without a fade.** `src/AutoEq/AutoEq.php:219` runs Playback with its own PEQ bypass
  frames and every output as set, without `Solo`, so 1.65.0's fade does not reach it; its tone starts and stops
  abruptly on every speaker, which overshot the steady tone by 1 to 3.4 dB on the SKRAM (hall 2026-12-17). Fix:
  build a `Fade` from the played outputs' gains in the state and pass it to `run()`. Until then no Auto EQ run on
  the event rig.

- (proposal) **Tops 1.30 to 1.45 ms earlier with 12 Flexy: confirm it with a take (Krampustek, 2026-12-19).** Computed on
  2026-12-26 from the takes of the evening (`tools/hall/sub_top_gated.py`): `subs-before` and `tops-before` ask for
  −1.45 ms (single repeats −1.40 to −1.55), the after block for −1.30 ms (all three repeats), so 314 to 322 samples
  instead of 384. Every spot wants them earlier, P1 and P3 by 1.00 to 1.35 ms, P2 by 1.70 to 1.95 ms, and the sum
  loss falls from 1.29 to 0.77 dB and from 1.37 to 0.82 dB. P2 is the least sure: a 30 ms gate on the before block
  puts it at +1.00 ms. The final settings (tops +3 dB, 161 Hz cut) give −1.45 ms too. The control on the hall's
  `subs-now` and `tops-now` keeps the 8.00 ms, as decided there (−0.45 ms gains 0.15 dB). Phase and layout behind
  it: `docs/krampustek-sessions.html`, section Tops. To do at the next event with this stack:
  - the delay check of `docs/event-runbook.md`, then a stack take at the new delay. Expected at 250 Hz: +2.0 to +2.4 dB
    at P1, +1.3 to +2.6 dB at P2, less than 1 dB at P3
  - the cycle by ear with a kick drum: the tops ca. 5.5 ms earlier (120 samples) sum as well (0.54 and 0.71 dB), as
    one cycle earlier did in the hall, so no level decides it. The arrival does not either: around the crossover the
    energy of the tops comes 2 to 6 ms after the subs' on the axis and 4 to 6 ms before it at P2

- (proposal) **Tecnare 1 and 2: treble at 6.3 to 8 kHz (Krampustek, 2026-12-19).** The right top alone (`top-l`,
  DCX Out1/Out2) lies 1.5 to 6.5 dB below each hall top alone (`tec-1-solo`, `tec-2-solo`) at 6.3 and 8 kHz, least
  at P2 (1.5 to 2.4 dB), while 2 to 5 kHz stays between −3.7 and +2.4 dB (`tools/event/band_levels.py` with
  `--cal`, 0.8 to 2 kHz reference, paired by spot). The other top behaves the same, since at equal drive the pair
  (`tops-after`) lies 1.8 to 3.9 dB above the single top there, close to the 3 dB of two equal tops. At P1 each hall
  top rose 3.9 to 7.6 dB at 6.3 to 8 kHz over its 0.8 to 2 kHz level, and the venue top only 0.2 to 1.2 dB, which
  air absorption over 5 m cannot explain. The direct sound alone shows it too (1 ms before to 2.5 ms after the
  arrival, 2.5 to 4 kHz reference): P1 −9.9 to −9.5 dB at 6.3 kHz and −5.7 to −5.5 dB at 8 kHz, P3 −7.2 to −2.9 dB
  at 5 to 8 kHz, P2 +0.4 to +1.7 dB, so it is no room reverb. As built the right top stood 1.55 m right of the axis,
  toed in, with its HF plugs at ca. 199 and 228 cm, 3 to 11° above the mics, while in the hall they stood around the
  mics' height (142 and 171 against 160). Two plugs 29 cm apart cancel near 6 kHz ca. 5° below them (P1 at 5.7°)
  and add at 6.25 kHz at P2 (10.6°), which fits P1 and P2 but not P3 (hypothesis, re-analysis 2026-12-22). The
  venue log lacks the climate (reading ⑦), the tops' tilt and the capsule directions,
  and in the hall M1's treble rose by up to 6.3 dB at 10 kHz between two placements (hall log, 20:02). The DCX high
  ways were at −3.2 dB already in `dcx-before.json` at the start of the hall session, and no hall log entry sets
  them. A boost waits for the cause. To do at the next session with the tops:
  - each top alone at 1 m on the horn axis at the height of its HF plugs and once ca. 5° below, which shows the
    box without room and aim and tests the plug interference; height, tilt, spacing and capsule directions logged
  - aim if the box keeps its rise at 6.3 to 8 kHz on axis, otherwise the high-way level or a bell, confirmed by
    the listening test of the next item

- (proposal) **`tools/event/band_levels.py`: a reference set at another drive (review, 2026-12-22).** A widely
  spaced pair of tops is a poor 1–4 kHz reference: at the Krampustek the pair added 1.5 dB over one top at P1 and
  P3 against 5.3 and 4.7 dB in the hall, since its tops stood 3.1 m apart and reached those mics 0.2 to 0.4 ms
  apart, which shifted every venue-versus-hall group level by ca. 2.5 dB in the mean of the spots
  (`docs/krampustek-sessions.html`, Sub groups). `--ref-set` takes a set's 1–4 kHz as it is, so one top measured at
  another drive (`top-l` at −8 against `tops-before` at −20) needs the gain difference by hand. Proposal: correct
  `--ref-set` and `--compare-ref-set` by the drive difference the take JSONs record (`gains`), with a test, and drop
  the condition of an equal drive from the runbook's comparison of the venue with the hall.

- (proposal) **Listening test for the room EQ gate (owner, 2026-12-21).** At the Krampustek the session plan let a
  room EQ band through only as a cut and only where it lay at least 2 dB from the hall balance in the same direction
  at all three spots; above 200 Hz no band of the stack passed after the ear trim (`docs/krampustek-sessions.html`,
  Next steps). Neither rule was checked by ear. To do at the next session: blind A/B with music at the
  spots between no EQ, a cut that passes at two of three spots (such as 3.15 kHz, +3.2/+2.1/+1.2 dB at the
  Krampustek) and one boost; keep, loosen or drop the gate by the result.
- (proposal) **Bench run of the web wizard before the next event (owner, 2026-12-23: at the next rig setup).** Everything
  runs in the browser, no line needs a console command, and the log holds a row for every write and set. The bench event
  and its takes are kept. A line whose box or device is missing is skipped and noted.
  - **Setup.** 8x8, DCX2496, UMC1820, three mics, an amp and the tops; the subs for lines 10 and 13. The board gets a
    power supply of its own: on a notebook's USB-C port it held full load on one core for 3 minutes (measured
    2026-12-22), longer was not tried, and take sets and tuning load it longer.
  - **The board's clock first.** Before line 1, run the pre-event check once for its clock line. If it names an offset,
    set the clock over SSH, as long as the item "The board's clock runs wrong off-site" below is open: takes, backups
    and DCX states carry the board's time, while the log rows carry the browser's.
  - **The run**, each line with what is expected:
    1. Event page: open `<date>-bench`, add a log row, enter the taped distances and the temperature, reload. Expected:
       row and values are there.
    2. DCX2496 page: values `out6.mute=on`, Preview, Write; then choose the backup it names, Preview, Write. Expected:
       one change; the question names ca. 5 s of mute; the sheet shows out6 muted; at the end the first sha256 again; two
       rows in the log.
    3. Card "Show base": `2026-12-18-hall-tuned` for both devices, Compare, Apply. Expected: no differences left.
    4. Pre-event check. Expected: no ✗, and – only at the slot.
    5. Mic check, tap M1, M2, M3. Expected: order right, IN6 quiet.
    6. Take the matching set with the mics at one spot, Match. Expected: at most 1.0 dB, files named; a second Match is
       refused.
    7. Mics to their spots, take set `tops-before` on out5 and out6. Expected: accepted after ca. 2 minutes 5 seconds
       plus the countdown, no error 500. Note the real time.
    8. Arrivals of `tops-before`. Expected: every mic within 0.5 ms.
    9. Tuning: "Event setup", start, check with expected sides, align with `runs` 2. Expected: calibration files filled
       in, the check names the sides, two runs. It is the first wizard step with the JIT in PHP-FPM.
    10. One apply and verify, both sub groups −1 dB, "End session, keep the changes", then one Auto EQ analysis.
        Expected: both gains 1 dB lower, no session open, and the analysis ends without an error.
    11. Take set `tops-after`. Expected: accepted.
    12. Compare `tops-after` with `tops-before` (1:1, 2:2, 3:3), then with the hall's `stack-final` (1:1, 2:3, 3:2) and
        "Use as target". Expected: tables per band; the target appears in the Tuning setup.
    13. Fallback: start a session on mic 1 without calibration, apply one step, take set `fallback` on all outputs with
        mics 1 to 3, then revert and end the session. Expected: the set is accepted while the session is open.
    14. Save the show pair, download both files, store a free slot, switch the 8x8 off and on, pre-event check with the
        new pair. Expected: both sha256 shown; the check names that slot and shows no ✗.
  - **Most likely failure: the first take set.** Three causes, in this order:
    1. PHP-FPM's memory limit: the answer is a 500 and the PHP log names `memory_limit`. Compare the installed pool file
       with `deploy/vim3/php-fpm-sdwa5-dsp.conf`.
    2. The wrong capture device: digital silence, which the mic check catches. Choose the UMC1820 in the card.
    3. A set not accepted because of room noise. Take it again under a new name.

    Until it works, `measure` with `--repeats=3` from the runbook's "Fallbacks" does the same.
  - **Afterwards.**
    - Line 13 passed: delete the item "Try the runbook's fallback for a failed three-mic run on the bench" below and the
      sentence "This way was not tried on the bench yet (TODO)." in `docs/event-runbook.md`. Failed or skipped: the item
      stays and names the result.
    - Lines 9 and 10 passed: drop the try of `php-fpm-sdwa5-dsp-jit.ini` in "Use the VIM3's hardware fully" (VIM3), and
      write the seconds per take of line 7 into `docs/vim3.md#compute` and the sub-item "Offload to an on-site notebook",
      in place of its timing sentence.
    - A set above 3 minutes without the countdown: ask the owner whether the analysis moves to a CLI worker.
    - Anything else found becomes a TODO item.
- (proposal) **Try the runbook's fallback for a failed three-mic run on the bench (review, 2026-12-22).**
  `docs/event-runbook.md` records M2 and M3 after each applied step with the card Take sets of the Event page. To do: run
  it once on the bench beside an open session.
- (proposal) **`tools/hall/alignment.py` knows only the hall (Krampustek, 2026-12-19).** It fixes the hall
  mic-match files and the set names of 2026-12-18 (`alignment.py:23-28`), which `sub_top.py` and the other delay
  scripts use, so the venue analysis ran through scratch scripts and `tools/event/band_levels.py`. To do: the
  calibration files and set names as options with the hall values as defaults, and a self-check.
- (proposal) **8x8 presets from the console (Krampustek, 2026-12-19).** The 8x8 arrived on user slot U02 "MARK show
  base", because it boots the slot it last used, and no console command stores a slot: the store into U03
  "Krampustek" ran through a scratch script over the bridge socket with the editor's own calls (`Commands::presetName`,
  `Commands::storePreset`). To do: a command that stores the live state into a named user slot, with tests.
- (proposal) **`tools/hall/group_response.py` prints NaN for a range without its reference (review, 2026-12-22).**
  It computes bands only within the printed range (`group_response.py:28`), so `group_response.py <dir>
  stack-before 50 100` averages an empty 1–4 kHz reference and prints `nan` in every cell. To do: compute the
  reference bands regardless of the printed range, with a self-check.
- (proposal) **The board's clock runs wrong off-site (Krampustek, 2026-12-19).** Without internet the board had no
  time sync and ran 7 h 54 min behind, so its take JSONs, dumps and DCX states carry board times that need a
  correction (venue log). The pre-event check names the difference. To do: it sets the clock on request, with a guard,
  and the runbook says so.
- (proposal) **`tools/hall/take-ways.sh` at a venue (Krampustek, 2026-12-19).** Its γ² gate refused every set of the
  reverberant room (subs γ² 0.6–0.8 against 0.9 in the hall) while the band levels of the takes repeated within
  ca. 1.7 dB from 31.5 Hz up, so the sets were accepted by hand. It saves `dcx-before-<set>.json` without an
  existence check (line 527) and overwrote two guard snapshots, and its header prints the default trim −20 when a
  later `--trim` wins. The Event page and `measure --repeats` have the band-level gate (`App\Measurement\Agreement`). To do
  in the script: the same gate as an option, refusal of an existing snapshot name and the effective trim in the header,
  each in `tools/hall/test-take-ways.sh`.
- (proposal) **A session page for any event (review, 2026-12-22).** `tools/event/krampustek_page.py` (1361 lines)
  writes `docs/krampustek-sessions.html` with the set names, spots, geometry and prose of 2026-12-19 in its code.
  To do: a generator that reads them from a JSON in the take folder, the prose split from the computations, and a
  self-check on a small fixture.

## Realtime analyzer

**First priority for the next measurement session (2026-12-30).** Prepare the single-cabinet measurement before
the rig is packed. Give the other items in [Professional baseline](docs/automation.md#professional-baseline) and
their documentation the same priority as the event workflow. Check each feature with a repeatable recording and
document the reference, units and acceptance test alongside it.

- **Single-cabinet sensitivity.** Record the absolute mic calibration for the actual preamp setting before and after
  the session. Record RMS voltage at the speaker terminals under load, the reference signal, distance, axis, band,
  gate, boundary conditions, nominal impedance, filters and limiter state. Repeat each setup three times. Report
  dB SPL at 2.83 V and 1 m only where the reference is valid. Label the nominal 1 W conversion separately.
  Keep relative results when either reference is missing. Measure the installed ways separately with their
  protection in place, then the whole cabinet. Keep both HF horn states and both crossover revisions distinct.
- **Single-speaker wizard.** Store the calibration and traces with the take. Use the transfer function of
  `check` and `align` for magnitude, phase, group delay, excess phase and impulse arrival. Show coherence and
  distortion against frequency. Reuse the results for the simulation baseline.

The MVP of 1.31.0 has
the RTA and the live transfer magnitude, phase, coherence, delay finder and polarity on the Analyzer tab
([docs/automation.md](docs/automation.md#realtime-analyzer)). Goal, set by the owner on 2026-12-10 and a top
priority next to the scientific approach: the practice of professional tools such as Smaart and SysTune; the gap
table is [Professional baseline](docs/automation.md#professional-baseline).

### Professional analyzer features and documentation (first priority)

- (proposal) **The analyzer worker starts in the caller's directory.** On 2026-12-16 `measure` over
  `ssh khadas@… 'sudo -u sdwa5-dsp php /srv/sdwa5-dsp/bin/sdwa5-dsp measure …'` stopped before its recording with
  `proc_open(): posix_spawn() failed: Permission denied`, because it starts `sdwa5-dsp:analyzer-worker` in
  `/home/khadas`, which `sdwa5-dsp` cannot enter. `docs/vim3.md` shows this call pattern. Start the worker in the
  project directory.
- (proposal) Multi-time-window: per band a window length that falls with frequency, long at low and short at high
  frequencies
- (proposal) **Walking window and a shorter update interval (owner, 2026-12-21).** On the notebook (ddev, built-in
  mic) the tab reacted slowly. Each frame is one FFT of the newest `size` samples (`Analyzer::step()`,
  `WavTail::newest()`), computed once per interval of 0.25 to 5 s (`Analyzer::INTERVALS`). At the defaults of 8192
  samples every 0.5 s the frames see 34 % of the audio, so a clap between two windows never shows, and the curve
  moves only with the browser's average (exponential, weight 0.3, 90 % after ca. 3.2 s). One frame took 1.3 ms
  there. To do:
  - a window that walks over every sample: the worker sums the band sums of overlapping windows (hop half the
    size) over all samples since its last frame and writes their count, which the browser's average weighs
  - the interval floor from a parameter with an env override instead of the fixed 0.25 s, lower off the board, and
    the form's minimum from it
  - both checked on the VIM3 against [Realtime analyzer load](docs/vim3.md#realtime-analyzer-load)
- (proposal) Live impulse response and ETC view from the averaged cross spectrum
- (proposal) Coherence blanking: hide the magnitude where coherence is below a set threshold
- (proposal) Fractional delay: parabolic interpolation of the correlation peak; whole samples leave up to 37.5°
  phase error at 10 kHz
- (proposal) Delay tracking: a toggle that applies every search result by itself

- Stored takes, predictions and target curves as overlays, chosen in the view
- The analyzer inside the tuning wizard, with the wizard's capture, mic and reference copied, instead of the link
  to the tab

## Simulation baseline

High priority, set by the owner on 2026-11-05, and second to the event of 2026-12-19 since 2026-11-18. Before the
UMC1820 measurements serve as the baseline for the
Auto EQ and the system tuning, every speaker type is simulated, so that its frequency and phase response are
predicted from physics rather than read off the measurement they are meant to check. Simulation and measurement
are then brought as close together as the evidence allows, the way an experiment is checked against its model.
Data and experiments are designed, wherever possible, so that the comparison can be analysed statistically in
both directions, from simulation to measurement and from measurement to simulation (owner, 2026-11-05).
The speaker side, meaning the cabinet models and their inputs, is SPEC-22 in sdwa5-3d.

1. Simulate each cabinet type with established tools rather than our own code. Use a lumped-element model for
   the bass and the horn loading, for example Hornresp for the folded and front-loaded horns and VituixCAD or
   WinISD for direct radiators and reflex boxes, and BEM, for example ABEC or Akabak 3, where baffle diffraction
   and directivity matter. The inputs are the drivers' Thiele/Small parameters from their datasheets and the
   cabinet geometry of the sdwa5-3d specs, each with its provenance. Most of these tools run on Windows, so the
   win11 VM of the vendor editor or Wine is their place.
2. Simulate the conditions of the measurement rather than free field. That means the mic distance and height,
   half space or ground plane, and the setup of [docs/measurements.md](docs/measurements.md). Export magnitude
   and phase on the frequency grid and with the smoothing the measurement uses, with the phase split into minimum
   phase and excess delay, so that both sides compare point by point with the transfer function measured against
   the reference loopback.
3. Propagate the uncertainty of every input through the simulation, for example by Monte Carlo over the
   tolerances of the Thiele/Small parameters, the dimensions and the mic position, so that each prediction is a
   distribution with an interval per band rather than a single curve. Write the predictions, their intervals and
   the random seed down before measuring, and commit them. A model that is adjusted after seeing the measurement
   is no longer an independent check.
4. Plan the measurements as an experiment and measure with a known chain. Fix positions, repeats and their order
   in advance, and randomise the order so that drift, such as temperature or amplifier warm-up, does not line up
   with one cabinet or position. The chain needs mic calibration files or at least the mic matching test, the
   loopback reference for timing, and gated impulse responses or a ground-plane and near-field merge for the low
   end. Keep the raw impulse responses with the full setup, and repeat each position often enough that the spread
   is known per band.
5. Analyse in both directions with an established statistics library rather than our own code. From simulation
   to measurement, test whether each measured band lies within the predicted interval. From measurement to
   simulation, fit the physical inputs to the measurements with their uncertainty, for example by a Bayesian
   calibration, and test the fitted values against the datasheet values and their tolerances. Hold some positions
   or cabinets out of the fit and predict them, so that the fitted model is tested on data it has not seen. A gap
   is closed only by correcting a physical input with evidence, such as Thiele/Small parameters from an impedance
   sweep, dimensions measured under SPEC-5 of sdwa5-3d or a corrected mic position, and never by a fudge factor.
   Record every correction with its reason, and keep the gaps that remain, because an unexplained gap is a
   finding.
6. The reconciled model of each cabinet becomes the reference that the Auto EQ target and steps 5 and 6 of the
   system tuning predict with, next to the measured PEQ shapes under Automation.

- **Measure the single cabinets again at a higher SPL (owner, 2026-12-28).** At some point, no date set. By the
  owner's account the Flexy, for example, gets more efficient close to its maximum excursion, which the takes so far
  would not show. Not checked against them yet. To do: note the drive of the existing takes, then repeat each
  cabinet alone in rising steps with the same mic position, and compare the gain per step with the added drive.
- **Sigma of the measurements and of the simulations (owner, 2026-12-30).** Compute how certain each measured and each
  predicted curve is, and show it. For the measurements the data is there: the hall takes of 2026-12-16 hold 71 sets
  with three takes each. `tools/hall/alignment.py` averages the takes of a set and keeps the smallest coherence, but
  not their spread. To do:
  - per set, mic and band the standard deviation of level and phase over the takes, and from it the interval of the
    mean. Three takes give a wide one (95 %: ± 2.5 standard deviations), so pool the spread over similar sets
  - as a cross-check, and for a single take, the random error from the coherence γ² and the number of averages n:
    relative error of the magnitude √((1 − γ²) / (2 γ² n)). If the takes spread more than that, something changed
    between them
  - keep the systematic part apart, because repeats do not show it: mic position, calibration of the mics, room,
    temperature, drive. Estimate it from the mic matching and from takes at moved positions
  - for a comparison such as with and without horns the sigma of the difference, so that a graph tells a real
    difference from chance
  - for the simulations the sigma of the prediction per band, from step 3 above: draw the inputs within their
    tolerances many times and take the spread of the results. Also for the simple level calculation of the enclosure
    types in the docs. It covers the inputs only, not what the model itself leaves out
  - both together per band: the gap between measurement and prediction, divided by √(σ measured² + σ predicted²).
    Above ca. 2 the model or an input is presumably wrong there, below it the gap says nothing
  - a shaded band around the curves in the graphs of `docs/speakers/`, and the same numbers for steps 4 and 5 above
- (proposal) **The Flexy with one and two of its three vents closed (question of the owner, 2026-12-30).** Two boards
  split its port into three vents of almost the same width. The calculation tunes it to 41 Hz with all open, 34 Hz with
  one closed and 24 Hz with two closed. With one closed it gains 9 dB at 30 Hz at the same voltage and loses 2 dB from
  45 to 50 Hz. The same calculation fits the takes of 2026-12-17 within 3 dB on average from 24 to 125 Hz. To do: one
  Flexy without filters at a low level, with all, two and one vent open, mics on the same spot. The high-pass at 35.1 Hz
  has to move down with the tuning, or most of the gain is filtered away
- **How many SKRAM for 30 Hz, and how many more for 20 Hz (owner, 2026-12-29).** At some point, no date set. Calculate,
  and measure where data is missing, how many SKRAM play 30 Hz as loud as the rig plays 100 to 120 Hz, and how many
  SKRAM tuned to 20 Hz it takes on top so that 20 Hz is as loud too. To do:
  - the highest clean level of one SKRAM at 30 Hz with all vents open and at 20 Hz with two of four closed, and the
    level of the rig from 100 to 120 Hz. The takes so far give the response, not the limit, so this belongs to the
    measurement in rising steps above. The tunings and what closing two vents did in the hall are in `TODO.md` of
    [`SdWa5/3d`](https://github.com/SdWa5/3d) under the SKRAM's selectable tuning
  - the number from that: at these wavelengths twice as many cabinets close together add up to 6 dB at the same drive
    of each. Check with one against two SKRAM how much of it arrives
  - whether open and half closed SKRAM work against each other where both play, because their phase differs around the
    tuning
  - (decision) as loud on the meter or as loud to the ear. The ear needs far more level at 20 and 30 Hz than at 100 Hz,
    so the second takes many more cabinets
- (proposal) Pilot steps 1 to 5 on a home rig before the PA cabinets, whose Thiele/Small parameters and horn
  paths SPEC-22 still lacks. The rig is the 8x8, the UMC1820, a Rotel RA-820AX (30 W into 8 Ω) and a mirrored
  pair of Bose 301 Series II (8 Ω, one 8" woofer, two 3" tweeters, ported, owner's photos of 2026-11-18). Bose
  publishes no Thiele/Small parameters, so they come from impedance sweeps of the woofer in the box and in free
  air with an added mass, taken with REW, a 10 Ω reference resistor and two UMC1820 line inputs. The pilot
  covers the woofer and the port below about 500 Hz with near-field measurements, which neither the room nor the
  reflecting tweeter reaches. The tweeters and the passive crossover stay out, because no schematic is at hand
  and later 301 models protect their tweeters with a lamp whose resistance rises with level. The same rig gives
  the Auto EQ a living room with modes, the case of the fitter item under Automation. Step 4 also needs the
  amplifier inside the reference, here and on the PA, because the loopback ends at the 8x8's output while the
  amplifier's coupling capacitors turn the low-end phase. A resistive divider from the speaker terminal to IN7
  or IN8, which have no +48V, closes that gap once the amplifier's outputs are confirmed as ground-referenced.
  Wired out for the testbed under Automation, the woofer's sweeps run without the crossover in the path

## Rewrite

- (proposal) After the event, update the dev tools held back by the security update of 1.17.1: PHPStan 2.2.15
  to 2.4.0, PHPUnit 13.3.4 to 13.5.2, PHP CS Fixer and `ergebnis/agent-detector` 1.2.0 to 3.0.0, a major
  version (`composer update --dry-run` of 2026-12-09). Add a `.github/dependabot.yml` that groups Composer
  updates into one weekly pull request.
- (internal) dsp-updates
- (proposal) `composer validate` reports the lock file as out of date, on main as well: Composer's content-hash
  covers the `version` field, and the bumps since 1.77.0 changed it without refreshing the lock. CI installs from
  the lock and passes, so nothing else notices. Run `composer update --lock` with every bump, or check it in the
  `php` job.
- (proposal) Compact `TODO.md` (1178 lines on 2026-12-23): delete resolved items, superseded text and duplicate
  sections; never split.
- (internal)
- (proposal) Personal logins through SSO (Authentik or Vaultwarden SSO) once a second person needs own rights.
  Today one crew account
- Browser editor: check every page and dialog against the device, with a harmless round trip per control
- PHPUnit group `device` with read-only checks and reversible writes over LAN and USB
- Packaging: `sdwa5-dsp:serve`, FrankenPHP static binary, installer, desktop entry
- Vendor preset files: sdwa5-dsp reads `.prs` (docs/protocol.md). Both supplied samples are byte-identical.
  The user confirmed that reopening offline resets test tone to its default while EQ bypass and delay unit
  stay unchanged. Decided on 2026-10-04 that sdwa5-dsp writes `.prs`. The work waits for a session with the
  DSP. Check every generated file by loading it in the offline vendor editor and comparing all represented settings.
- Localization of the CLI. The browser editor has English and German catalogues in `translations/`
- Localization of messages returned by the bridge and API, including Auto EQ warnings and recording names.
  Return message codes and parameters so the browser can translate them without changing CLI output
- Remove `legacy/python/` once the rewrite has reached parity
- The meters light their red top at 0 dB, which on the calibrated scale lies 12.5 to 14.8 dB below the output
  ceiling. For programme with a crest factor of 12 to 15 dB that is about where its peaks reach the ceiling,
  while a sine or a limited signal lights it that much too early. Decide where the red top belongs. The
  decision waits for a session with the DSP (2026-10-04)

## Vendor parity evidence

The offline survey fixes confirmed UI gaps and leaves unknown protocol behavior unchanged. Each item below
uses the control ID of the parity inventory; existing Protocol and Rewrite items remain the device-test source.

### Unresolved offline evidence

The inventory audit is complete. These individual unknowns remain recorded for evidence work; no additional
screenshot queue is active. On 2026-10-04 the user put these items off until a session with the DSP.
An unknown entry path does not imply a connected-device requirement. Inspect
resources and handlers read-only before requesting another capture. Do not connect hardware for these items.

- VP-phantom-pot. The user-proposed Gain-page shot is saved as gain_phantom_candidate.png. Use a read-only Windows control dump to determine whether TfmPhantomPotent is embedded there or separate. If separate, find its offline entry path and capture labels and bounds. Device writes remain postponed; its eight unlabelled sliders are not assigned roles from the form name alone.
- VP-hid. The user found no further offline entry on 2026-10-03. Inspect executable form resources and event bindings read-only for TfmHidData. Capture if an entry path is found; otherwise record evidence of its role. Do not exclude it by name.
- VP-serial-reference-forms. The manual intends main-menu Language selection, but the captured UI and inspected official V1.0 package do not expose it. Record this as documented but unavailable in the inspected build, not a confirmed sdwa5-dsp gap. Dormant language handlers and bundled forms do not establish user functionality. See captures/vendor_menu_resources.json. Confirm any remaining serial-reference form role through read-only handler references. Reopen language capture tasks only with a vendor-documented procedure or a reproduced supported entry in an unmodified editor. The user reported Windows in Chinese with the editor still English. If the editor stayed open during that change, reopen it once to complete the test. The legacy system-locale test remains separate and optional. Reinstalling the same inspected V1.0 package is unlikely to change startup English selection. Restore Windows settings afterward. The procedure and inspected code paths are recorded in the evidence JSON. Do not patch the editor or request further Chinese screenshots solely from hidden resources.
- VP-pts. The packaged PtsSetup menu has Visible=false and binds to PtsSetupClick. Its caption refers to a count lock, but the PTS expansion and device behavior remain unknown. Inspect the handler and visibility overrides read-only for its purpose and a supported entry. Do not invoke a lock or alter device state. See captures/vendor_menu_resources.json.
- VP-information. The offline Information popup is captured. Confirm its runtime class with a read-only Windows control dump using GetClassNameW. Several named forms share this caption. No repeat screenshot or connected device is needed for this check.
- VP-memo. The packaged MemoShow menu has Visible=false and binds to MemoShowClick. Inspect the handler and visibility overrides read-only to establish its diagnostic or user-facing role. Capture only if a supported offline path is found. Default invisibility alone does not prove a helper exclusion. See captures/vendor_menu_resources.json.

- VP-unassigned-evidence. Identify tools/shots/msgbox.png by its caption, message and entry path using a read-only Windows control dump before assigning a named form. Compare tools/shots/gain_phantom_candidate.png with the runtime class of the Gain-page Mic/+48V controls before assigning TfmPhantomPotent. Neither image establishes a separate feature solely from its filename.

### Postponed connected-device work

The user postponed these checks on 2026-10-03. Their recipes remain recorded for a later hardware session;
they are unresolved, not completed. Factory Default confirmation, Process capture during a live transfer,
UnLock and ID Number Select are removed from the current screenshot queue. The user confirmed the
connection requirement for UnLock and ID Number Select on 2026-10-03. Connected-device portions of the offline items above are
also postponed. Any additional form proven to need a connection belongs here.

- VP-sensitivity. Send 55 00 33 and read input byte 9 back before extending the mode range. See the Protocol sensitivity TODO.
- VP-limit. Run the byte-51 test and observe the vendor Limit lamp. See the Protocol TODO.
- VP-clip. Compare sine and high-crest-factor programme against the vendor Clip lamp and the measured output ceiling. See Rewrite TODO.
- VP-aux-active. Observe the Aux Active LED while sweeping through its threshold and capture the meter reply. Do not infer activity from an output bit.
- VP-peq-reset. Capture Aux EQ Reset online and compare emitted frequencies with resources/factory_config.bin. See Protocol TODO.
- VP-mix. Send raw attack/release 4999, read back and capture the vendor reply before widening. See Protocol TODO.
- VP-mix-leds. Capture each LED with one and multiple selected inputs, then vary a test signal online and identify its status bytes.
- VP-camera-selector. Change only this combo online and capture the write/readback. Determine whether it is a setting or a status display before adding it.
- VP-effect-predelay. Send each raw predelay 250 and read back. See Protocol TODO.
- VP-reverb-time. Capture min/max Time writes and derive the scale from raw values. See Protocol TODO.
- VP-ip. Capture Setting ID/IP Set on a recoverable isolated device and identify the command and reconnection behavior. See Protocol TODO.
- VP-lock. Find a recovery path, then capture set/unlock/change/unset and read lock state. See Protocol PIN TODO.
- VP-id-select. The user confirmed that ID Number Select requires a connected device. In a later hardware session, identify the entry path, capture its controls and cancel without applying changes.
- VP-slots. Capture vendor preset list online and a U21 selection without overwriting a slot. Read names/occupancy and determine slot encoding.
- VP-working-startup. The user reported no visible effect from Working Status without a connected device on 2026-10-03 and confirmed there are no submenus. In a later hardware session, capture U01 writes and readback on a backed-up device before adding a startup-preset setting.
- VP-file-upload. Capture File Upload online with a backed-up isolated device and compare writes. Compare inspected file values with device readback after a separately confirmed application.
- VP-file-download. Capture File Download online and observe whether it reads device state or saves a file.
- VP-progress. Capture TfmProcess during a backed-up upload online and compare stages/errors. Add progress only after measuring event timing.
- VP-capture-TfmFactory. Capture TfmFactory through File > Factory Default on a backed-up isolated connected device, then cancel.
  The existing offline No device connected shot remains valid evidence of the restriction.

## Editor

- (proposal) **Mute first, and shown as pending until the device has it (Codex review of 1.57.0).** A mute shows as set
  when it is pressed, and the bridge reports it before the device has acknowledged it (`src/Bridge/Bridge.php`,
  `write()`). It also waits behind ordinary writes and a preset upload in both queues (`assets/lib/queue.js`,
  `src/Bridge/WriteQueue.php`). To do: mute-on goes to the front of both, an older queued unmute cannot follow it, and
  the button shows pending until the acknowledgement.
- (proposal) **A mouse click on a fader: jump or only select? (owner, 2026-12-12 at MARK and 2026-12-16).** Since
  1.63.0 a tap on touch only selects a fader and a drag moves it from its value (`assets/lib/fader_tap.js`); a mouse
  click on the track still jumps the value to that point, the native `<input type="range">` behaviour. Try a mouse
  click on the laptop first: if it should keep jumping there, close this item; otherwise `startTouch()` takes the
  mouse too, a click focuses, and the arrow keys move the fader in fine steps (0.1 dB). A fader also keeps the focus
  after a mouse drag and takes Home, End, PageUp and PageDown (F3, `templates/editor/_widgets.html.twig:30`,
  `assets/controllers/history_controller.js:58`): End on OUT3's Threshold sets +20 dB, Home on its Ratio 1:1.0, both
  switch the limiter off. Workaround: after a fader change on the notebook click on empty page space and scroll with
  the touchpad beside the faders. To do as well: `keydown` on the range input ignores those four keys, the arrows
  stay, a case in `tools/test-gestures.mjs`.
- (proposal) **The EQ graph and the EQ panel's sliders write without a question (F1).** On OUT3 a double tap on the
  graph's LowPass point bypasses the low-pass, so the sub plays full range, and on the HighPass point the subsonic
  filter goes off (`assets/controllers/peq_controller.js:357`, `templates/editor/_peq.html.twig:68`). A finger within
  9 px of a point that moves drags its frequency or a band's gain, a touch on the graph does not scroll
  (`assets/styles/app.css:553`), each wheel event over a point changes Q or the filter type without focus (`:465`),
  and a tap on the track of the HighPass or LowPass frequency slider or the selected band's Freq, Q or Gain jumps
  the value there, the only sliders 1.63.0 does not cover. A double tap firing `dblclick` on Android is inferred.
  Workaround: phones and tablets stay off the channel pages and the Aux page during the show; on the notebook scroll
  beside the EQ graph. To do: the double tap asks with old and new value as the faders do; the wheel only on the
  focused graph, summed like `wheelSteps()`; on touch a tap selects a point and only a drag of the selected point
  moves it; the two sliders use `assets/lib/fader_tap.js`; cases in `tools/test-gestures.mjs`.
- (proposal) **A double tap or Space removes a routing connection at once (F2).** A double tap on a connection, or
  Space or Enter on one focused by a click, removes it (`templates/editor/page/_matrix.html.twig:65`,
  `assets/controllers/routing_controller.js:60`), so an output that loses its only source, such as OUT3 for the
  subs, falls silent until Undo; documented as intended (`docs/editor.md`). Workaround: phones and tablets stay off
  the Matrix page; Edit > Undo brings a removed connection back. To do: the double tap asks with source and output;
  only Delete and Backspace remove, and they ask too.

- (proposal) Console commands for the remaining channel settings, first `sdwa5-dsp:delay <outputs> <ms>`. At
  MARK 2026-12-12 the show configuration had to be rebuilt from `sdwa5-3d/docs/signal-chain.md` over SSH; gain,
  mute, route and compressor worked from the console, but the SKRAM delay (OUT4 2.0 ms) and the crossover filters
  needed the editor. Also a read-back of routing and limiters, since `status` shows only mutes. 
- (proposal) Page navigation as the editor grows. Today every page is rendered into the one editor document and
  switched with `hidden`, and `editor#tab` records the page with `history.replaceState`, so the browser's back
  button leaves the editor instead of returning to the previous page. Use `pushState` plus a `popstate` handler
  so back and forward step through pages. Keep live-control pages in the document, because a
  tab switch then costs no round trip over the crew WiFi and the event stream state stays on the elements. Add
  `symfony/ux-turbo` once page-like parts arrive that need no live device state, such as a preset library,
  measurement reports or one page per device (Several devices); those become routes and Turbo Drive or a lazy
  Turbo Frame loads them without a full reload
- Link crossover points between outputs, so that a frequency set on one filter also lands on its partner, for
  example the HighPass of Out1 on the LowPass of Out2. Every pair links the frequency, and optionally the slope
  as well, which keeps the two sides of a crossover the same type and order, for example Linkwitz-Riley 24 on
  both. This is not a link group, because the two outputs keep every other setting of their own, and a link
  group mirrors the HighPass onto the HighPass. The configuration probably has no place for such a pairing, so
  decide where it lives, for example in the bridge next to the gain riders and in the saved preset file. Show
  the pairing on both filters, and decide what happens when one partner is in a link group, where the change
  then reaches every channel of that group. The system tuning (Automation, step 6) needs matching crossover
  filters as well and could set them through such a pair
- Let the plots switch between dark and light on their own, separately from the rest of the UI. That covers the
  EQ curves, the gate and compressor curves, the Auto EQ fit and the routing graph. A per-browser display setting
  next to the theme, with "follow the UI" as the default, so a dark plot on a light page (or the reverse) is a
  choice. Requested by the user on 2026-10-04
- (proposal) **A choice of themes, with the one of sdwa5.org (owner, 2026-12-28).** Today the theme is auto, light or
  dark (`THEMES` in `assets/controllers/editor_controller.js`), and both palettes are variables at the top of
  `assets/styles/app.css`. To do:
  - a display setting that picks the theme, kept per browser like the others. Each theme has a light and a dark
    palette, so auto, light and dark stay as they are
  - the look of sdwa5.org as the second theme. Its colours are in `_tokens.scss` of SdWa5Theme in `SdWa5/vps`
  - flat fader caps with a line in that theme, like those of the kick box in the header of sdwa5.org
    (`sdwa5-fader-cap` in `_kick.scss` of SdWa5Theme). The round knob also shows a state, red while its channel is
    muted or its function is off, and a red ring for a gain at the lowest step. A cap has to show the same, and the
    fill of the track, which ends at the middle of the 18 px knob, has to follow its size
- (low, proposal) **The editor as an installable app (owner, 2026-12-29, "maybe").** For later, together with the same
  wish for the 3D builder and the step sequencer of sdwa5.org: an Android APK, a PWA and an application for Linux, Windows
  and Apple. The editor needs its PHP server, which holds the connection to the device over USB or LAN. So first decide
  for each target whether the app is only a window to the server of the appliance or brings the server along. A PWA is
  the likely first step, because the browser installs it on most of these systems. It needs HTTPS with a certificate
  that the device trusts
- (low, proposal) **The editor on the VPS of sdwa5.org (owner, 2026-12-29).** In the order the owner named:
  1. first a demo that everybody can try, with the simulated device (`demo`). Each visitor needs a state of their own,
     and no visitor may reach the real device or stored files of others. An app that is only a window to a server could
     show it as well
  2. or also the analyzer working there, with the microphone of the visitor (owner, 2026-12-29). Today it reads a
     recording that grows on the machine of the server (`WavTail::newest()`), and the VPS has no microphone. The
     browser gives the sound through `getUserMedia`, after a click and only over HTTPS. To decide then: whether the
     sound goes to the server at all or is analyzed in the browser
  3. at some point maybe the control of the real device from outside. That needs a login and a tunnel from the
     appliance to the VPS, and the appliance has to keep working on its own, because an event may have no internet
- (proposal) Semantic zoom for the routing graph (`templates/editor/page/_matrix.html.twig`, custom SVG) and the
  rig drawing (`docs/home-rig.html`): one graph whose detail level follows the zoom instead of separate detail
  levels, touching mic markers stacked into one badge until zoomed far enough apart, and lines that keep their
  width (`vector-effect: non-scaling-stroke`). Keep the own SVG and add `d3-zoom` (zoom transform, thresholds
  per detail level, screen-space clustering); Cytoscape.js only if the graph outgrows that. The detail levels
  are the link view and the channel view (`assets/lib/linkview.js`, `channelview.js`). The routing graph calls
  `visibleRuns()` without `collapse` and `visibleEdge()` only filters, so collapsing a link group into one node
  needs its members' edges remapped to the group node and de-duplicated (own code, ca. 30 lines); zoom picks
  the level, d3 transitions keyed by channel id morph between them, and expanding only the zoomed region comes
  later. `RoutingGesture` maps pointers through `getScreenCTM()`, so editing works under a zoom transform. Cytoscape's expand-collapse
  draws on canvas and would cost the SVG accessibility and the `RoutingGesture` editing. Requested by the user
  on 2026-12-11
- (proposal) Phones as second measurement mic in a take. Partial: the phone records a WAV with the
  `UNPROCESSED` audio source (no AGC, no noise suppression; check that the phone supports it) during a
  `tune take`; pull it with adb, trim it by cross-correlation with `<name>.play.wav` and run
  `tools/reanalyse-take.php` on it, so magnitude and coherence come per shot. Full: a
  second capture in `tune take` that does this itself, and estimates the clock drift from the per-shot lag and
  resamples, so phase and delay are usable too. Phone colouring is relative only,
  from a match against the headset mic at the same spot. Requested by the user on 2026-12-11
- (low priority) Expose all Aux compressor settings directly on the Aux page, like the output channel
  compressor sections, instead of requiring the Aux compressor modal for ratio, attack and release.
  Reuse the shared compressor controls and preserve Aux-specific ranges and the adjacent curve.
- (low priority) Allow dragging compressor and gate threshold plot knobs to change the threshold. Cover the
  Comp and Gate pages, output and input channel tabs, Aux page and Aux compressor dialog. Reuse the threshold
  faders' bounds, step and writes, including linked channel behavior, and support mouse and touch input.
- (low priority) Add per-browser display settings for the Gate and Comp page plots. Let each page show all
  channel curves or only the selected or last-edited channel's curve. Preserve the existing single-channel
  mode as the default, and include Aux in the Comp page's all-channel view.
- (low priority) Identify gate and compressor curves with their channel link-group colours. Use curve colours,
  marks or borders consistently in single-channel and all-channel views, with channel labels so overlapping
  curves remain identifiable. Keep unlinked channels and Aux distinguishable without assigning them a link group.
- (low priority) Proposal: let the look of an idle PEQ point be chosen in the UI. Since 0.63.1 a band point that
  does nothing, and an HPF or LPF square at slope 0, is filled in the mute red on the curve. A red ring around
  the band's own colour would keep the band colour readable. If this is made configurable, it could sit as a
  setting next to the link display options and be kept per browser like them
- (proposal) **Stack view in the editor.** Add a live page that derives the speaker paths from device state and
  can overlay a recorded stack response (overlay item under Realtime analyzer). The delays and the Flexy polarity
  align the boxes acoustically, so an electrical sum would show notches that the room does not hear.
- (proposal) **Calculators and a crossover sum (owner, 2026-12-24).** At some later point the owner wants what
  [STM-D](https://stm-d.com) and [Build Your Soundsystem](https://buildyoursoundsystem.com) can do. The builder and the
  rest of that list are SCN-14 and WEB-1 in the TODO of sdwa5-3d. Analyzer, transfer function, test tone, wiring
  diagrams and event log exist here. To do:
  - calculators on a page of the editor, so that they work at an event without Internet. First those that can take
    their values from the rig: limiter, amp gain, impedance per amp channel, cable loss, mains load, distance to
    delay, sub spacing, end-fire, cardioid and sub arc. The limiter arithmetic is `LimiterSetting` in sdwa5-3d, the
    speed of sound is `DcxState::speedOfSound()`
  - the sum of the chosen curves in the EQ overview of the Gain page, which overlays the channels today.
    `response()` in `assets/lib/eq.js` gives level and phase per channel. The sum also needs the delay and polarity
    of each output and the arrival of each box, for the reason given under Stack view
- (proposal) **A picture of the editor on its pages.** `README.md` and `docs/editor.md` are the pages "DSP editor for
  the t.racks 8x8" and "Browser editor" of sdwa5.org/docs, and neither shows the editor. A picture before the first
  `##` also stands on the card and in the preview of a link, and `NAME-light.png` beside `NAME.png` is the one for
  light pages. A script takes both from the simulated device (`demo`), so they stay current

## Several devices

- Control at least two 8x8 at once. With two connected, the editor shows both control sets side by side, so
  both are controlled at the same time without switching between them. Needs a multi-device bridge (or one
  bridge per device with its own socket) and a device key in the API and the event stream
- Stable USB names per physical port through a udev symlink on `ENV{ID_PATH}` (e.g. `/dev/sdwa5-dsp-rack1`),
  since the units share VID/PID and `hidrawN` follows the plug order
- VIM3: the second 8x8 goes on the second USB port of the board, a third device on the Deco LAN port over TCP
  (port plan in `docs/vim3.md`). One bridge unit per device as a template (`sdwa5-dsp-bridge@rack1.service`)
  with its own socket and target, `usb:/dev/sdwa5-dsp-rack1` for USB and the fixed address for the network device

## VIM3

- (proposal) **`tools/deploy-vim3.sh` replaces board copies of tracked `files/` paths (hall review,
  2026-12-18).** The release carries the repo's `files/calibration` and `files/presets`, and the extraction
  overwrites the board's files of the same name; on 2026-12-18 all 7 were byte-equal, so nothing changed. A
  calibration or preset file made on the board under a name the repo also holds would be replaced silently
  (only the backup keeps it). To do: before the extraction, compare the sha256 of every tracked `files/` path
  with the board's copy and stop on a difference.
- (proposal) **`tools/deploy-vim3.sh` says nothing about changed systemd units (2026-12-24).** It installs only
  PHP-FPM's pool file and JIT ini when they differ (`install_fpm_config`). The two units, the php-fpm drop-in and
  the other files of `deploy/vim3/` reach the board by hand (`docs/vim3.md`, section Installation), so after a
  change there the deploy reports success and the board keeps the old file. To do: after the extraction, compare
  each of them with its installed copy and name every difference in a `NOTE`.
- (proposal) **The editor's device lists say nothing when the web server sees no device.** Since 1.66.1 the
  php-fpm drop-in shows ALSA and the RS-232 adapter (`docs/vim3.md`). Without it the Analyzer, Auto EQ and Tuning
  pages offered only "Default device"; let them say "no capture device visible to the web server" instead.

- (internal) dsp-board
- (proposal) The notebook cable as a path of its own in `docs/vim3.md`. On 2026-12-16 the notebook's
  NetworkManager profile `VIM3 share` (`ipv4.method shared` on `enp0s31f6`) gave the board `10.42.0.69`, NTP and
  internet through the notebook, which stayed online over its wifi. The profile has autoconnect priority 50 and
  wins on any cable, so on a normal LAN the notebook would serve DHCP, and its default `10.42.0.1/24` is the
  address path B gives the board. Document the profile with autoconnect off and a subnet of its own, such as
  `10.43.0.1/24`, and switch the notebook's profile to it. The HTTPS rollout has to know the address as well (review
  of 2026-12-16, V1): `deploy/vim3/Caddyfile:4`, the certificate's names (`deploy/vim3/sdwa5-cert.sh:66`) and
  `SDWA5_DSP_TRUSTED_HOSTS` (`deploy/vim3/env.local.dist:11`) lack `10.42.0.69`, so after the rollout the editor is
  gone over the cable. `10.43.0.1/24` lies outside the root CA's name constraints (`sdwa5-cert.sh:51`) and would need
  a new root, an address inside `10.42.0.0/24` does not.
- **Use the VIM3's hardware fully (owner, 2026-12-18: make it sweat, but not so much that it stutters).** Measured
  and partly done in 1.70.0 ([docs/vim3.md](docs/vim3.md#compute)): the JIT halves every FFT workload on the A73s
  with equal results, and the worker can be pinned to CPUs 2 to 4. Left, in this order:
  - **Board, with the next deployment.** Install `deploy/vim3/php-cli-sdwa5-dsp.ini` and
    `SDWA5_DSP_WORKER_CPUS=2-4` as in docs/vim3.md#compute, then run the live test of
    docs/vim3.md#realtime-analyzer-load at 65536 with one and with three mics and two browsers; add a Fast or
    Quality setting only if it shows lag or xruns. Then try `deploy/vim3/php-fpm-sdwa5-dsp-jit.ini` with one
    wizard step and one Auto EQ analysis
  - **FFTW on the board (1.71.0).** Time `tools/bench-compute.php` with and without `SDWA5_DSP_FFTW=0` on the
    board, then the live test at 65536 with three mics. Per-mic worker processes on the A73s only if one core is
    still not enough
  - **Offload to an on-site notebook (owner, 2026-12-22: "maybe dynamically").** The "Notebook" note in
    [docs/vim3.md](docs/vim3.md#compute) ruled it out for 6 s tuning shots, where it saves ca. 1 s of 8. Take sets
    in the web UI would be a heavier case: 20 s with three mics and the reference, analysed in PHP-FPM, which has
    no FFTW and the JIT only with `deploy/vim3/php-fpm-sdwa5-dsp-jit.ini`. Measured on the board on 2026-12-22, such
    a take needs 19.8 s there with that file, 38.4 s without it and 8.0 s on the CLI. The NumPy analyses
    (`tools/hall/pair_align.py`, `sum_check.py`, `group_response.py`) run only on the notebook, after a sync by
    hand. If the analysis is still too slow, the board hands its analyses to a worker it finds on the crew network,
    such as the same app in ddev on the notebook, and analyses alone when none answers; such a worker could also run
    the NumPy analyses on site
- (proposal) **Prove the card Arrivals with taped distances.** Its test calculates the distances back from the onsets of
  2026-12-19, since the taped ones were not logged. At the next event save the taped distances first, compare a set of one
  top, and check that every error stays within 0.5 ms.
- (proposal) **Live spectrum during a take set.** The card Take sets shows only the countdown and the result, so a dead mic
  or a wrong level shows after the first take. To do: the levels per mic, or the spectrum of the running take.
- (proposal) **A plot in the card Venue against reference.** The table lists 28 bands per mic. To do: the differences of
  the three mics and their mean as curves over frequency, with the ±2 dB of the runbook's room EQ rule marked.
- (proposal) **Tests never reach a running bridge.** A test that forgets its simulated bridge talks to `var/bridge.sock` of
  the machine and passes only where one runs. To do: `phpunit.dist.xml` sets `SDWA5_DSP_BRIDGE_SOCKET` to a path that does
  not exist, so such a test fails everywhere.
- (proposal) **Take sets: record the takes back to back and analyse them afterwards.** `MeasureSet` records and analyses
  take by take, so the countdown covers the whole set, ca. 2 minutes 5 seconds for three takes of 20 s with the JIT ini
  and ca. 3 minutes without it, and the room has to stay quiet for all of it. Recording all takes first would shorten the
  quiet time to the recordings, ca. 66 s, and the page could show the analysis as a second state in which noise does no
  harm.

- Find out whether the Deco's WAN port is fixed. Its ports are marked 1 and 2 only, which suggests auto-sensing,
  where the Deco takes the port that gets a DHCP lease as WAN. Check in the Deco app which port is the internet
  connection, then plug the VIM3 into the other port and see whether path B (`http://10.42.0.1/`) still comes
  up. If the WAN port is fixed, label it on the Deco. If it is not, drop the "WAN port only" warning in
  `docs/vim3.md`, since then the board serves the Deco on either port
- Late start of the board: with the Deco on, keep the VIM3 off (or its Ethernet unplugged) for 10 minutes, then
  switch it on and time how long until `http://10.42.0.1/` answers from the crew wifi. The measured power cuts
  cover a gap of about a minute only, and a DHCP client may wait longer between retries after a long gap.
  Silent. Add the result to the power cut table in `docs/vim3.md`. Path A does not depend on
  it, the wifi power cuts of 2026-09-28 are measured
- Vendor editor fallback without the board and the Deco: a cable straight from the laptop to the 8x8, laptop
  profile `nmcli connection add type ethernet con-name 8x8-direct ifname enp0s31f6 ipv4.method manual
  ipv4.addresses 192.168.68.20/22 ipv6.method disabled connection.autoconnect no`. First find out whether
  `192.168.68.10` is set on the 8x8 or is a lease from the Deco (`ping 192.168.68.10` over the direct cable),
  and whether the vendor editor in the win11 VM finds the device through NAT or needs a macvtap adapter on
  `enp0s31f6`. Then document it in `docs/vim3.md` next to the vendor editor session

## Automation

- (proposal) **A take that switches a sound card's PipeWire profile off never switches it back (found
  2026-12-22).** The TV and Bose takes of 2026-12-10 ran `pactl set-card-profile <card> off` at 21:16 for the
  notebook's built-in codec and for the RTX HDMI audio, and the restore stayed a planned step. WirePlumber saves the
  profile in `~/.local/state/wireplumber/default-profile`, so `off` survived two reboots, and the built-in codec had
  neither sound nor a microphone until 2026-12-22. `README.md` and `docs/automation.md` name the `off` command without its
  way back. To do: a wrapper that notes the active profile, switches the card off, runs the take and restores the
  profile in an exit trap, also after a failure or Ctrl+C; both documents name it instead of the bare command.
- (proposal) **`PaChimesTest` fails when the rider moves input 1 during the countdown (twice: CI runs 50339110175,
  2026-12-18, and 51965170379, 2026-12-26, a change of `TODO.md` alone).** The test sets a rider on channel 1 (`ride`, target −24) and then expects the whole 8x8 state after
  the countdown to equal the state before; on the CI runner IN1 and its linked IN2 read gain 399 instead of 400, one
  rider step, while the same code passed locally and on `main`. To do: compare the state without the ridden inputs'
  gains, or stop the rider's steps during the test (fixed input level), and run the test in a loop to confirm.
- (proposal) **Any `ddev exec` restarts the main checkout's bridge, also from a worktree session (found
  2026-12-18).** The post-exec hook of `.ddev/config.bridge.yaml` runs `.ddev/bridge-reload.sh` in the project
  root, so a session working in `.claude/worktrees/*` restarts the local bridge whenever the main checkout's `src`
  is newer than the bridge (16:54, no writes queued). Workaround: `SDWA5_DSP_BRIDGE_RELOAD=1` before `ddev exec`.
  To do: name the workaround in the README's development notes, or skip the hook for `--dir` calls.
- (proposal) **`take-ways.sh` misses a tuning session started with `--dir` (found 2026-12-18).** Its guard runs
  `console tune status` without `--dir`, so a wizard session kept in a take folder (`tune start --dir=…/wizard`)
  passes and takes run on the session's touched state. To do: give the guard the session folder (or let `tune
  status` find the newest session under `files/measurements/`), keep the deliberate case as an option
  (`--in-session`), test with a session in a temporary folder.
- (proposal) **Wizard `eq` boosts at an LPF corner (1.73.0).** The fit range now ends at the group's LPF, but the
  measurement still holds the LPF's own slope, −6 dB at the corner of an LK-24, so the fit fills it up to the corner:
  `EqualiseTest::testNoBandAboveTheLowPass` (LK-24 at 185.1 Hz, +6 dB hump at 100 Hz) gives −5.8 dB at 99.2 Hz Q 4.02
  and +3.0 dB at 185.1 Hz Q 1.60. To do: take the outputs' own HPF and LPF out of the base in `Equalise::propose()`
  as the current group bands are, add them back for the prediction, and test that no boost sits at the corner.
- (proposal) **More configurability across the existing tools (owner, 2026-12-18: "add more configurability to
  all the existing stuff").** `src/` holds 415 constants in 127 files and `tools/` 90 more. Many are device or
  protocol facts that stay fixed (`Dcx/Frame.php`, `Protocol/Scale.php`); others are measurement and tuning choices,
  such as the γ² 0.9 and 1.0 dB acceptance and `LAG_OUTLIER_DB` of `take-ways.sh`, `TransferFunction::SIZE` and
  `PEAK_RATIO_DB`, the 40 Hz fit floor and 3 dB maximum boost of `FitSettings`, the take repeats and trims, and the
  chart smoothing. To do: an inventory table in `docs/` (constant, file, what it decides, fixed or setting), then
  each setting group through the existing pattern of `CountdownSettings` and `RiderSettings` (settings object,
  editor card, console `set`, API endpoint), with today's values as defaults. The countdown item below is the
  first such group.
- **Countdown: quiet phase and phone vibration as settings (owner, 2026-12-18: "fully configurable audial and
  visual countdown").** The overlay's orange "Quiet please" phase starts 10 s before the take and phones vibrate
  over the last 5 s, both fixed as `QUIET_SECONDS` and `VIBRATE_SECONDS` in `assets/lib/countdown.js`. To do: two
  `CountdownSettings` fields (the name `quiet` is taken by the quiet chime's level), the countdown card,
  `countdown set`, translations, JS and PHP tests and the table in `docs/automation.md`. Then delete
  `tools/hall/countdown.sh` (notebook chimes), which `take-ways.sh` no longer calls since 1.72.0, with its lines in
  `README.md` and `tools/hall/README.md` and the docblocks that name it (`src/Countdown/Countdown.php`,
  `BoardChimes.php`, `tests/Countdown/CountdownTest.php`).
- (proposal) **Three takes by default in every recording path (hall session, 2026-12-17).** The rule of at
  least three takes per setting lives in project memory only, and every hall set of 16. and 17.12. is a single
  take. `tools/hall/take-ways.sh` (since 2026-12-17), the Event page and `measure --repeats` take sets. One take per
  call: `tune take` and the wizard shots, `auto-eq`, `bench`, `filter-shapes` and `tools/home-rig/take.sh`. To do: the
  same `--repeats` and `--reason` there, with the rule of `App\Measurement\Agreement`.
  The agreement check of `take-ways.sh` takes a band only when its lowest bin reaches γ² 0.9 in every take, so narrow
  interference notches at a spot far off a box's axis reject a set whose takes agree: `tec-2-stack-hf` at M3
  (2026-12-19) had no such band, while its three takes differ by at most 0.14 dB up to 12.5 kHz; use the share of
  bins with γ² ≥ 0.9 per band instead.
- (proposal) **Split `src/Tuning/Tuning.php` (1090 lines since 1.92.0).** The wizard class holds every step
  (gains, align, phase, level, eq, system, verify) beside apply, revert and the session store. Move the steps into
  one class each behind the existing public methods, so the next wizard fixes land in small files.
- (proposal) **Wizard overlap mode for groups sharing a band.** Automatic region where both are coherent and
  within 6 dB, loss weighted by the weaker group, up to two allpass bands. 1.64.0 gives only a manual region
  (`--from`, `--to`); two subs that cross several times still need it set by hand.
- (proposal) **SKRAM and Flexy: overlap or split by a crossover, once more SKRAM are built (owner,
  2026-12-18).** Both play the same band (SKRAM 19.7 to 185 Hz, Flexy 35.1 to 185 Hz, LR24) and are matched only
  by delay, polarity and the Flexy cut at 104 Hz. Before the alignment (SKRAM 192 samples, Flexy not inverted)
  the phase of SKRAM against Flexy was −65 to −110° from 50 to 125 Hz and ±180° at 39 Hz at all three mics. The
  hall pick (Flexy inverted, SKRAM 302 samples) gains 9.4 to 11.6 dB at 39 Hz but trails the other two
  candidates by 1.2 to 1.5 dB at 157 Hz (`subs-cand-i`, `-h`, `-n`, hall 2026-12-18). A crossover (SKRAM below,
  Flexy above a split point the study picks) leaves one crossing instead of a shared band, but each band then
  gets only one box type's output; overlap with allpass bands (item above) is the third option. To do once there
  are enough SKRAM to carry the low band alone: measure the three options with three mics in the hall, as
  whole-stack takes like `stack-wiz-aligned`, compare the summed response from 31 to 250 Hz, its spread between
  the mics and the maximum level of each option, then decide; a simulation first is optional (sdwa5-3d
  SPEC-22). Computed on 2026-12-18 from `skram-now` and `flexy-now` (`tools/hall/param_checks.py sub-split`,
  one SKRAM and one Flexy per side): a split at 50 to 99 Hz (LR24, same polarity, best SKRAM delay) sums
  within 0.21 to 0.33 dB of loss but is 4.8 to 5.9 dB quieter from 31.5 to 125 Hz than the overlap, for an
  SD from 31.5 to 160 Hz of 2.7 to 3.4 dB against 4.3 to 4.8 dB at M1 and M3 and no gain at M2.
- (proposal) **Flexy: the hall's cut at 104 Hz and the ear trim add up (Krampustek, 2026-12-19).** The hall
  wizard's Flexy bell (−6 dB at 103.9 Hz, Q 1.42, in `2026-12-18-hall-tuned`, set with 2 Flexy against 2 SKRAM)
  kept the 12 Flexy 3.3 to 3.7 dB below their maximum from 100 to 160 Hz before the ear trim; with the owner's
  trim (−4 dB at 161.2 Hz, Q 1.01, both subs) it was 5.0 dB at 100 Hz, 5.9 at 118 and 6.9 at 160 (filter model,
  `applied-response-trim1.json` and `-trim2.json` in the take folder). To do at the next event with this stack:
  one stack take and a listen with and without the 104 Hz cut.
- (proposal) **Show base parameters that were inherited or set without a measured comparison (review of
  `2026-12-18-hall-tuned`, owner 2026-12-18).** The sub pair, the tops delay, the Flexy and tops cuts, the Flexy
  high-pass and the sub/top split rest on hall takes (Parameter certainty on the Settings page); these do not: (1) the
  horn way's −3.2 dB and the 2510 Hz LR24 split of the Tecnares, both from the MARK DCX state, measured as a sum
  in the stack on 2026-12-19 (`tec-1-stack`, `tec-2-stack` with their `-lf` and `-hf` sets, each top alone, mics
  on P1 to P3): the full set equals low way plus horn way within 0.03 dB; at 2.5 kHz the horn way lies 1 to 3 dB
  above the low way on the axis, and the ways are 90 to 126° apart at 2 to 3.2 kHz (horn way ca. 0.1 ms late,
  inferred from the phase), so they add as a power sum, not in phase; the −6 dB notch the floor mic F2 showed on
  2026-12-17 is not there at the stand mics. Delaying the low way by 0.05 to 0.15 ms, predicted from these sets
  (low way shifted plus horn way), gains only 0.5 to 1.6 dB at 2 to 3.2 kHz on the axis, loses 0.5 to 0.9 dB at
  30° and stays within 0.5 dB over 1.2 to 5 kHz, so the split stays as it is; (2) the compressors of OUT3 and OUT4
  ("Limit from 11.5 dB"), from the MARK preset, never checked against the MM14K and the drivers. To do: (2) from
  the amplifier and driver data; the printed HF horns on Tecnare 3 are the next item.
- (proposal) **Tecnare 3: treble deficit and the printed horns (hall, 2026-12-18).** The horn takes `tec-3-horns` and
  `tec-3-final-nohorn` (and the reference `tec-1-final`) also played Tecnare 2, because the show pair links Out5 with
  Out6 (next item). With Top R muted on the DCX (`tec-3-horns-solo`, `tec-3-nohorn-solo`, Tecnare 3 alone on the floor
  left of the stack) the horns raise the direct sound (first 3 ms) at P1 and P3 by 2 to 5 dB at 8 to 12.5 kHz and turn
  its phase by 20 to 70°, at P2 (30°) by 1.5 dB at most, but leave the room response from 2 to 16 kHz unchanged on
  average (+0.1 dB). On the same spot as Tecnare 1 on 2026-12-17 it matched within ±1 dB from 250 Hz to 2.5 kHz but
  read 2.4 to 3.9 dB lower from 2 to 16 kHz (third-octave mean per mic, up to 12 dB at 8 kHz). Its horn way alone
  (`tec-3-nohorn-hf` against `tec-1-hf`, `tec-2-hf`) reads +1 to +2 dB at 1.6 to 2.5 kHz, 1.4 to 4.5 dB lower at 2.5
  to 6.3 kHz (the mid driver's band, yet all three carry the same PRV D4400Ti-Nd (owner, 2026-12-18), so its own
  passive network or its mid horn) and 3.6 to 7.7 dB lower at 8 to 16 kHz (the band of the HF drivers behind the −5 dB
  L-pad), with a notch of up to 12 dB at 8 kHz just above the 6.5 kHz MF/HF split, probably from how the ways sum
  there with the D280Ti-B in reversed polarity; the DCX was identical for all three. By the design the L-pad moves
  the point where both branches get the same voltage from 6.5 to 7.9 kHz
  ([its parts](https://sdwa5.org/docs/build-plans/self-built-top-2x12/#crossover), 2026-12-29). A notch at 8 kHz and the
  missing level above it would both fit a pad that these HF drivers do not need. Calculated without it (2026-12-30),
  the full take of 2026-12-17 comes from 4 to 7 dB below the factory pair to between 3 dB below and 1 dB above it, from
  6.3 to 16 kHz and with both ways equally loud at the same voltage. The 2 to 3 dB missing from 3.15 to 5 kHz stay. Pad
  and drivers together are 4 Ω like the drivers alone, so only the 1.75 Ω gets bridged and the 5.14 Ω taken out. Then
  25 V give each HF driver the 80 W it is rated for, so its limiter row comes first. Decided by the owner on
  2026-12-30: the design omits the L-pad. `sdwa5-dsp:passive-split` agrees (2026-12-31): from 3.15 to 16 kHz the
  design with the HF horns follows the mean of the factory pair within 0.6 to 0.7 dB (standard deviation), the best
  of all splits from 3 to 12 kHz and pads up to 10 dB within 0.5 dB, and the pair differs by 1.0 dB from each
  other. The horn way then needs 1.4 to 2.4 dB more gain on its DCX output. The rebuilt board still needs a
  measurement. On an amplifier at 26 dB its DCX output then limits at −17.7 dB instead of −10.3 dB,
  which also holds the mid driver at 80 W. The gain of the M60D is measured before that. To do: the board checked against
  its design; a near-field take at the mid horn mouth of Tecnare 3 and of a factory box (same driver, so the
  difference is network plus horn); then the same take without the L-pad, which the owner dropped on 2026-12-30, and the
  polarity at 6.5 kHz checked with a near-field take of the horn way with each polarity; meanwhile a shelf on its own
  DCX outputs; its limiter rows before it runs as a center channel on DCX OUT5/OUT6.
  The horns act on drivers that play: the solo takes change with them.
  At Krampustek (2026-12-19), as centre top on DCX OUT5/OUT6 through the GISEN M60D, its horn way played nothing:
  5 to 16 kHz read −35.9 dB against one Tecnare at the same drive, the noise floor, also in the retake after the
  owner's check (`center`, `center-2`); the low way read +10.0 dB from 160 Hz to 1.6 kHz, probably the higher gain
  of the M60D, since every amplifier's knobs stood fully up (owner, 2026-12-22).
  It stayed muted for the show. The owner suspects that its Speakon sat in the wrong socket of the M60D, probably
  the right one, not certain (2026-12-30). That explains the silent horn way if this socket has nothing on pins 2±;
  as the low way played its own band, 1± there must have carried the low way's signal. To do first: read which
  channel sits on which pins of both M60D sockets, then a short quiet noise take of Tecnare 3 at the other socket.
  Only if the horn way stays silent there, the rest of its path (drivers, M60D channel, cable). Then its level
  −10 dB at the M60D or on the DCX with the stereo link off, then the centre alone measured again, its delay
  included: its low way reached P1 0.26 ms after the first side top although it stood ca. 20 cm nearer, so its
  path lagged by 0.8 to 0.9 ms (M60D or the box; venue log, 2026-12-22).
- (proposal) **Measure the Eighteen Sound 15″ 2-way top (docs, 2026-12-24).** The build plan pages of the Flexy, the
  Achenbach 18 and the SdWa5 2×12″ top on sdwa5.org/docs/ show and link their measurements. This top has such a page
  too, but no take exists here. Measure one box alone as in "Hall measurement of a stack and of every box alone", then
  add a section "Measurements" to `published/eighteensound-2way-15/README.md` in SdWa5/3d.
- (proposal) **Arrival cross-check: the rest (owner, 2026-12-18).** `tools/hall/arrivals.py` runs on every set
  with its saved DCX state; `arrivals-2026-12-19.md` lies beside the takes (0.045 ms RMS; the stack way sets of
  2026-12-19 01:05 fit within 0.07 ms, so no stand moved). Open: M1's spot after 19:37 (ca. 20 cm farther than P1)
  in the Hall rig readings. Shares its fit with the spatial self-calibration item.
  Then a venue layout for the Krampustek takes, from the spots of
  `docs/krampustek-rig.html` and its readings ① to ⑥, so the tool checks the taped distances there too.
  Hand check on 2026-12-22 with the stack as built (venue log, 22.12. 07:11): the left top's own response,
  H(`tops-after`) − H(`top-l`) at the same drive, has the right top's polarity and level at P1 and P3 and led it by
  0.375 ms at P1 and 0.23 ms at P3 (3-12 kHz peaks; the right top alone peaks twice at P1, 25.00 and 25.17 ms).
  With the hall latency at 340 m/s the two tops place P1 at ca. 494, 22 left of the axis, P2 at 488 and 26° right
  and P3 at 901, 23 left, or P1 9 left and P3 on the axis with the left top 8 ahead; the arrivals cannot separate
  the two. The centre top's mic-to-mic differences then miss by 0.05 to 0.06 ms for the stack as built against
  0.10 and 0.16 ms for the upright plan. Method for the venue layout: the second top of a pair from the difference
  of the two transfer functions.
- (proposal) **The room of any venue from its takes (Krampustek, 2026-12-26).** `tools/event/krampustek_room.py`
  finds the wall ahead and the ceiling from the echoes of single tops, to ca. 10 cm and without a tape: 1286 from both
  outer tops and 1284 from the centre top, ceiling 388. It holds the spots of this one event. To do: take tops, mics
  and set names from the venue layout of the item above, so the next event only needs one set per top. The side walls
  stayed below 10 dB, so a set with the mics off the axis may be needed for them.
- (proposal) **`tools/hall/sync-takes.sh` leaves files on the board (review, 2026-12-19).** It copies only the
  names a pattern matches, and a subdirectory breaks its sha256 check. On 2026-12-19 274 files (mostly 8x8 dumps,
  the DCX states of the stack way sets) and the 9 subdirectories `wizard`, `walkthrough`, `walkthrough-2` and
  `check-*` were on the board only; synced by hand. To do: a default that copies every file and subdirectory
  missing here and compares all of them.
- (proposal) **Sub arrivals from the phase (2026-12-18).** `tools/hall/arrivals.py` lists the subs unchecked:
  their 30–150 Hz envelope peaks are 4–26 ms wide and differ by up to 9 ms between two stands at the same
  distance. A group delay from the phase slope at 40–120 Hz, against each set's filter model, would check sub
  spots too.
- (proposal) **Multi-mic wizard: second review findings (Codex, 2026-12-17, on 1.61.1).** Source review, not run;
  each fix gets a failing test first; findings 1 and 3 are fixed in 1.63.1.
  - Calibration: `Response` holds the first point below the file's range and interpolates holes (lines ca. 68,
    85), so bands `mic-match` left out at low γ² still get a correction. Carry the valid range into the take and
    flag or exclude the bands outside it.
  - Step 7 reopens calibration files per position (`RigFactory.php` ca. 46), so a file overwritten between
    positions mixes versions in one fit. Snapshot the curves at session start or refuse changed contents.
  - With `--mic-map` the level proposal hears raw mapped inputs, while verify compares the calibrated three-mic
    average (`DeviceRig.php` ca. 159, `Tuning.php` ca. 385). Verify in the proposal's capture mode, or refuse.
  - `Mics.php` ca. 50 builds the band list from the first mic only; a reloaded take whose first mic lacks a
    band loses it. Use the union.
- (proposal) **Measurement settings per run and permanent, longer and walking windows (owner, 2026-12-17).**
  Measured on 1.61.1: the wizard on the device rig records 6 s per shot (`RigFactory` reads a rig key `seconds`,
  but neither CLI, API nor browser sets it); `measure` records 10 s (`--seconds`); both analyse the transfer with
  windows of 16384 samples (0.34 s) at half overlap and stop at `TransferFunction::MAX_SEGMENTS` = 32 (ca. 5.6 s);
  no caller passes another window size. Only the laptop rig sets its window per run (`--period`, 1.37/2.73/5.46
  s). Band levels average the whole take (`Spectrum(65536)`); for random noise their scatter is ca. 4.34/√(B·T)
  dB, at 25 Hz ca. 0.6 dB for 10 s and 0.4 dB for 20 s (theory). The hall subs reach only γ² 0.26–0.71 at
  20–31 Hz (F1, `skram-1`), which points at the short window. `feature/multi-time-window` (1.56.0, unmerged)
  adds multi-time windows to the live analyzer only. To do:
  - settings in three layers, each stored in the take JSON: code default, a permanent board default
    (Symfony parameter with an env override), per run (CLI option, API rig key, browser field): seconds (default
    20), repeats (see the item above), transfer window and maximum averages; for `measure`, both wizard rigs
    and `auto-eq`
  - windows: fixed size, multi-time window, or a window walking in frequency (the same number of cycles at
    every frequency, as REW's frequency-dependent window), all from the take's impulse response; the longest
    window decides the take length (24 cycles at 20 Hz is 1.2 s, so 20 s give ca. 30 averages). Efficient form,
    checked 2026-12-18: one inverse FFT gives the impulse response, then one FFT per window length in powers of
    two from 1024 up (24 cycles of each band's centre, as `AnalyzerFrame::mtwSize()` on the unmerged
    `feature/multi-time-window`), so all lengths together cost less than twice the longest FFT; with FFTW
    (1.71.0) a 65536-point FFT takes ca. 16 ms on the board. Nothing of this exists on main yet
  - a window walking in time: slices over each take with their spread, so a burst (fans, a door) is flagged and
    can be left out. Efficient form, checked
    2026-12-18: `TransferFunction`'s Welch pass already computes every segment's Gxx, Gyy and Gxy (16384 points,
    half overlap) and only sums them; keeping the per-segment band sums with prefix sums gives any slice of k
    segments by one subtraction per band, so slices, their spread and leaving one out cost no further FFT.
    Today nothing walks: takes sum all segments (at most 32), the live analyzer computes each frame's window from
    scratch, and the multi-time window exists only on `feature/multi-time-window` (1.56.0, behind the multi-mic
    analyzer, to be rebased)
  - re-analysis of kept device-rig and `measure` recordings with other windows, as `tools/reanalyse-take.php`
    does for laptop-rig takes, so the hall takes get the new windows without new sound
  Check the analysis time on the VIM3 for each.
- (proposal) **`AGENTS.md` with the project rules (hall session, 2026-12-17).** The rules for takes and decisions
  are on the page Scientific method (`docs/method.md`, 2026-12-26), but nothing leads an agent there. `/usr/sbin`
  paths and the pro-grade goal live only in Claude's project memory, which a session started in another folder and
  Codex never load. To do: an `AGENTS.md` that links the page and holds these two, and a `CLAUDE.md` that imports it.
- (proposal) **A test for `tools/hall/take-ways.sh` (hall tools takeover, 2026-12-17).** Only `bash -n`, shellcheck
  and the argument guards were run; the guards against the board and the DCX writes were never run off the board.
  To do: a test with a fake `sudo` and `php` on `PATH` that answers `dump`, `tune status`, `dcx state`, `dcx set`
  and `dcx restore` from fixture files, and checks every STOP and the order of the writes.
  The repeat names, option guards and set agreement have `tools/hall/test-take-ways.sh` (2026-12-17), which CI does
  not run yet; to do: a step in `.github/workflows/ci.yml` that runs it.
  The hall Python self-checks (`test-arrivals.py`, `test-hires.py`, `test-param-checks.py`, `test-plot-sets.py`,
  `test-sub-top-gated.py`)
  and `tools/event/test-krampustek-page.py` and `test-krampustek-room.py` do not run in CI either, because they need
  NumPy and SciPy; to do: a job that installs both and runs them, beside `python-tools`, which runs
  `tools/event/test-band-levels.py` since 2026-12-22.
- (proposal) **Self-check for `tools/hall/pair_align.py` (2026-12-26).** The runbook's delay check decides on SKRAM's
  delay with it, but nothing tests it on signals whose answer is known. To do: `test-pair-align.py` on synthetic takes
  like those of `test-sub-top-gated.py`, with two groups that fit, two that are late by a known time, and a gain that
  only one mic shows; then drop the last sentence of "Computed signals" in `docs/method.md`.
- (proposal) **`LaptopRig`'s docblock says a failed take is overwritten (F7).** Since 1.57.0 a failed take's files
  are set aside as `failed` (`src/Tuning/LaptopRig.php:132-133`, M2), but the docblock (`:41`) says its retry
  overwrites them. To do: one sentence.
- (proposal) **Kept recordings need room (Codex review of 1.57.0).** Nothing deletes a recording any more, and 60 s of 32
  channels take ca. 369 MB. Take sets check the free space and their writes. To do for single takes: refuse one without free
  space for it and the restore file, name the size of `var/` in the editor, check the writes of the take JSON.
- (proposal) **Calibration files with decimal commas (review of 2026-12-16, M11).** The line `31,5 0,8` is read as +5
  dB at 31 Hz without an error (`src/Measurement/Calibration.php:25`). Refuse or convert them.
- (proposal) **Cross-mic polarity in a `--mic-map` check (Codex review of 1.60.0, #6).** A take with a mapped shot
  records one mic per shot, so `check` with `--mic-channel=1,2,3 --mic-map=out6:2` skips the polarity agreement of
  the mics (`DeviceRig::take()`, `Tuning::check()`); since 1.61.1 it warns. To do: decide between refusing that
  mix and checking the unmapped outputs on every mic.
- (proposal) **`tune check` refuses on a polarity disagreement and then prints no table (hall rehearsal 2026-12-18).**
  `Tuning::check()` lets `Mics::agree()` throw, so the tables of every output are lost, although the check proposes
  nothing and `system` ran right after the refusal. With M1 to M3 spread over P1, P3 and P2, M2 at 10 m read SKRAM
  "dead" in the morning (`20261218-080030`) and with the tuned pair once "normal" (`20261218-155439`) and once "dead"
  (`20261218-155929`), while M1 and M3 read it "inverted" each time; with "normal" the check refused. To do: print the
  tables, turn the disagreement into a warning, and test both.
- (proposal) **Left over from the Codex review of 1.54.0.** With three DSPs, a refusal by the last one rolls an earlier
  DCX2496 back through the 8x8's value steps (`DspSet::rollBack()`), which loses gains over 12 dB. A DCX file names its
  port by node, so the same adapter as `/dev/ttyUSB1` needs `--any-target`. Which settings the stereo link copies in the
  output configurations lmhlmh and llmmhh, and whether it copies inputs, polarity and phase, is not measured; a write
  there that the link changes fails with the outputs muted. To do: roll back natively, save the adapter's serial number,
  measure on the bench.
- (proposal) **Left over from the Codex review of 1.55.0.** Two DCX2496 with different ids on one serial port block each
  other, since each `TtyPort` holds the port's lock (`DspSet::fromRig()`). Auto EQ marks a session "applied" before the
  write, so a refused Apply shows as applied after a reload (`AutoEqController::apply()`). `tune set` reports a name the
  8x8 shortens or trims as not taken. To do: one port per device node, a state of its own for a write that failed,
  compare names as the device stores them.
- (proposal) **The DCX2496 as DSP 2 of the wizard (review of 2026-12-16, D6).** The wizard refuses to edit a proposal
  for DSP 2 (`Tuning::edit()` validates through the 8x8's `HistoryPatch::frames()`). To do: validate an edit per DSP.
- (proposal) **`measure --neutral`.** The B1 repeat of 2026-12-16 needed every output fed by one input and flat
  (phase, delay, EQ bypass, HPF, LPF and compressor as `bench` B1 sets them), because the MARK show state fed OUT1
  and OUT2 from muted inputs, gave OUT3, OUT4 and the reference OUT7 the test tone twice and filtered the subs. A
  one-off script wrote that state through the bridge's `history` op after saving the configuration for the
  restore. The
  option would set it for the played outputs and the reference during the take and put it back with the mutes
  and gains.
- (high priority, owner 2026-12-11) **Speaker comparison, rest.** Plan and naming (`ComparisonRun`) and the spec
  reference exist since 1.48.0 (`docs/measurements.md`). Open: once `feature/tune-run` is merged, `tune compare`
  with `--mic <name>[:<capture source>]`, `--signal <name>:level=…`, `--repeats`, executing the planned takes
  through `src/Tuning/Runner.php` (no second take loop; restore the capture source afterwards); then the first real
  run, Bose L/R × headset and notebook mic, three takes each.
  Both tries of 2026-12-11 failed (`files/measurements/2026-12-11-speaker-comparison*/FLAGGED.md`): SNR below
  5 dB at −15 dBFS, below 1 dB at −13 dBFS with loud mic input, so check Bose power, cable and headset mic first;
  −13 dBFS is the highest level without digital clipping.
- (proposal) **Device volume and phones beside the level meter.** The Analyzer's "Level to target" (1.39.0) shows
  the mic band level only. Show and log the device volume where it is reported (TV via its API or HDMI-CEC, ALSA
  mixer, DSP gain) and the phone readings once phones are mics
- (proposal) **Take context over time in the session report.** Plot each take's fan speed, peak temperature and
  load over time next to its SNR and coherence, instead of the list of 1.40.0; give wizard takes (`Tuning::take`)
  the live snapshot and flags of `tune take`; store phone room-level readings as context instead of scratchpad
  screenshots
- (proposal) **Room sensors recorded with every take (owner, 2026-12-19).** Air temperature, humidity, pressure,
  absolute level and distances measured instead of inferred: the hall's arrival fit gives 335.9 m/s; a
  thermo-hygrometer read 8.6 °C and 52 % RH on 2026-12-19 at 01:45 (owner photo `hygrometer-2026-12-19-0145.jpg`
  beside the takes), 336.9 m/s by Cramer (1993), so the fit lies 0.31 % low, as much as 1.7 °C or 1.5 cm at 5 m;
  one reading against one c for four days, and a distance error of 1 % moves c by ca. 6 °C; the chips' sensors only
  bound it (VIM3 SoC 28.8 °C at idle). Hardware readable on Linux without vendor software: a Sensirion SHT4x or Bosch
  BME280 breakout on an I2C bus of the VIM3's 40-pin header (mainline drivers `sht4x` and `bmp280`, the BME280
  with pressure; bus and device tree overlay to check), at mic height away from the amplifiers; a 94 dB / 1 kHz
  acoustic calibrator (class 1 or 2) that fits the Behringer ECM8000 (tip diameter to measure; an adapter if it
  is neither ½" nor ¼"), for absolute SPL on M1, which take 0's mic matching carries to M2 and M3, as the
  assisted mic calibration item uses it, which also gives a live dB(A)/dB(C) Leq at events, so a separate SPL
  meter is only a cross-check; a laser distance meter for box and mic spots, with an open Bluetooth protocol or
  typed in. Software: `measure` stores the readings at start and end in each take's JSON (`environment`: °C, %RH,
  hPa, dB SPL offset), the session report shows them, and `tools/hall/arrivals.py` takes c from temperature and
  humidity and fits the distance scale instead. Models and prices are picked before buying.
- (proposal) **Quiet measurement mode for the notebook fans.** Even idle the fans run at ca. 4800 RPM, which lifts
  every take's background. A mode in `clevo-fan-control` (its own TODO) that holds the fans low and constant during
  a take series and stops ddev, CI and other load beforehand; `tune take` checks it and logs the state. Filed in
  clevo-fan-control

- (proposal) **Measurement database on the data model.** Takes, sessions, devices, mics, positions and their context
  live today as JSON files under `files/measurements/` and fixtures. Store them in a database whose schema comes
  from the data model item below (shared SdWa5 library), every value with source and uncertainty, so a question
  such as "which takes ran with the fans high" is one query. Plan with the data model item; migrate the existing
  archive

- (proposal) Crossover across 4 speaker channels with at least 3 bands (owner, 2026-12-10), e.g. low on the Bose
  pair, mid and high on further drivers, measured 3 times each with `check`, `align` and `phase` between
  neighbouring bands. The home rig cannot do it: the ALC256 plays one stereo pair, and the headphone jack and the
  notebook speakers get the same two signals (`--map` reaches channels 1 and 2 only). Needs a multichannel
  interface or the device rig at the event

- (proposal) Report upstream to `maantje/charts` 0.10.0 with a PR: `YAxis` sizes the left margin from the label
  of the maximum only (`src/YAxis.php:44`), so on a 0 to 1 axis the title lands on the label "0.6".
  `SessionReport::labelMargin()` works around it since 1.20.1 and goes once a release fixes it
- (proposal) Finish the routing model of 1.20.0. One node per speaker cabinet, each on its amplifier channel,
  which is 22 at the event (owner, 2026-12-09), and the column headers above each diagram instead of under it,
  where Graphviz 2.42 puts the header band whichever way it is chained (measured 2026-12-09). In the bench view
  the label of the arecord USB link sits on the 8x8 frame title
- (proposal) Frames that collapse and open by click on the Routing page: Cytoscape.js, cytoscape-elk and
  cytoscape-expand-collapse from the CDN, fed from `docs/routing/*.yaml`; the static views stay for GitHub
- (proposal, owner to decide) Generate the routing diagrams from a shared SdWa5 PHP library rather than by hand
  (owner, 2026-12-09: the hardware, music math and logic are the same across all SdWa5 projects). It would
  hold a device and port model read from the `sdwa5-3d` specs, a patch model (which output feeds which
  input, amplifier channel and cabinet), the routing model of dsp 1.20.0, and the audio math now split between
  `App\Filter`, `App\Tuning\RigGeometry` here and `src/Signal/LimiterSetting.php` in `sdwa5-3d`. It
  overlaps SIG-1, SIG-3 and SIG-9 of `sdwa5-3d/TODO.md`, which plan the signal chain schema there. Open:
  new repository `SdWa5/rig` (recommended, both projects depend on it) or inside `sdwa5-3d` (data already
  there, but dsp would pull in the Blender pipeline). The hand-drawn diagrams keep drifting apart because the
  domain rules live in nobody's code (owner, 2026-12-09: a modeling issue). Fixed by hand on 2026-12-09: the
  bench and home diagrams merged several amplifiers and cabinets into one box, the bench bridge linked to the
  DSP cell instead of the 8x8 device, and the 8x8 is a frame on the bench but a single box at the event. The
  model would fix them as rules: a device is a frame or a box by its parts, a control link ends at the device,
  one box per amplifier and per cabinet, and the same column per device type. The model and Graphviz writer
  exist since 1.20.0 in `App\Routing` and `docs/routing/*.yaml`; the library would move them. Their node labels
  copy names, counts and RMS ratings that `DeviceSpec` of `sdwa5-3d` holds, and the system frames SdWa5, PSL
  and Innschleife are its `owner` directories; `sdwa5-3d` also has the PSL and Innschleife cabinets, but no
  amplifier, DSP, mixer or XDJ-RR specs (checked 2026-12-09). A `spec:` key per node would derive the labels
  once dsp can read the specs. The same model would draw the inside of further
  devices as the Tecnare frame does since 1.24.0: DCX2496 ways, MM14K channels and link-through, TIP10000q
  channels and NL4 sockets, 8x8 and UMC1820 ports, Flexy, SKRAM and Achenbach 18 drivers, and the video
  mapping machine on OUT7 after tuning.
  Extensions (owner, 2026-12-11):
  - **Mics and interfaces as specs.** The mic tables of `docs/measurements.md` ("Mics compared") hold spec
    values with their provenance (measured, sheet, estimate) by hand; ECM8000, headset, phone, notebook mic,
    UMC1820 and ALC256 become device specs with a source per value, as `sdwa5-3d` does for cabinets, so the
    tables are derived and an estimate is visible as one
  - **Sweep of all SdWa5 projects** (`sdwa5-3d`, `sdwa5-dsp`, `sdwa5-xdj-rr`, `sdwa5-vps`, `sdwa5-pmtools`,
    `sdwa5-banksync`, `inventur`, `docs`) for further paths, objects and attributes that belong in the model,
    such as rig devices, take and measurement records, positions and geometry, events and inventory items
  - **Same sweep for structure**: redundant data or code, needless complexity, candidates for inheritance or
    composition, and code to reuse or extract into the shared library
- (proposal) A Markdown version of every docs page, so GitHub and agents read the same pages as the browser
  (owner, 2026-12-08). `routing.md` and `measurements.md` exist; `home-rig.html` is hand-written and
  `home-sessions.html` comes from `sdwa5-dsp:session-report` without a Markdown twin. Move the two rig SVGs into
  `docs/img/` and write `home-rig.md` around them for `render-docs`; let `session-report` also write
  `home-sessions.md` with each chart as an SVG file. Optionally one combined page of all four
- Measure the 8x8's PEQ shapes against the RBJ filters the fitter assumes. Include the allpass types and the
  phase of the HPF and LPF types, because the phase step of the system tuning predicts with them
- (proposal) A calibration file per mic on the Auto EQ page: a calibration slot per mic and spectra kept per mic in
  the session, so the calibration applies before the average as `autoeq --cal=<input>:<file>` does since 1.61.0
  (owner chose one shared file on 2026-12-09)
- (medium priority, owner 2026-12-10) Assisted measurement mic calibration: a guided flow that builds a
  calibration file for a mic without one, by comparing it against a reference (calibrated mic or known
  speaker response) at the same position, plus a level step with a calibrator for absolute SPL. Writes the
  file the Auto EQ and the analyzer already load. Matching against another mic exists as `sdwa5-dsp:mic-match`
  (1.60.0); left are the guided flow, the known speaker response and the level step
- (low priority, owner 2026-12-11) Measurement signal outside the editor, built on the state light (`GET /api/measuring`, 1.39.0): a large
  warning light at events, lights at the doorways, or Bluetooth speakers outside the closed doors announcing a
  running measurement
- (medium to high priority, owner 2026-12-11) Spatial self-calibration with sound and radio. At least four mics (five
  for redundancy) and three or more phones, each phone both source and mic, all positions taped into
  `geometry.json` first. Every device plays a known signal in turn, every mic records it, and the arrival time
  from each impulse response gives a distance (one sample at 48 kHz is ca. 7 mm). A joint least-squares fit
  then refines all mic, phone and speaker positions, with unknown latency and clock offset per device as extra
  unknowns and the taped positions as anchors. Once set up, any new source is located from the mics alone and
  checked against the tape, which gives the localization error. Mics come from every device at hand: the
  measurement mics on the UMC1820 (Sepp brings a new one), three or more Android phones over USB or WiFi
  debugging (`docs/adb-phone.md`), notebook mics and jack or Bluetooth headsets. Each has its own clock, so
  each gets its own offset and drift; Bluetooth mics run at 16 kHz with a large latency and weigh less in
  the fit. Recordings stay lossless on the device (WAV or FLAC, pulled over ADB); a live stream may use Opus at
  128 kbit/s or more. Radio ranging between phones, notebook and WiFi router gives a coarse start value and a
  plausibility check only: RSSI errs by metres, WiFi RTT (802.11mc, on supported Android phones and routers)
  by ca. 1 to 2 m, Bluetooth 6.0 channel sounding by decimetres where the hardware has it. Feeds
  `RigGeometry`, the delay search and the home rig drawing
- (proposal) A small microphone array as a direction finder for the spatial self-calibration above: capture with many
  channels, the array's shape as a file, the direction from the arrival time differences (GCC-PHAT, parts of a sample),
  and a position from the directions of two or more known spots. Two arrays with separate channels at 16 kHz: a rooted
  Amazon Echo of the 2nd generation (six mics in a ring of 72 mm and one in the centre,
  [measured by TECHO5](https://github.com/HuskerMinion/techo5-dot/blob/main/docs/hardware-radar.md)) and a PlayStation Eye
  over USB (four in a line, front and back look the same). Calculated for the ring: 1 to 3 degrees with clear direct
  sound, distance from a single spot only up to ca. 30 cm. Nothing above 8 kHz, so it does not replace the measurement
  mics. First step: a recording with a soft tap at each mic, which shows that the channels are separate
- (owner, 2026-12-26) Close the gap to `sdwa5-3d` and to the simulation of the speakers at about the time the
  trigonometry starts here, read as the spatial self-calibration above. Each of the three has its own items today:
  positions in `geometry.json` and `RigGeometry` here, scene files and the builder in `sdwa5-3d` (VIS-1), and
  the simulation under Simulation baseline here and SPEC-22 there. (proposal) The steps:
  1. `RigGeometry` reads a scene file of `sdwa5-3d`, and the positions the calibration finds are saved as a new scene
  2. the simulated response of each speaker type is kept by angle as data beside its spec, once SPEC-22 delivers one
  3. the patch (SIG-1) assigns delay, gain, polarity and filters of a preset to the cabinets of the scene
  4. the sum of all cabinets is shown as a map in the room of the builder and checked against the takes at the mics

  What both projects need goes into the shared library of the routing item above
- (proposal) Develop the system tuning, crossover linking and multi-way EQ on a home testbed before the PA. One
  Bose 301 Series II gets its woofer and its forward tweeter wired out past the passive crossover, reversibly,
  and plays active from Out1 and Out2 through the two channels of the Rotel RA-820AX. That gives two real ways
  with an acoustic offset and a crossover near 2 kHz, close to the 2520 Hz of Tecnare L, inside a gated window
  the room does not reach. Each step is checked against a fault or setting planted on purpose, such as a
  swapped lead, an inverted output, 0.50 ms of delay on one way or mismatched crossover types for the allpass
  step to close. A second stereo amplifier adds the other box, so that the woofers and the tweeters run as link
  groups. The tweeter needs a series film capacitor about an octave below the crossover, sized from its
  measured impedance, its high-pass in the HPF section rather than a PEQ band, a low limiter, and no EQ bypass
  until the Protocol item on `3C` is measured. Tecnare L validates the result afterwards in its own chain,
  because a bug in code under development would otherwise risk a compression driver. Horn subs against tops
  stay a PA test
- (proposal) Multi-speaker and multi-system measurement in the wizard, with one mic per measuring point,
  building on the two-mic capture of the Auto EQ:
  - **One mic per speaker**; every speaker of a rig measured separately without moving a mic, each by its own
    mic, so one capture pass replaces the mic moves between groups;
  - **A wall of systems**; several systems standing at known distances from each other, each with its own mic,
    measured at the same time or one after another, and tuned so they do not disturb each other;
  - **Reduction points**, as a later goal; mics at windows, doors or behind the boxes where the level should
    drop while the listening mics keep theirs, with delay and polarity of a second source searched for the
    least level there, as cardioid sub arrays do. A first test is the notebook mic behind the home boxes and
    the headset mic in front
- (proposal) Room level and sound transmission for the neighbours (owner, 2026-12-10). Absolute level in the
  listening room: a phone sound level app (A- and C-weighted, Leq) next to the headset mic during a pink take
  gives the offset that turns the take's dBFS into dB SPL, ±3 dB for an uncalibrated phone. Transmission:
  in daytime, the same phone in each other room of the apartment while the rig plays octave-band pink noise at a
  fixed level; the difference to the listening room per octave is the attenuation, which needs no calibration.
  From it, the highest playback level per device (Bose, notebook, TV) that keeps the other rooms under a chosen
  night target, stored as a cap the rig and the wizard refuse to exceed. Inner walls are lighter than walls to
  the neighbours, so the result is on the safe side for them
- (proposal) Phones as further mics, for the multi-speaker item above, its reduction points and the room level item: every Android phone at hand
  (Redmi Note 11 first, two mics, likely one usable channel) streams its mic with `scrcpy --no-video
  --audio-source=mic --audio-codec=raw` over wireless adb into a WAV or PipeWire source. Each runs on its own
  clock with variable Wi-Fi latency, so level and EQ only, with drift in ppm per take; check whether the phone
  applies AGC or noise suppression. `scrcpy` 3.3.4 is in trixie-backports, not installed (2026-12-10). The
  home built-in mic is useless at night levels (SNR 0–6 dB at 1 kHz, `dev-bose-a2-internal-*`)
- (proposal) Generate the home rig drawing from the geometry fixture. `docs/home-rig.html` is drawn by hand on
  2026-12-08 and drifts whenever a reading changes. `sdwa5-dsp:rig-geometry --svg` renders the top and side view
  from `tests/fixtures/home-bose/geometry.json`, and `--sweep` reports the first reflection over a grid of mic
  positions, so the mic zone of the drawing comes from `App\Tuning\RigGeometry` rather than a one-off script.
  The notebook mic marker was added by hand on 2026-12-09. The five session B mic
  spots were added by hand on 2026-12-09. The Values table's reflections still assume the planned
  mic point, not the session spots; the generated drawing should derive them per spot.
- (proposal) **`tools/check.sh`: every check of CI in one run (2026-12-22).** Two plans for the docs pages used a
  scratch script that runs coding standard, lint, PHPStan, PHPUnit and the Python self-checks side by side in ca. 35 s,
  and a second one that takes headless screenshots at 1280 and 390 px; the narrow ones showed three tables cut off or
  without column names. On 2026-12-26 both were written by hand again for 1.102.0 and 1.103.0. PHPUnit parts that run
  side by side need a `var/` of their own, because with a shared one `AutoEqControllerTest` failed once. To do: both
  into `tools/`, named in the README.
- (proposal) **Settings calls the muted centre top "Top L · Full-range" (2026-12-22).** The line under "Settings at a
  glance" joins the 8x8 label with the DCX name of outputs 5 and 6, which feed Tecnare 3 in the centre. To do: a label
  for these outputs in `stack-report`.
- (proposal) **`docs/measurements.html` is wider than a phone (2026-12-24).** At 412 px it scrolls 192 px sideways: a
  checksum of 64 characters and the table with eight columns stick out, measured in Chromium. To do: `code` breaks
  anywhere outside `pre`, and wide tables of `templates/report/markdown.html.twig` scroll inside their own box.
- (proposal) The collapsed Krampustek view `docs/routing/krampustek-level-1.svg` (2244 pt) is wider than the full
  view (2106 pt), probably one long label in `docs/routing/krampustek.yaml`; cosmetic, since diagrams now fit
  the window.
- (proposal) **Routing diagrams: links run through label text (2026-12-22).** Measured on the committed SVGs: the own
  link crosses "2 × L, R as 4 × XLR …" (`krampustek-full`, `krampustek-level-1`) and "OUT5, OUT6 to IN_A, IN_B"
  (these two, `mark-full`, `mark-overview`), and another link crosses "L, R to IN3, IN4" (`mark-full`) and "ch 1, ch 2
  to AV/AUX" (`home-full`). Padding of 11 pt around the labels does not clear the own links. To do: try a
  background in the page color behind the label text, light and dark, drawn after all links by `SvgPostProcessor`.

## Rig import

- Take the limiters and the output gains from the audio routing table (`Audio Routing.xlsx`) instead of typing
  them into the editor. The first step covers the limiter threshold in dBu, the ratio, the attack and the
  release per 8x8 output (sheet `AmpLimiterCalc`), and the output gains, which the system tuning starts from.
  Delays, polarity, the routing matrix and the channel links can follow from the same source later. Every
  piece of data lives where it makes sense. The speakers, the amplifiers and the limiter arithmetic belong to
  the sdwa5-3d repository, which already has `src/Signal/LimiterSetting.php` and plans to take over the
  workbook (SIG-1 and SIG-3 there). The DSP settings and the corrections the system tuning measures belong to
  sdwa5-dsp and its preset files. So sdwa5-dsp imports the computed values that sdwa5-3d exports rather than
  parsing the workbook, whose Drive folder holds several diverging copies of the limiter sheet. Three things
  need settling before the first import.
  - The sheet assumes that the 8x8's compressor threshold means dBu at the output connector, with 18 dBu as the
    8x8's maximum output. The loopback measurements show that the limiter follows the threshold 1 dB per dB
    and that the output clips at about +12.5 dB on that scale by the 100 Hz relation, or at about +14.8 dB by
    the 1 kHz relation, since a limiter holds a 100 Hz signal about 2.2 dB higher
    ([docs/measurements.md](docs/measurements.md)). Whether the scale is dBu needs a 100 Hz sine from the test
    tone, the amplifiers off and a true-RMS meter on the output.
  - Settle which column holds the output gain. `DSP_Output_Gain_Set_dB` equals the threshold by formula
    (SIG-6 in sdwa5-3d).

## Protocol

- Widen the AutoMix and Camera attack and release faders to 5000 ms and both effect predelays to 250 ms, as the
  vendor editor has them (`tools/shots/ranges/automix_max.png`, `camera_max.png`, `effect_max.png`). No capture
  sends those raw values yet. On the device, send AutoMix (`64`, channel `12`) with attack and release raw 4999 and
  the echo and reverb predelays raw 250, then read the configuration back. Both values held make the faders wider
- Find the reverb time scale. The vendor editor shows 0.1 s at the bottom, 1.96 s at raw 139 and 4.00 s at the
  top (`tools/shots/ranges/effect_min.png`, `effect.png`, `effect_max.png`), while `raw × 1.96 / 139` gives 0 s
  and 3.60 s. Capture the vendor editor online while Time goes to its maximum and its minimum, and read the raw
  values of `60`
- Mic sensitivity: the vendor editor sets 0..50 dB in 1 dB steps (`tools/shots/ranges/gain_input.png`), this
  editor offers Mic 0 dB, +1 dB and +2 dB as modes 1..3. Send `55 00 33` on the device and read input byte 9
  back, expecting `33`, with about 50 dB more gain on a mic than at mode 1. Then replace the three modes with Line
  plus a 0..50 dB sensitivity control
- Find which band frequencies the vendor editor's EQ Reset sends on the Aux. Its offline preset shows the input
  layout (61.1 Hz, 2.00 kHz, 7.13 kHz, `tools/shots/ranges/aux.png`), as this editor's EQ Reset does, while the
  device's factory Aux holds 50.8 Hz, 203.1 Hz, 500 Hz, 2.00 kHz and 10.08 kHz. Capture the vendor editor online
  pressing EQ Reset on the Aux page
- Measure what byte 61 (Aux 85), called knee since the first Python editor, does. The vendor editor has no
  control for it and sends 0, so the editor and the CLI no longer offer it. On the Out7 to IN5 loopback, set ratio
  4:1 from -20 dB and run the level sweep through the threshold of the B6 method in `docs/measurements.md` with
  the byte at 0, 12 and 255. Compare the static curves near the threshold. A softer onset that grows with the
  byte makes it a knee, and then the editor gets the control back with the measured unit
- Confirm byte 51 of the meter reply on the device, which lights the Limit lamp. Set Out1 to Limit from 0 dB,
  play a 1 kHz test tone, raise the Out1 gain and watch `bin/sdwa5-dsp meters --raw`. Bit 0 should turn on once the
  level reaches the threshold and hold about 3.3 s after it falls. Repeat on Out3 to Out8 and on the Aux, which has
  no bit in the captures. Find out whether the `FF FF` behind it ever changes
- Find what lights the vendor editor's Limit segment and the "Active" LED of its Aux compressor dialog. Run the
  vendor editor against the device with the test above and watch both
- Locate +48V (probably input byte 8) and the working status in the configuration
- Presets: recall F00 (`20 00`) on the device, and find a command that deletes a stored slot. Store, recall and occupancy are confirmed on U20
- PIN: set (`2F`), unlock (`2D`), change and unset, with the lock state from `2C` after every step. Find the recovery path first (manual chapter 6, the 4x4 projects)
- Command for changing the IP address
- Check on the device that gain raw 0 mutes an output and the Aux, as it mutes an input. The editor and
  `sdwa5-dsp:status` already show all three as muted
- Check on the device whether EQ bypass (`3C`) also takes out the HPF and LPF. Set the HPF of one output to 1 kHz,
  LK -48, switch EQ bypass on, play pink noise and record the output (Auto EQ step 2 or `arecord`). Energy below
  1 kHz coming back means it does. `response()` in `assets/lib/eq.js` assumes it does not. If it does, the curve
  drops the filters under EQ bypass, and the HighPass and LowPass Bypass buttons show red with it, like the bands
  do through `bandBypassed()`
- (proposal) **Add and connect devices in the editor, with QR pairing for phones** (owner, 2026-12-11). A menu entry or
  tab "Add or connect device", linked from every device select dropdown. For Android phones it shows the QR code of
  `adb-phone pair` (bestcodename/ai 0.215.0, `docs/adb-phone.md`: payload `WIFI:T:ADB;S:<name>;P:<password>;;`, mDNS
  `_adb-tls-pairing._tcp` then `_adb-tls-connect._tcp`) and lists the paired phones; ALSA and USB interfaces show
  their detected state. Needs adb and mDNS from the container or the bridge; fits the item "Phones as further mics"
  above

## DJ library

- (proposal) **Tell sub content from rumble at 16–25 Hz in `low_end.py` (2026-12-18).** The class counts only energy:
  among the top 12 of the run of 2026-12-18 are a rubber-chicken novelty and a whistled song, whose 20 Hz level is
  probably rumble or handling noise, not bass. Check per strong track whether the 20 Hz band is tonal (a peak in the
  0.73 Hz PSD, a glide in the loudest block) or broadband, and report it as a column.
- (proposal) **Act on the library reviews at the next library sync (owner, 2026-12-18).** Before the next export
  of the DJ library to the stick, go through the flagged tracks of `docs/library/`: replace a track flagged
  `lossy` (spectrum ends below 17 kHz) or `clipped` with a better source where one exists, give `quiet` and `loud`
  tracks their gain (item below), and listen to the 20 to 30 Hz tracks whose low end may be rumble (the whistled
  songs in `low-end-2026-12-18-20-30hz.md`). The quality review of 2026-12-18
  ([quality-2026-12-18](docs/library/quality-2026-12-18.md)) flagged, of 1273 tracks, 153 `lossy`, 332 `clipped`,
  28 `crushed` (PLR < 6 dB), 49 `quiet` and no `loud` one; 814 are `hot` (median true peak +0.9 dBTP), which alone
  needs no action. Rerun `tools/library/quality.py` and `low_end.py` on the synced stick afterwards.
- (proposal) **Correct the level outliers that the quality filter finds (owner, 2026-12-18).** First check whether
  rekordbox's analysis with the XDJ-RR's auto gain already levels the tracks on the stick, and which loudness it
  aims at; if it does, the task is only to enable and verify it. Otherwise a non-destructive path: a gain per track
  towards the library's median integrated loudness, written where the player reads it (rekordbox's track gain)
  rather than into the audio files, which stay untouched.
- (proposal) **Flexy: a depression at 141–178 Hz in the box itself (hall, 2026-12-18).** With M1 3 cm in front of
  the joint mouth of both Flexy (show chain divided out, γ² ≥ 0.99), 141–178 Hz lie 4.8 dB below 100–125 Hz on
  average, lowest at 160 Hz. At 5 m it is 5.7 dB, so the room adds only 0.7 dB; MARK showed it at 165–175 Hz. A lower
  split does not fill it: with 151 Hz instead of 185 Hz the stack's band is 0.4–1.7 dB weaker on every mic. The cause
  is inferred: the hybrid's direct and horn paths may interfere (half a wavelength at 160 Hz is 1.07 m). A point
  reading near a mouth this size is less exact above ca. 130 Hz, but the near and far readings agree. To do:
  simulate the Flexy's path lengths (sdwa5-3d SPEC-22), measure one box outdoors on the ground plane, then decide
  between a Flexy PEQ and a lower Flexy low-pass with the tops taking over.
