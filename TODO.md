# TODO

## Event 2026-12-19

Set by the owner on 2026-11-18. The system tuning under Automation, all seven steps, is to measure and tune the
whole rig at the event on 2026-12-19, and it goes before the simulation baseline. The rig is one 8x8, up to 12
Flexy, up to 6 Achenbach 18, the SKRAM, up to 3 Tecnare M2122, up to 2 Eighteensound 2-ways and the UMC1820. The
DCX2496 stays out of the wizard, so the tops behind it are tuned as one group per 8x8 output. Its remote control
over RS-232 joins the editor before the event (item 9), set by the owner on 2026-12-02. The items are in working
order and add up to ca. 19 hours 50 minutes.

There is no van trip before the departure on 2026-12-10 (owner, 2026-12-07). Until then the home rig is the
intact Bose 301 Series II pair on the Rotel RA-820AX, driven by the notebook's sound card with a headset mic
(`sdwa5-dsp:tune --rig=laptop`). The 8x8, the UMC1820 and the measurement mic join on the bench from 2026-12-10.

1. The Auto EQ leaves pass and allpass bands alone (Automation, ca. 30 minutes).
2. Measure the 8x8's PEQ, allpass, HPF and LPF shapes on the bench with `sdwa5-dsp:filter-shapes` (Automation,
   ca. 45 minutes).
3. The PEQ fitter's overlapping bands (Automation, ca. 1 hour 20 minutes).
4. The system tuning, steps 1 to 7, on the command line and in the browser (Automation). Steps 1 and 5 run on
   the command line with the laptop and the device rig (`sdwa5-dsp:tune`). Steps 2, 3, 4, 6 and 7, the browser
   wizard with live FFT and the check of the predictor against Sepp's REW data remain (ca. 7 hours 45 minutes).
5. Auto EQ with two mics (Automation, ca. 1 hour).
6. Network access and login, because the editor runs on the event WiFi (Rewrite, ca. 4 hours).
7. (proposal) Output plan. With the patch of MARK Salzburg in sdwa5-3d's `docs/signal-chain.md`, the Achenbach
   needs OUT8, whose panel connection is broken, and OUT6 feeds the DCX, so it cannot be the reference loopback
   while tuning. Repair OUT8 before the event and borrow OUT7 from the video mapping as the reference while
   tuning (ca. 30 minutes plus the repair).
8. A dry run of the whole wizard before the event (Automation, ca. 1 hour). Steps 1 and 5 run first on the home
   laptop rig with planted polarity and delay errors, then the bench on 2026-12-10 checks writes, filters,
   routing and restore on the 8x8 over loopbacks, and the PA follows at the setup of 2026-12-12 if time allows.
9. DCX2496 remote control over RS-232 in the editor (Protocol and Rewrite, ca. 3 hours). Implement and
   bench-test connection, state readback, gain, mute, delay, polarity, crossover, PEQ and preset recall.
   Start from the verified connection and readback described in [the field measurement](docs/measurements.md#field-measurement-2026-11-27-and-28).
   Use the PowerShell diffs and DuinoDCX definitions to verify parameter mappings and restoration.
   Confirm the USB-to-RS-232 adapter for the bridge and obtain Sepp's original scripts, SysEx snapshots
   and write journals if available.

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
  (ca. 3 hours)

## Rewrite

- Network access and login. Today any client that reaches the editor can control the DSP, so on a shared
  festival or crew WiFi everybody on that network can change the PA. Proposal: a configurable list of crew
  networks that work without a login, and a configured login for every other client, which otherwise gets a
  denial. It covers the editor, the API, the event stream and uploads. Verify on the appliance with the Matrix
  DSP, the Deco WiFi and the VIM3, none of which were at hand on 2026-10-15 and 2026-10-16 (ca. 4 Stunden)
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

- (proposal) Page navigation as the editor grows. Today every page is rendered into the one editor document and
  switched with `hidden`, and `editor#tab` records the page with `history.replaceState`, so the browser's back
  button leaves the editor instead of returning to the previous page. Use `pushState` plus a `popstate` handler
  so back and forward step through pages (ca. 15 Minuten). Keep live-control pages in the document, because a
  tab switch then costs no round trip over the crew WiFi and the event stream state stays on the elements. Add
  `symfony/ux-turbo` once page-like parts arrive that need no live device state, such as a preset library,
  measurement reports or one page per device (Several devices); those become routes and Turbo Drive or a lazy
  Turbo Frame loads them without a full reload (ca. 1 Stunde)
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

- JIT on the board with the next deployment. Set `opcache.jit=off` and `opcache.jit_buffer_size=64M` for the
  CLI (`/etc/php/8.4/cli/conf.d/`) as in `.ddev/php/jit.ini`, so that `sdwa5-dsp:measure` and `sdwa5-dsp:autoeq`
  can switch the JIT on for their FFTs. Check that the JIT is available on ARM64 and time a transfer function
  with and without it. For PHP-FPM, whose opcache outlives the request, try `opcache.jit=1235` directly, since
  the Auto EQ page runs its analysis there. `opcache.jit=function` compiles every function of every process at
  load, which made the test suite in ddev about 2.5 times slower and let some tests time out, so it is not an
  option
- Find out whether the Deco's WAN port is fixed. Its ports are marked 1 and 2 only, which suggests auto-sensing,
  where the Deco takes the port that gets a DHCP lease as WAN. Check in the Deco app which port is the internet
  connection, then plug the VIM3 into the other port and see whether path B (`http://10.42.0.1/`) still comes
  up. If the WAN port is fixed, label it on the Deco. If it is not, drop the "WAN port only" warning in
  `docs/vim3.md`, since then the board serves the Deco on either port
- Late start of the board: with the Deco on, keep the VIM3 off (or its Ethernet unplugged) for 10 minutes, then
  switch it on and time how long until `http://10.42.0.1/` answers from the crew wifi. The measured power cuts
  cover a gap of about a minute only, and a DHCP client may wait longer between retries after a long gap.
  Silent, about 15 minutes. Add the result to the power cut table in `docs/vim3.md`. Path A does not depend on
  it, the wifi power cuts of 2026-09-28 are measured
- Vendor editor fallback without the board and the Deco: a cable straight from the laptop to the 8x8, laptop
  profile `nmcli connection add type ethernet con-name 8x8-direct ifname enp0s31f6 ipv4.method manual
  ipv4.addresses 192.168.68.20/22 ipv6.method disabled connection.autoconnect no`. First find out whether
  `192.168.68.10` is set on the 8x8 or is a lease from the Deco (`ping 192.168.68.10` over the direct cable),
  and whether the vendor editor in the win11 VM finds the device through NAT or needs a macvtap adapter on
  `enp0s31f6`. Then document it in `docs/vim3.md` next to the vendor editor session

## Automation

- The rack's output panel has a broken connection on output 8 (found 2026-09-29). Until it is repaired, measure
  with `--reference-output=out6`. Afterwards repeat B1 of `docs/measurements.md` against Out8
- Measure the 8x8's PEQ shapes against the RBJ filters the fitter assumes. Include the allpass types and the
  phase of the HPF and LPF types, because the phase step of the system tuning predicts with them
- The PEQ fitter wastes bands on overlapping corrections. On Tecnare L (2026-09-29) it cut 477 Hz by 9 dB
  with a Q of 1.9 and then spent three bands at 388 to 397 Hz boosting the cut's flank back up, so the dips at
  5 and 8 kHz stayed uncorrected. The coordinate descent moves one parameter of one band at a time and gets
  stuck where a narrower cut would only pay off together with dropping the boosts. Try removing each band and
  refining the rest, drop a band that barely helps, and move frequency and Q together. Needs a test with a
  synthetic curve of one peak and two dips. Do it after the PEQ shapes are measured, since those may change
  the model, and before the system tuning, which needs free bands for the allpass and the system EQ
- Show the phase of the transfer function in the fit plot of the Auto EQ page
- Auto EQ with two mics: record both at once (`arecord -c 2`, one channel per mic) and power-average them, or
  give each mic its own outputs (left and right side). Today every recording reads one mic channel, and
  several positions are averaged one after another
- System tuning in steps, the way a system engineer tunes a PA, in the browser editor and on the command line.
  Steps 1 and 5 exist on the command line, see `sdwa5-dsp:tune` in [docs/automation.md](docs/automation.md).
  Today the auto EQ fits one set of bands to everything that plays and writes it to every chosen output. It
  leaves the output gain alone on purpose and knows no delay, polarity or phase. A tuning session works on speaker
  groups instead. A group is one or more outputs, by default an output link group of the 8x8 or a group of the
  rig import. Cabinets that share an output also share its settings. The session plays one group at a time
  and mutes the other outputs meanwhile, the way the auto EQ bypasses its bands today. Every step backs up the
  device, shows its result against the target curve, writes only after a confirmation and ends with a verify
  measurement.

  In the browser wizard, show the current measurement or analysis and visualize its data as it becomes available.
  For example, during FFT analysis, update a plot of the measured magnitude in dB versus frequency as FFT results
  arrive. For each optimization, show the proposed setting changes and their predicted effect alongside the
  original measurement before confirmation. After applying the settings, show what changed and overlay the
  verification measurement on the same plot where applicable.

  1. Check every output alone at a low level, so that a dead driver, a swapped cable or an inverted polarity
     shows up before anything is aligned.
  2. Start from the output gains of the rig import, or from the current ones.
  3. EQ each group on its own within its passband.
  4. Set the relative level between the groups. Each group's output gain is set so that its level within its
     passband meets the target curve, which also decides how loud the subs play against the tops. The output
     gain comes before the limiter, so the thresholds stay where they are. A tuned output needs its compressor
     switched off at Limit or 1:1.1 from +20 dB rather than at ratio 1:1.0, where the 8x8 applies the gain more
     strongly than set ([docs/measurements.md](docs/measurements.md)).
  5. Align delay and polarity between the groups. The transfer function gives the arrival times, and the delay
     and polarity of the later group are chosen so that the groups add up in their crossover region.
  6. Correct the phase between the groups. A delay shifts the phase evenly over frequency, so where the phase
     curves of two groups differ in shape, it matches them only near one frequency. The phase that still
     differs across the crossover region is matched with allpass bands (PEQ types Allpass1 and Allpass2) on
     one of the groups. Matching crossover filters come first, for example Linkwitz-Riley of the same order on
     both sides, because the HPF and LPF types set a large part of the phase there.
  7. EQ the whole system with every group playing, averaged over the positions.

  Steps 5 and 6 predict their choice from the solo measurements of the groups and then verify it with the
  groups playing together. The group EQ comes before the level, the alignment and the phase on purpose. EQ
  changes the level within its band and the phase near the crossover, so a level, a delay or an allpass set
  before it would have to be set again. Where the system EQ of step 7 lives is still open. On the outputs, the
  seven bands of an output have to hold the group EQ, the allpass bands and the system EQ, which gets tight.
  The input PEQ has to match on every input that feeds the PA, and it also colours every other output those
  inputs feed, for example a recording or a video feed. So the output bands stay the better place, with the
  band split set per group.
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
  stay a PA test (ca. 1 hour 30 minutes)
- (proposal) Update the vulnerable dependencies. The push of 2026-12-07 reported 5 Dependabot alerts on
  `SdWa5/dsp` (1 high, 1 moderate, 3 low), and `composer update --lock` listed 32 advisories in 9 packages. Run
  `composer audit`, update within the constraints, and check the editor and the bridge (ca. 1 hour).
- (proposal) `config/reference.php` changes whenever the cache is built in another environment, for example
  `composer install` in ddev drops its `when@dev` blocks. Generate it in one environment or stop tracking it
  (ca. 15 minutes).
- (proposal) The Auto EQ owns bands 1 to `--bands` whatever their type (`App\AutoEq\AutoEq::record()`). It
  bypasses a High Pass, Low Pass or Allpass band there while the pink noise plays and writes a peak or a flat
  band over it on apply. A high-pass in those bands that protects a tweeter is then off during the recording,
  and an allpass of the system tuning is lost. Let it leave bands of types 3 to 6 alone, neither bypassing,
  counting nor writing them, and name them in its warnings (ca. 30 minutes)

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
