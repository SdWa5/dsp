# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.111.0] - 2026-12-31

### Added

- The speaker graphs show the sub band and the active and passive crossover regions in detail. Both HF horn
  configurations have their own crossover estimate from the solo takes. The comparison with the originals
  transfers the measured room difference between those configurations to the floor measurement.
- The centre comparison shows the isolated ways of both factory tops in a separate hall panel.
- The measurement method explains the pressure and voltage references for sensitivity.
- `sdwa5-dsp:passive-split`: searches the passive crossover frequency and the L-pad of our own top from the takes of
  the hall, against the factory tops and against a flat line

### Changed

- The professional analyzer features, documentation and single-cabinet measurements have first priority.
- TODO: the treble deficit of Tecnare 3 names what leaving out its L-pad would change
- TODO: Tecnare 3 gets tried without its L-pad, with the limiter that needs
- TODO: measure the Flexy with one and two of its three vents closed
- TODO: the silent horn way of the centre top at Krampustek gets its Speakon socket checked first
- TODO: bug in the event procedure, boxes, ways and changes of Krampustek stayed without a take; first item, very high
  priority
- TODO: one routing page for every DSP with the DCX2496 and the cabling between them, high priority

## [1.110.0] - 2026-12-30

### Added

- `docs/speakers/flexy-folded-horn-hybrid-stack.svg`, `docs/speakers/flexy-folded-horn-hybrid-krampustek.svg`,
  `docs/speakers/skram-stack.svg`, `docs/speakers/skram-krampustek.svg`: the subs and the tops of our stack, each group
  alone through the same filters, in the hall and at Krampustek
- `docs/speakers/self-built-top-2x12-krampustek.svg`: our own top as the centre at Krampustek beside one of the factory
- `tests/fixtures/krampustek-2026-12-19/`: the takes behind them, with their curves in 1/24 octaves
- TODO: the sigma of the measurements, from the repeated takes and the coherence, and of the simulations, from the
  tolerances of their inputs (owner, 2026-12-30)

### Changed

- `sdwa5-dsp:speaker-graphs` needs the folder with the curves of Krampustek as its third argument
- `tools/hall/hires.py` names its file by the day of the last take

## [1.109.0] - 2026-12-30

### Added

- `docs/speakers/self-built-top-2x12-horns.svg`, `docs/speakers/self-built-top-2x12-horns-direct.svg`: our own top in
  the hall with and without its printed HF horns: the level in the room, and what the horns change in the direct sound
- `tools/hall/param_checks.py`: the check `hf-horns` writes the curves behind them
- TODO: the editor as an installable app (proposal)
- TODO: the editor on the VPS of sdwa5.org, first as a demo, then with the analyzer on the microphone of the
  visitor (proposal)
- TODO: how many SKRAM play 30 Hz and 20 Hz as loud as 100 to 120 Hz (owner, 2026-12-29)
- TODO: measure the single cabinets again at a higher SPL (owner, 2026-12-28)
- TODO: a choice of themes for the editor, with the look and the faders of sdwa5.org (proposal)

### Changed

- TODO: the notch of Tecnare 3 at 8 kHz lies where both branches of its crossover meet by the design
- TODO: the faders for that look are in SdWa5Theme

## [1.108.0] - 2026-12-27

### Added

- `docs/speakers/skram-vents.svg`: the SKRAM in the hall with all four vents open and with two of them closed
- TODO: a picture of the editor on its pages (proposal)
- TODO: closing the gap to `sdwa5-3d` and to the simulation of the speakers (owner, 2026-12-26)

### Changed

- `sdwa5-dsp:speaker-graphs` needs the parameter checks beside the takes

## [1.107.0] - 2026-12-26

### Added

- `docs/measurements.html`: two graphs of the field measurement: each part and the whole system at the centre mic, and
  what the 6.5 ms on the tops change at three mic positions (`src/Docs/FieldCurves.php` holds the points)
- `tests/Tuning/RewValidationTest.php`: the drawn curves come from the takes, and the parts of the final state add up to
  the whole

### Changed

- `TODO.md`: second failed CI run of `PaChimesTest`

## [1.106.0] - 2026-12-26

### Added

- `docs/speakers/`: three graphs for the page of the SKRAM in SdWa5/3d, each for a dark and a light ground: a single
  cabinet at 1 m, one cabinet in the hall and its filters in our system (`src/Docs/SpeakerGraphs.php`)
- `docs/krampustek-rig.html`: the DJ place in the plan of the room, behind the right end of the railing, as reading ⑪

## [1.105.0] - 2026-12-26

### Added

- `docs/speakers/`: six graphs for the build plan pages in SdWa5/3d, each for a dark and a light ground: the Flexy and
  the Achenbach 18 at 1 m, the Flexy and the self-built 2×12″ top alone in the hall, and the filters both have in our
  system
- `sdwa5-dsp:speaker-graphs`: draws them (`src/Docs/SpeakerGraphs.php`); `tools/render-docs.sh` runs it

### Changed

- `TODO.md`: the build plan pages show their measurements

## [1.104.0] - 2026-12-26

### Added

- `docs/measurements.html`: nine graphs, drawn from the tables below them (`src/Docs/MeasurementCharts.php`): output
  gain, output ceiling, mirror image of a compressor (two), limiter onset, the three subs, the ways of the top, gain
  rider and fan noise
- `TODO.md`: a small microphone array as a direction finder, as a proposal

### Fixed

- `docs/charts.js`: on a phone the axis titles of a chart no longer lie on its numbers
- `docs/docs.css`: Event runbook and Measurements have no gap below their introduction
- `docs/measurements.md`: RMS drop of 4.2 dB at 3 dB of gain reduction

## [1.103.0] - 2026-12-26

### Added

- `docs/method.md`, `docs/method.html`: page Scientific method, from the question to the setting, with the rules for
  every take, the limits a result has to pass, the tests of the method, an example and what is still open; linked
  from the menu, the overview and the runbook
- `docs/krampustek-sessions.html`: table and graph of the level lost at the crossover over a change of the tops'
  delay, with every repeat and the hall as the control
- `tools/hall/sub_top_gated.py`: `loss_curves()` and `best_delays()`, the parts of the delay check, for other delays
- `tools/event/krampustek_page.py`: charts over a delay in ms, with upright marks

### Changed

- `docs/event-runbook.md`, `docs/overview.html`: at Krampustek only the check of the tops' delay came too late, the one
  of the subs ran in time
- `TODO.md`: the item on `AGENTS.md` names the page that holds the rules for takes now

## [1.102.0] - 2026-12-26

### Added

- `tools/hall/sub_top_gated.py`: takes the names of the subs and tops sets and checks the tops delay they were recorded
  with: keep or change it, the result of every repeat, and the change to expect in a stack take; self-check
  `tools/hall/test-sub-top-gated.py`
- `docs/event-runbook.md`: section Delay check, on the take sets before the wizard

### Changed

- `docs/event-runbook.md`, `docs/overview.html`: the delays of subs and tops are checked at every event; they were
  skipped "with the stack as in the hall", and both texts name that stack now
- `docs/event-runbook.md`: Mic matching is a section of its own
- `docs/krampustek-sessions.html`: the tops delay to try next comes from the takes, 1.30 to 1.45 ms earlier instead of
  1 ms
- `TODO.md`: the item on the tops delay holds the computed delay and what a take has to confirm

## [1.101.0] - 2026-12-26

### Changed

- `docs/docs.css`: the pages take their colours from the frame of sdwa5.org, light and dark. Without it the dark ones are
  the darker colours that sdwa5.org gets
- `docs/krampustek-sessions.html`: the grid of the charts stays quiet beside brighter lines

## [1.100.0] - 2026-12-26

### Added

- `docs/`: every page has a menu beside it, above it in a window below 1440 px, and a way back to all docs, like the
  other pages at sdwa5.org/docs/
- `App\Docs\PageMenu`: the pages in the menu and their groups; `sdwa5-dsp:number-docs` writes it into every page
- `docs/wiring.html`: a red box in front of what is still to check or to set, in the text and in the drawings

### Changed

- `docs/docs.css`: links are red as on the rest of sdwa5.org, and every page keeps to 1400 px
- `docs/`, `README.md`, `TODO.md`: the pages are called pages, they were tabs

### Removed

- `templates/report/_tabs.html.twig`, the tab bar and its copies in the pages drawn by hand

## [1.99.0] - 2026-12-26

### Added

- Krampustek rig: the room from above with its railing, the gap to the left wall, the edge of the stage and the stacks
  of PSL and Innschleife, the ceiling in the front view, the wall ahead and the railing among the mic spots, and
  readings of all of them
- Krampustek sessions: the size of the room
- `tools/event/krampustek_room.py`: walls and ceiling of the room from their echoes in the takes, with a self-check
- `README.md`: link to the pages at docs.sdwa5.org
- `TODO.md`: proposals for a live spectrum during take sets, a plot in the card Venue against reference, and tests that
  never reach a running bridge
- `TODO.md`: proposal to hand analyses to an on-site notebook
- `TODO.md`: proposal to measure the Eighteen Sound 15″ 2-way top
- `TODO.md`: proposal for calculators and a crossover sum in the editor
- `TODO.md`: proposal for `tools/deploy-vim3.sh` to name changed systemd units
- `TODO.md`: bench run of the web wizard, with setup, clock check, expected results and follow-ups
- `TODO.md`: proposal to compact the file
- `TODO.md`: proposal to read the room of any venue from its takes
- `TODO.md`: proposal for `docs/measurements.html` on a phone

### Changed

- `.ddev/config.yaml`: `project_tld: ddev.site`, so the address does not depend on the global ddev configuration
- `docs/docs.css`: the pages of `docs/` have the colours and fonts of sdwa5.org, light and dark, and a green line marks
  the current tab
- `docs/event-runbook.md`: every step names its control in the browser, and the commands stand under "Fallbacks" only
- `tools/home-rig/quiet-takes.sh`: user, home and runtime directory come from the checkout's owner, and `FAN_CTL` is
  required
- `TODO.md`, `docs/`: internal items are kept outside this repository, descriptions shortened
- `TODO.md`: one item tracked internally

### Fixed

- `EventControllerTest`: the show pair test runs against a simulated bridge of its own

## [1.98.0] - 2026-12-25

### Changed

- Docs pages: the body has the class `sdwa5-rig` and a language, and every rule of `docs/docs.css` stands below that
  class, so the pages can stand in the frame of sdwa5.org
- Docs pages: the tab "All docs" leads to the page above, wherever the docs are served
- `docs/docs.css`: the fonts come with the frame of sdwa5.org
- `README.md`: the docs are at sdwa5.org/docs

## [1.97.0] - 2026-12-24

### Added

- `sdwa5-dsp:number-docs`: also writes the title and the description of every docs page for search engines (`PageHead`),
  which do not list the hall and home pages
- Docs pages: tab "All docs" to docs.sdwa5.org

## [1.96.1] - 2026-12-23

### Fixed

- `tools/deploy-vim3.sh`: deploys without the 8x8 or the DCX2496 connected; a device the board does not see is named in
  a `NOTE` and its check before and after the deploy is skipped
- `tools/deploy-vim3.sh`: a device that cannot be read after the deploy is reported as such

## [1.96.0] - 2026-12-23

### Added

- `tools/deploy-vim3.sh`: `BOARD_PORT` and `BOARD_HOST_KEY_ALIAS` for a deploy through a tunnel, such as over the
  USB-C cable (`docs/vim3.md#update`)

### Changed

- `tools/deploy-vim3.sh`: the login check opens `https://localhost/login` on the board, whatever address `BOARD` names

## [1.95.0] - 2026-12-22

### Added

- Event page: card "Show pair", which saves both processors under the name of the event, offers the files for download
  and names the slot the 8x8 boots
- `POST /api/event/pair` and `GET /api/presets/file/<name>`
- `App\Event\ShowPair`

### Changed

- `docs/event-runbook.md`: section "Save the show pair"; `dump` and `dcx state --save` moved to "Fallbacks"

## [1.94.0] - 2026-12-22

### Added

- Event page: card "Arrivals", which holds the arrivals of a take set against the taped distances and names a mic at
  another spot or swapped cables
- `POST /api/event/arrivals` and `App\Event\Arrivals`

### Changed

- `docs/event-runbook.md`: the arrivals are compared after the first set of the tops, before the tuning

## [1.93.0] - 2026-12-22

### Added

- Event page: card "Venue against reference" with the band levels of a set beside those of the hall or of an earlier
  set, spot by spot, and the reference as a target curve for the Tuning page
- `GET /api/event/venue`, `POST /api/event/venue` and `POST /api/event/venue/target`
- `App\Event\BandLevels` and `App\Event\VenueComparison`, the rules of `tools/event/band_levels.py` in PHP

### Changed

- `docs/event-runbook.md`: comparison and target through the card, `band_levels.py` moved to "Fallbacks"

## [1.92.0] - 2026-12-22

### Added

- Tuning page: "Level" moves the ticked groups together by 0.5 or 1 dB, and "End session, keep the changes"
- `sdwa5-dsp:tune keep`: ends a session, the device keeps its settings
- `POST /api/tuning/set` and `POST /api/tuning/keep`

### Changed

- `docs/event-runbook.md`: sub level and the end of the session on the Tuning page, `tune set` moved to "Fallbacks"

## [1.91.0] - 2026-12-22

### Added

- Tuning page: calibration file per mic, further DSPs, length of a take, targets of the open event, runs and region for
  steps 5 and 6, expected side per output for step 1, and "Event setup", which fills the form for an event
- `GET /api/tuning`: `event`, `calibrations` and `targets`; `POST /api/tuning/start` takes `dsps` as written for `--dsp`

### Changed

- `docs/event-runbook.md`: the wizard starts on the Tuning page, `tune start` moved to "Fallbacks"

### Fixed

- Tuning page: outputs of a further DSP show their DSP, such as "DSP2 Out1", and groups can name them
- Tuning page: wide tables scroll inside their card on a phone

## [1.90.0] - 2026-12-22

### Added

- Event page, card Mics: the tap check of the mic inputs, the matching set and the calibration files made from it;
  routes `GET /api/event/mics`, `POST /api/event/mics/check` and `POST /api/event/mics/match`
- `App\Measurement\MicCheck` and `App\Measurement\MicMatchSet`, which compares the curves of several matching takes
- `TODO.md`: proposal to record the takes of a set back to back

### Changed

- `sdwa5-dsp:mic-match` writes its files read only and refuses to overwrite one
- `docs/event-runbook.md`: mic check and mic matching on the Event page, the console commands under "Fallbacks"

## [1.89.0] - 2026-12-22

### Added

- Event page, card Take sets: three takes under one name with a verdict whether they agree, the sets of the event and a
  flag for bad ones; routes `GET` and `POST /api/event/takes` and `POST /api/event/takes/flag`
- `sdwa5-dsp:measure --repeats` and `--reason` take and compare a set
- `App\Measurement\MeasureSet` and `App\Measurement\Agreement`; every take of a set stores its context
- `docs/event-runbook.md`: section "Take sets"

### Changed

- Context of a take: the CPU temperature also comes from thermal zone 0, as on the VIM3

## [1.88.0] - 2026-12-22

### Added

- `App\Measurement\Measurer` and `App\Measurement\MeasurePlan`, the take of `sdwa5-dsp:measure` without its console
- JSON of a take: `state`, the settings of the 8x8 before it
- `tools/deploy-vim3.sh` installs PHP-FPM's pool file and JIT ini when they differ, and refuses while a take of the
  browser runs

### Changed

- `sdwa5-dsp:measure --reference` records its input also when `--channels` lacks it
- PHP-FPM on the board: `memory_limit` 256M

### Fixed

- `sdwa5-dsp:measure` reads the 8x8 only once it holds the measurement lock
- The analysis of a long take with several mics ran out of memory; it now holds two channels at most

## [1.87.0] - 2026-12-22

### Added

- Event page, card "Pre-event check": both devices against the show base, takes, services, loaded slot and clock, read
  only and logged
- `sdwa5-dsp:pre-event <8x8 preset> <dcx preset>` and `POST /api/event/check`
- `App\Event\PreEventCheck`, `App\Dcx\DcxPort`

### Changed

- The check of the 8x8 ignores the test tone, and a running take is no longer called a cut-off one
- Event runbook: the pre-event check runs on the Event page, the console moved to the fallbacks

### Removed

- `tools/event/pre-event-check.sh`, replaced by the command

## [1.86.0] - 2026-12-22

### Added

- Event page, card "Show base": compare a preset file or backup with the 8x8 and the DCX2496, write it and read it back
- `sdwa5-dsp:apply <file>`: write a dump to the 8x8, with a backup and an undo command
- `/api/presets`, `/preview` and `/apply`
- `App\Preset\MatrixPreset`

### Changed

- Event runbook: the show base is restored on the Event page, the former ways are fallbacks

## [1.85.0] - 2026-12-22

### Added

- Event page: open or create an event, add rows to its log and store the mic distances with the air temperature
- `/api/event`, `/open`, `/log` and `/spots`
- A DCX2496 write from the editor logs itself in the open event
- `App\AppVersion`, `App\Event\EventStore`

## [1.84.0] - 2026-12-22

### Added

- DCX2496 page: card Write loads a preset or a backup or sets single values after a preview, and saves the state as a
  preset; `GET /api/dcx/files`, `POST /api/dcx/preview`, `/write` and `/save`
- `docs/vim3.md`: analysis times of a 20 s take on the board

### Changed

- `sdwa5-dsp:dcx`: the question before a write names the ca. 5 s mute; a `set` that changes nothing writes nothing, and
  a second backup in the same second keeps the first
- Event runbook: the DCX2496 is restored in the browser, and nothing is written to it during the show

## [1.83.5] - 2026-12-22

### Changed

- Routing diagrams: the collapsed views keep their link labels off the frame borders by free space around each label;
  the boxes stand as close as in the full views again. `unpadded` in a rig model names the views without it, which are
  the overviews of MARK Salzburg and the home rig.

## [1.83.4] - 2026-12-22

### Fixed

- Routing diagrams: no link label lies on a frame border in the collapsed views; their boxes stand wider apart.

## [1.83.3] - 2026-12-22

### Changed

- Routing diagrams: a collapsed frame spans the columns of its devices; its arrows leave and enter at their columns.
- README lists the tabs of the docs pages by group.

### Removed

- TODO: inline effort estimates (public repo)

## [1.83.2] - 2026-12-22

### Added

- Home sessions start with a table of every test and its result, including the case that failed.

### Changed

- Home sessions stand in chapters: Results, Rig checks, Alignment, Speakers and mics compared, and Take context. A
  section without takes is left out.
- Measurements starts with what the results mean for presets, then follows seven chapters from the bench to the home
  sessions, with the setup at the end.
- The notes on how the pages are generated moved from Measurements to the README files, and the mic zone to Home rig.

## [1.83.1] - 2026-12-22

### Added

- Hall rig and Krampustek rig: a key of which mic stood on which spot, linked from both session pages.
- Krampustek rig: a table of the mic spots as planned and as they stood.

### Changed

- Wiring follows the signal from the chain to the board and leaves filters, delays, gains and limiters to Settings.
- Hall rig and Krampustek rig read as records in the past tense: as built, with the mic spots fitted from the arrivals
  and what was not taped or not recorded.
- Home rig starts with the mic position and the drawings; the values table is folded.
- Routing shows Krampustek first and as built: the muted centre top, the swapped sources of the tops, the three mics,
  the Xone:92 and Sepp's EP4000 on its booth out. The earlier rigs stand at the end with their diagrams closed.
- Krampustek sessions show the results first: final settings, band balance, sub groups, tops and centre top, then the
  next steps, the applied filters and the takes. "Next steps" joins the suggested corrections and the open points.
- Krampustek sessions: the mic spots have colours of their own, so blue, orange and green mean SKRAM, Flexy and tops
  only, and every spot names its mic, such as "P1 (M1), 5 m on the axis".
- Krampustek sessions: the rule for faint lines stands once at the top, a legend names the reason where a line is faint,
  and the frequency axes are labelled at 20, 50, 100, 200, 500 Hz and so on.
- Krampustek sessions: tables of five columns or more show each row as a card on a phone, where they were cut off.
- Overview links the next steps after Krampustek.

## [1.83.0] - 2026-12-22

### Added

- Hall sessions: a table of every take set with what it played, where the mics stood and which filters were active, and
  the sets named in words beside their file names.
- Hall sessions: "How to read the charts" once at the top instead of in every caption, and a legend key for faint lines
  in every chart that has them.

### Changed

- Hall sessions stand in four chapters: Results, Single boxes, Take sets and Checks. The closed line of a result shows
  the result itself, and an open section no longer repeats its closed line.
- Hall sessions name the mics by their spot, such as "P3 (M2)" on the stands and "F2 (M2)" on the floor.
- Hall sessions: "Notebook fans" lists only takes with fan speeds and counts the others.

## [1.82.1] - 2026-12-22

### Changed

- Overview is the start page: the current state and a table of which page answers which question stand above the
  tuning steps, and its chart links name the section of Hall sessions without a number.

## [1.82.0] - 2026-12-22

### Added

- Settings page: "Settings at a glance" with one row per speaker group (gain, polarity, delay, filters, EQ, limiter and
  output), and `sdwa5-dsp:stack-report --changes=<pair>` with what a second preset pair sets differently, for
  Krampustek on the committed page.
- Settings page: the limiters of the 8x8 and the DCX2496, per group and per stage.

### Changed

- The Stack page is called "Settings". Its settings come first, the charts and the parameter certainty follow, and the
  tables per stage fold at the end.
- Settings and Overview: the filter chart has one colour per speaker group, the same as on Krampustek sessions, and
  ends at −30 dB; the right top is drawn only where it differs from the left.
- `files/presets/README.md`: `2026-12-18-hall-tuned` is named as the start for the next event.

### Fixed

- Settings: on a phone the values of the tables use the full width instead of a narrow column.

## [1.81.0] - 2026-12-22

### Added

- Tab "Runbook": `sdwa5-dsp:render-docs` also writes `docs/event-runbook.html`.
- Event runbook: Mic placement, with the rules for the axis, take 0 and P1 to P3 that stood on the rig pages; the
  editor's addresses, channel names and the DCX links from the Wiring page; the reference top for a comparison with the
  hall; the workarounds after a rollback to 1.51.0 or 1.50.0.
- `DocsLinksTest`: every link between the docs pages points at a file and an id, and the anchors in use stay.
- Krampustek sessions: a band of mean ± s over the takes on every measured level chart, s in the hover text.
- `tools/event/band_levels.py`: `set_levels` also returns each take's level, `deviation` their standard deviation.
- `tools/event/test-krampustek-page.py`: self-check of the Krampustek page's played range between the crossover
  corners and its text.

### Changed

- The docs tabs are grouped by place: Start, Before an event, Krampustek, Hall, Home and bench. The tab "Stack" is
  called "Settings".
- Event runbook: written for any event, with placeholders for its name, date and version. IN3 and IN4 are muted and
  unmuted in the editor, and the fallback for a failed three-mic run records with `measure` instead of `take-ways.sh`.
- Krampustek sessions: the rehearsal timing of 2026-12-18 stands under Takes and method instead of in the runbook.
- Krampustek sessions: a group delay chart of the applied filters replaces their phase with the delays kept over the
  full range; that phase stays from 20 to 500 Hz.
- Krampustek sessions: a group plays between the corners of its high-pass and low-pass, so an EQ cut shows as a dip
  and no longer draws a line faint: SKRAM up to 185 Hz, Flexy 35–185 Hz, the tops' low way 184–2510 Hz and their
  high way from 2510 Hz, instead of up to 144 Hz, 30–118 Hz, 198–2670 Hz and from 2594 Hz.

## [1.80.0] - 2026-12-22

### Added

- `sdwa5-dsp:number-docs` writes a number into every section, panel and figure of the docs pages ("2", "2.1",
  "2.1.3", "Fig. 4"), so a text can refer to it; `--check` and a test name the pages with stale numbers.
- `tools/render-docs.sh` writes every generated docs page again, then the numbers.
- Krampustek sessions: the phase of the applied filters with the delays kept, over the full range and zoomed to 20 to
  500 Hz.
- Krampustek sessions: charts draw a speaker group faint where its filters roll it off, more than 6 dB below its
  maximum, and the phase between two groups only where both lie within 24 dB of their maxima; Applied filters
  names the range of each group.
- Krampustek sessions: measured phase across both crossovers, the tops against the subs and the tops' high way
  against their low way from the hall's way takes.

### Changed

- Tabs "Krampustek rig" (was "Event mics") and "Krampustek sessions" (was "Event session"), so each names its event;
  `docs/event-mics.html` is now `docs/krampustek-rig.html`, `docs/krampustek-session.html` is now
  `docs/krampustek-sessions.html`.
- `docs/wiring.html`: the routing drawing shows the centre path, DCX Out5 and Out6 from the input sum through
  the GISEN M60D to Tecnare 3, muted.
- Hall sessions, Home sessions and Overview: the section numbers come from `sdwa5-dsp:number-docs` instead of the
  templates; the Parameter checks panels lose their own numbers.
- `composer.lock`: content hash refreshed with the version.

## [1.79.0] - 2026-12-22

### Added

- `docs/krampustek-session.html`, written by `tools/event/krampustek_page.py`: the Krampustek session of
  2026-12-19 with the band levels against the hall by spot, the applied filters and measured phase of every
  speaker group, the final settings against the hall preset with their reasons, and what was suggested but not
  applied, and the amplifier gains against the hall's per dB of drive; an Event session tab on every docs page
  and in the report tab template.
- `tools/event/band_levels.py` with its self-check `test-band-levels.py`: band levels of a take set per mic, power
  mean over the takes, relative to a reference range or in dBFS, beside a second set paired by spot; the CI job
  `python-tools` runs the self-check. The README and `tools/event/README.md` list the event scripts.
- Preset pair `2026-12-19-krampustek`: the state the event ended with, also in the 8x8 user slot U03.
- `docs/event-mics.html`: the mic spots for Krampustek relative to the stack, as at the hall stack, with the
  readings to tape on site; a tab on every docs page and in the report tab template; linked from the runbook.
- `tools/hall/arrivals.py` with its self-check `test-arrivals.py`: the arrival of every hall set per mic against
  the drawn box and mic positions, with c, one latency per day and the stand spots fitted, residuals above
  0.1 ms and linked sets flagged, and the best-fitting box spot named.
- `tools/hall/plot_sets.py` with its self-check `test-plot-sets.py`: hall sets against each other as a PNG, one
  panel per mic and row, calibrated, with the Resolution check's variable smoothing; differences of two sets
  (`a~b`) and the direct sound alone (`@gate<ms>`).
- `docs/library/low-end-2026-12-18-20-30hz.md`: the tracks with 20 to 30 Hz content.
- `take-ways.sh` tests for repeats with a weak lag peak.
- `tools/hall/wizard_view.php` replays hall WAVs through the PHP wizard transfer and exports per-mic curves.
- `tools/library/low_end.py` with its self-check `test-low-end.py`: per track of a DJ library the 16–80 Hz
  third-octave levels of the whole track and its loudest 10 s block, L20 − L50 classes and `top_hz`.
- `docs/library/low-end-2026-12-18.md`: the run on the owner's library, with the per-track CSV and histogram.
- `tools/library/quality.py` with its self-check `test-quality.py`: per track of a DJ library the integrated
  loudness, loudness range, true peak, sample peak, clip runs and PLR from one ffmpeg read, and the flags
  `lossy`, `clipped`, `hot`, `crushed`, `quiet` and `loud`.
- `docs/library/quality-2026-12-18.md`: the quality run on the owner's library, with the per-track CSV.

### Changed

- Stack page: titled "Stack" like its tab, with the preset pair named below the heading.
- `docs/event-mics.html`: the stack as built, with both Flexy blocks turned 90°, the tops toed in and both SKRAM
  mouth down, in a top and a front view; P2 right of the axis at ca. 130 high, P3 at ca. 900, take 0 skipped,
  Tecnare 3 in the centre (reading ⑧).
- `docs/wiring.html`: Tecnare 3 in the centre through the GISEN M60D on DCX Out5 and Out6, fed from the DCX
  input sum, muted; the DCX sources swapped at the event; the stored show state; the gain knobs of every amplifier
  fully up at Krampustek, the MM14K DIP switches read on #1 and #4.
- Event runbook: the session page and the preset pair of the event; M1 to M3 go to P1 to P3; the amplifiers'
  gain knobs stand fully up.
- TODO.md: Tecnare 3's louder low way set against every amplifier's knobs fully up; `composer validate` finds the
  lock file out of date after version bumps (proposal).
- `files/presets/README.md`: `2026-12-19-krampustek` is the current state.
- `docs/measurements.md`: the Event session page; measurements.html and routing.html rendered again.
- TODO.md: the tops delay, the Tecnare treble and Tecnare 3 from the Krampustek takes, corrected by the
  re-analysis of 2026-12-22, and the arrival cross-check with the stack as built; proposals: a listening test of
  the room EQ gate, a band-level reference at another drive, the runbook's three-mic fallback, `alignment.py`
  beyond the hall, 8x8 presets from the console, NaN in `group_response.py`, the board clock off-site,
  `take-ways.sh` at a venue, a session page for any event, the hall self-checks in CI, the analyzer's walking
  window, the ddev URL on another TLD and a PipeWire profile a take leaves off; the 35.1 Hz preset item is done.
- `take-ways.sh` names every take that played a box output beyond the ones asked for (`NOTE: … (linked)`).
- TODO.md: room sensors, calibrator and distance meter recorded with every take (proposal).
- TODO.md: the arrival cross-check gets the Krampustek venue layout.
- TODO.md: `sync-takes.sh` leaves files on the board (proposal).
- The hall's air reading (8.6 °C, 52 % RH) against the arrival fit in TODO.md; Event mics reading ⑦ and the
  runbook's packing list take the thermo-hygrometer.
- TODO.md: the Tecnare crossover measured as a sum in the stack and kept; the take agreement check rejects sets for narrow
  coherence notches.
- Hall rig page: M1 and M2 are the Behringer ECM8000, M3 off the axis is Sepp's Superlux ECM999.
- Event runbook: M3 is Sepp's ECM999 and a tape measure is packed; the mics go to the Event mics spots.
- TODO.md: the arrival cross-check item keeps only what stays open; sub arrivals from the phase (proposal).
- TODO.md: Tecnare 3's treble deficit split into its mid and HF band, and the printed horns measured alone
  (proposal); cross-check every hall take's distances against its arrival times (proposal).
- Hall rig drawings: Tecnare 3 on the floor left of the stack for the horn test, touching SKRAM 1 (reading ⑦);
  Flexy 10 on the left as the owner cabled it; the stack's height dimensions on the right.
- TODO.md: the quality-filter item is done; the next-sync item carries the flag counts.
- `tools/library/low_end.py`: argument parsing, the process pool and the CSV writer are shared with
  `quality.py`; `probe` also returns the channel count.
- Event runbook: presets and calibration come from the repository, no stick.
- TODO.md: act on the library reviews at the next library sync (proposal).
- TODO.md and the event runbook record the PHP wizard's deep-bass bias and the room EQ's 40 Hz fit floor.
- `take-ways.sh` leaves a repeat out of a set's agreement on an input whose lag peak lies more than 6 dB below
  the best repeat's (`LAG_OUTLIER_DB`), names it, and needs two repeats to remain.
- Event runbook: repeat a single-mic "dead" or flipped sub reading of `check` once.
- TODO.md: the measured rate of missed lags on sub takes; more configurability (proposal).

### Fixed

- Event runbook: mic matching keeps Out7 playing as the reference (`--reference-output=out7`), since `measure`
  defaults to out8.
- `tools/hall/arrivals.py` reads the DCX states a way run of `take-ways.sh` saves (`dcx-<set>.json`,
  `dcx-<set>-full.json`), so a linked way set with the other box muted is fitted as one box.

## [1.78.0] - 2026-12-18

### Added

- Hall sessions: section "Parameter checks" (`ParamChecksSection`, `HallParamChecks`): per parameter of the show
  base one chart per mic with the measured variants, the show value first, the computed sweep behind, a figures
  table and the owner's decision; read from `param-checks-*.json` beside the takes.
- Stack tab: table "Parameter certainty" from `<dump>.review.json` beside the dump (`StackReview`), with the review
  `files/presets/2026-12-18-hall-tuned.review.json`.
- Hall section panels may carry a table.
- `HallHires::smooth()`: the variable fractional-octave smoothing for any 1/24-octave curve.
- `tools/hall/param_checks.py`: computed sweeps of the tops cut, the Flexy high-pass, the sub/top split, SKRAM/Flexy
  separation and the SKRAM vent tuning beside the measured variant sets; curves at 1/24 octave.
- `tools/hall/test-param-checks.py` self-check and the fixture `param-checks-2026-12-18.json`.

### Changed

- `StackPartsSection::mics()` is static and public.
- TODO.md: the Flexy high-pass and the sub/top split leave the inherited-parameters item, now measured.
- `alignment.sub_top_views()` takes the subs and tops set names, defaults unchanged.
- TODO.md: SKRAM/Flexy separation computed (overlap item); DJ library quality filter and level correction (proposals).
- TODO.md: Flexy depression at 141–178 Hz measured in the near field (proposal).

## [1.77.0] - 2026-12-18

### Added

- Hall WAV analysis with 1/24-octave transfers, a third-octave comparison fixture, and a synthetic self-check.
- Hall sessions and Overview: variable fractional-octave lines with third-octave dots for measured transfers.
- Hall sessions: Resolution check table with the residual, peak band, and fit offset per set and mic.

### Fixed

- Box against box: show the F2 curves using the WAV reference transfer even when the original lag search fails.

## [1.76.0] - 2026-12-18

### Added

- Overview tab (`docs/overview.html`, `HallOverview`): the event wizard in runbook order, per step what it does,
  when it is skipped, and the one hall chart of its result, linked to its full section; written by
  `sdwa5-dsp:session-report` with the new `--show-base=<preset pair>` beside the hall page.
- Hall sessions: section "Groups alone and the stack, measured" (`StackPartsSection`): per mic SKRAM, Flexy and the
  tops alone and the stack together, and the stack before and after the wizard, calibrated per take.
- Hall sessions fold every section into a closed `<details>` with number, title and one-line description, with
  Open all / Close all; a `#` link opens its section.
- Stack tab for `docs/stack.html`.
- `StackCharts`: the stack view's charts, shared by `sdwa5-dsp:stack-report` and the overview.
- `HallTakes::calibration()`.

### Changed

- Hall sessions: a set of repeats describes what it played (repeats, length, signal, outputs, trim).
- Delays: the sub pair and sub/top loss panels carry ids.
- TODO.md: show base parameters inherited or set without a measured comparison (proposal).
- TODO.md: the stand mics named F1–F3 in Hall sessions, `ddev exec` restarting the bridge from a worktree, and
  `PaChimesTest` failing when the rider moves input 1 (proposals).

## [1.75.1] - 2026-12-18

### Fixed

- Stack view: every path table shares one column grid, and 8x8 frequencies read to 0.1 Hz and Q to 0.01 instead of
  the raw float.

### Changed

- TODO.md: gated sub/top delays per mic, not only their mean.
- `docs/event-runbook.md`: `check`, `system` and `verify system` as read in the hall rehearsal, the `apply` and
  `verify` forms, and the rehearsal's timings.
- TODO.md: `tune check` refuses without printing its tables (proposal); the rehearsal's `system` and
  `verify system` added to the wizard gaps of tops behind the DCX2496.

## [1.75.0] - 2026-12-18

### Added

- `sdwa5-dsp:stack-report` plots every labelled speaker path from the saved 8x8 and DCX2496 states, with shared
  magnitude and phase charts, a settings table, and a list of mutes and model warnings.

## [1.74.0] - 2026-12-18

### Added

- `docs/measurements.md`: the Tecnare delay comparison at three mic positions, the share of the band
  that lost level and the final DCX2496 readback of 2026-11-28.
- The optional DCX dump test checks the final frame pair, routing, mutes, polarity, EQ switches and delays.
- Hall sessions: section Delays from `delays-*.json` beside the takes (`HallDelays`, `DelaysSection`): the 8x8 delays
  and polarities before and after as a table, the sub arrivals per mic before and after, the sub pair's sum loss over
  the SKRAM delay with the candidates I, N and H, their measured levels, the subs' and tops' envelopes before and after
  the tops delay, the sub/top sum loss over the tops delay (20 ms gate, 30 ms gate, full response) and the stack
  levels before and after; each chart with its legend and reading.
- `tools/hall/delays.py` writes that JSON from the takes of 2026-12-18
  (`tests/fixtures/hall-2026-12-16/delays-2026-12-18.json`).
- `tools/hall/alignment.py` and the delay scripts `pair_align.py`, `pair_candidates.py`, `pair_verify.py`,
  `group_response.py`, `sub_top.py`, `sub_top_gated.py`, `sub_top_bands.py`, `sub_top_robust.py`, `stack_verify.py`.
- `SessionCharts::linearPlot()` for charts over time or delay; the sessions template draws an optional section table
  and a legend and reading per panel.
- Hall fixtures: the take sets of 2026-12-17/18 (`*-floor`, `*-again`, `match`, `*-wiz`, `subs-*`, `stack-*`,
  `tops-*`) and the take log up to 10:52; `subs` in the README's fixture pattern.
- `tools/deploy-vim3.sh`: builds `main` with its vendor folders on the laptop and deploys it to the board, with a
  busy guard, a backup in `/var/backups` and the 8x8, the DCX2496 and the login page checked afterwards.
- `files/presets/2026-12-18-hall-tuned.bin` and `.dcx.json`: the show base for the event, stored after the hall
  wizard.

### Changed

- `docs/event-runbook.md`: the venue starts from the preset pair `2026-12-18-hall-tuned` and skips the group EQ
  and the alignment while the stack is built as in the hall; the sub gain is set by hand on both subs; the
  placeholders are filled in for 1.73.1.
- TODO.md: wizard `eq` boost at an LPF corner (proposal).
- TODO.md: hall findings added to the item on wizard transfers and align loss; three wizard gaps for tops behind
  the DCX2496; SKRAM and Flexy overlap or crossover; a stack view of all filters; the deploy tool's `files/`
  overwrite (proposals).

### Fixed

- `tools/deploy-vim3.sh` stops when `assets/vendor` is missing or the archive cannot be written.

## [1.73.1] - 2026-12-18

### Fixed

- An analyzer worker that a take starts under "Follow measurements" no longer holds the tuning session lock and the
  measurement lock after the step: `FileLock`, the DCX port lock and the DCX and 8x8 device handles open
  close-on-exec, so no started process inherits them.

## [1.73.0] - 2026-12-18

### Added

- `Equalise::passband()` and `Equalise::clip()`: the passband of a group between its outputs' own HPF and LPF
  (highest HPF, lowest LPF, an unfiltered side open), and a coherent range clipped to it, refused under an octave.
- `Level::ranges()`: two groups compare over the overlap of their clipped ranges when it spans an octave, else each
  over its own.
- `tools/hall/sum_check.py`: whether the group takes add up to the whole-stack take, per third-octave band and mic.
- `files/calibration/match-r1-in2.txt` and `-in3.txt`: M2 and M3 brought onto M1 from take 0 of the hall (2026-12-18).

### Changed

- `docs/hall-rig.html`: the stack on S with take 0 and the stands P1 to P3 to scale in the hall; P1 and P2 at 500,
  P3 at 1000 (the owner's choice over the main listening and the farthest distance), and the steps to place the
  stands from the tape marks, linked from the intro; M3 on P2 and M2 on P3, as placed.
- Wizard step 3 (`eq`) fits inside the coherent range clipped to the group's passband, so no band lands above an
  LPF or below an HPF of its outputs.
- Wizard step 4 (`level`) measures each group inside its clipped range, both over the shared band for two groups
  that overlap by an octave; `from`/`to` and the summary give the range used.
- `PeqFitter` rounds the range edges inward, so a band centre never lies outside the fit range.

## [1.72.0] - 2026-12-18

### Added

- Countdown before takes (`App\Countdown`): lead time, chime pattern (the hall's 15, 8, 4, 2, 1 s), loud and quiet
  level, chimes on the PA through the 8x8's sine test tone, on the board's own output or none, optional speech with
  `espeak-ng` or `spd-say`, end chimes, stored in `var/countdown/settings.json`. The PA chimes run as a measurement and
  leave the 8x8 as they found it; nothing plays during a recording. PA trim −30 dB and 1 kHz are first guesses.
- The countdown runs before `tune take`, `tune run`, the wizard's measuring steps (CLI and Tuning page), `measure`,
  the Auto EQ page's recordings and `tools/hall/take-ways.sh` (once before its first take). Console options
  `--lead`, `--chime`, `--chime-outputs`, `--chime-trim`, `--[no-]speech`, `--[no-]end-chime`, `--[no-]overlay`
  override the settings; `--lead=0` plays nothing and shows nothing.
- `sdwa5-dsp:countdown start|end|test|show|set`, `GET`/`POST /api/countdown`, `POST /api/countdown/test`.
- Countdown overlay on every editor page: big seconds left, the phase in its colour (leave the room, quiet,
  measuring with the recording seconds left, done, cancelled), the take's name and a Cancel button; normal or
  whole-screen size, phone vibration on the last 5 s. It reads `countdown` of `GET /api/measuring`
  (`CountdownState`), so it needs no poller of its own.
- `POST /api/countdown/cancel`: stops the countdown before the take plays, or the running take, through the
  measurement's `Interrupt` (`Interrupt::watch()`), with the 8x8 put back.
- Countdown card on the Tuning and Auto EQ pages for every setting, with a Test button.

### Removed

- TODO item "Start cue and countdown for takes".

## [1.71.0] - 2026-12-18

### Added

- `App\Measurement\Fftw`: FFTW 3 (`libfftw3-double3`) through FFI as the fast path of `Fft`, for the analyzer
  frames, the delay search and the transfer function in the CLI. `Fft` falls back to its PHP FFT where FFI,
  `ffi.enable` (PHP-FPM with Debian's `preload`) or the library is missing, or with `SDWA5_DSP_FFTW=0`.
  `Fft::usesFftw()`; `new Fft($size, false)` keeps to PHP.
- `tests/Measurement/FftTest.php`: the PHP FFT against a direct DFT, FFTW against the PHP FFT at 2 to 65536 points,
  the switch and the length check.
- CI installs `libfftw3-double3` and loads FFI, so the FFTW path is tested.
- `phpstan/FFI.stub`: the bound FFTW functions for PHPStan.
- `tools/bench-compute.php` reports whether the FFTs ran through FFTW.

### Changed

- docs/vim3.md: `libfftw3-double3` in the packages, FFTW in Compute with the notebook's times.
- TODO: the windows walking in frequency and in time state what exists and their efficient form (per-segment
  Welch sums with prefix sums, one FFT per power-of-two window length).

## [1.70.0] - 2026-12-18

### Added

- `SDWA5_DSP_WORKER_CPUS` pins the realtime analyzer's worker with `taskset` to a CPU list, `2-4` on the VIM3 for
  three of its four Cortex-A73 cores (`deploy/vim3/env.local.dist`). Empty, unset or invalid pins nothing.
- `deploy/vim3/php-cli-sdwa5-dsp.ini`: the CLI opcache with the JIT off and its buffer reserved, so the worker,
  `measure`, `autoeq` and `bench` switch the JIT on as in ddev; and the optional `deploy/vim3/php-fpm-sdwa5-dsp-jit.ini`
  for the analyses inside PHP-FPM.
- `tools/bench-compute.php`: times the FFT, analyzer frame, delay search, transfer function and WAV parse offline,
  with and without the JIT, with a checksum of each result.
- docs/vim3.md: Compute, with the times measured on the board and the notebook, the JIT's cost, the load of three
  cores and the verdict on offloading to the notebook.

### Changed

- docs/vim3.md: the realtime analyzer's load from measured times instead of estimates at 5 times the desktop; the
  board is 8 to 9 times slower than the notebook. The manual load test checks the worker's CPU, the SoC temperature
  and `dmesg`.

## [1.69.1] - 2026-12-18

### Fixed

- The editor's state light no longer asks for quiet while only the realtime analyzer's live capture runs. It is red
  ("Measuring: keep quiet") while a test signal plays or a take records, amber ("Analyzer listening (holds the
  audio interface)") for the live capture, and red naming both when a take runs beside it.
- `tools/hall/pop-capture.php` refuses to start before any write while the analyzer's live capture holds the
  interface, instead of playing its solo run with a failed `arecord`, and names the Stop button and
  `POST /api/analyzer/stop`.

### Added

- `GET /api/measuring`: `listening` and an `analyzer` flag per capture; `Analyzer::livePid()` and
  `Analyzer::refuseWhileLive()`.

## [1.69.0] - 2026-12-18

### Added

- The realtime analyzer captures several mics at once: one `arecord` records every chosen mic input (up to 8) with
  the reference, and every frame carries the spectrum and, with a reference, the cross spectrum of each mic. Mics
  with the same removed delay share one reference FFT.
- Each mic is a thin trace in its own colour and the power average over the chosen mics a bold one (mean of |X|²
  and of |H|², mean coherence; no phase). Per mic two toggles, kept per browser, choose shown and in the average;
  both start on.
- A delay line and a delay search per mic: the search takes the mics in turn on every fourth frame, and Find delay
  removes each mic's own delay (`delays=1:100,2:300` on `GET /api/analyzer/frame`).
- The spectrogram shows the average by default, or one mic chosen in the view.
- `POST /api/analyzer/start` takes `"mics": [1, 2, 3]`; `POST /api/analyzer/select` takes `"mics"` and shows every
  mic of the take without it.

### Changed

- A followed take shows all its mics instead of the first; the take list offers one entry per take.
- The frame of `GET /api/analyzer/frame` holds the per-mic curves under `mics`, not at its top level.
- The level to target reads the power average of the mics in the average.

## [1.68.2] - 2026-12-18

### Fixed

- `measure`, the device rig and Auto EQ put gains and mutes back 0.2 s after the tone is off. The tone dies away
  over ca. 70 ms, and in the same write the played output, back at its untrimmed gain, played it as a burst below
  200 Hz at the end of every shot (measured in the hall, Out3 +24 dB over the room floor).

## [1.68.1] - 2026-12-18

### Fixed

- `measure`, the device rig and Auto EQ start the test tone 0.2 s after the setup, in a write of its own
  (`Playback::QUIET`). With the tone in the setup's write, outputs about to be muted still played it: a
  full-band burst of ca. 30 ms at the start of every shot, 29 dB over the room floor, heard as a pop in the hall.

### Added

- `tools/hall/pop-capture.php --as-measure=1` records the whole `Playback::run` sequence of `measure`.

## [1.68.0] - 2026-12-17

### Added

- The editor's DCX2496 page shows the whole readback, grouped as the device groups it: a Setup card (output
  configuration, links, delay correction, air temperature, input sources and sum), the inputs A, B, C and Sum, and
  the outputs 1 to 6 with name, phase and limiter. The delay, EQ and dynamic EQ cells open into their details,
  the EQ into its bands 1 to the EQ number. Each table scrolls sideways inside its card on a phone, with its channel
  column kept in view.
- `App\Dcx\DcxSheet` formats a readback as text; `GET /api/dcx` sends it as `sheet` beside `state`.

### Changed

- `sdwa5-dsp:dcx state` builds its table from `DcxSheet`, so the page and the CLI print the same strings.

## [1.67.0] - 2026-12-17

### Added

- Analyzer tab: a live spectrogram below the spectrum plot, the mic spectrum of the last 20 s with the newest row
  on top, one row per frame, on the plot's frequency axis and level range with a colour bar in dB; drawn one row
  at a time and paused while hidden; switched off in the view (`assets/lib/spectrogram.js`).
- `Axes.f()`, the frequency at an x position.

## [1.66.1] - 2026-12-17

### Fixed

- The editor's DCX2496 page found no `/dev/ttyUSB0` and the capture device lists were empty on the board, because
  Debian's php8.4-fpm runs with `PrivateDevices=true`. New drop-in `deploy/vim3/php8.4-fpm-sdwa5-dsp-devices.conf`
  (real `/dev`, device cgroup closed to all but the pseudo devices, ALSA and USB serial), install in `docs/vim3.md`.

## [1.66.0] - 2026-12-17

### Added

- `measure --fade=SECONDS` (default 0.5, `0` for none) and the wizard's device rig fade the played outputs in after
  the test tone starts and out before it stops: from -60 dB to their gain in steps of 0.05 s, each taken by the
  device before the next. The reference output is not faded. The restore also puts the faded outputs back, so a
  run that fails during the fade leaves no output at -60 dB. The measurement JSON records `fade`.
- `tools/hall/pop-capture.php`: records the mics and the reference loop from 2 s before a solo's setup to 2 s
  after its restore, writes setup, tone on, tone off and restore apart, optionally with the fade, and prints the
  loudest 1 ms peak at each event against the floor and the steady tone.

## [1.65.0] - 2026-12-17

### Changed

- Wiring page: OUT4's high-pass 35.1 Hz (29.8 Hz until 2026-12-17 22:15) and the low-pass 185.1 Hz of OUT3 and OUT4,
  OUT3's high-pass 19.7 Hz, as `8x8-show-flexy-hpf35.bin` decodes; Stored states name that dump and mark the preset
  in `files/presets/` as still at 29.8 Hz.
- Wiring page: a dotted line parts the inputs from the outputs of the 8x8 and the DCX2496 in the wiring drawing.
- `tools/hall/take-ways.sh` takes every set three times in a row by default (`--repeats=N`, `--repeats=1` only with
  `--reason`), saved as `<set>-r1 … -rN`, and prints per set and input the largest transfer spread over the bands
  with γ² ≥ 0.9 in every take, `set accepted` at ≤ 1.0 dB, otherwise `set NOT accepted: repeat`.

### Added

- Hall sessions page: a set of repeats `<set>-r1 … -rN` draws its mean per mic with the ±1 SD band of its takes
  (sample SD per third-octave band); a set of one take keeps its line and the caption `Single takes, no scatter
  band.`, a section with both says which lines have no band.
- Hall sessions page: under every box, Tecnare and difference chart the zoom of its evaluated range, 20 to 200 Hz
  for the subs, 1.25 to 5 kHz around the DCX crossover for the tops, 100 to 400 Hz around the subs' low-pass for
  the stack and `match`; bands fade outside it.
- Hall sessions page: one section per set of repeats no fixed section draws, `<set>-base` beside `<set>` in one
  chart (base and show).
- `SessionCharts::stackSvg()` stacks rendered SVGs; zoom charts spanning at most a decade get ticks down to 20 Hz.
- Wiring page: a routing and wiring drawing under the wiring drawing, with the routing inside the 8x8 and the
  DCX2496 and the cables between the devices, sized for a phone; a note why OUT7 goes to UMC IN6 and OUT8 to IN5.
- TODO: the follow-up review's findings F1 to F9, decisions 1 to 3 of the first review as decided, the 35.1 Hz
  show state as a preset, and the OUT7/OUT8 order on the UMC1820 for the owner.
- `docs/event-runbook.md`: packing list, setup order, restore of the show base, pre-event check with the expected
  output per line, mic check, event wizard, logging, fallbacks and a rehearsal timing table for Krampustek, linked
  from the README and the Krampustek routing.
- `tools/event/pre-event-check.sh`: the board and login lines of the pre-event check from the notebook, read only,
  stopping at the first that fails.
- TODO: the event runbook as a tab of the docs pages.
- `tools/hall/test-take-ways.sh`: tests of the repeat names, option guards and set agreement on synthetic takes.
- TODO: the second review's multi-mic wizard findings, three takes by default in every recording path, measurement settings per run and permanent with longer and walking windows, and an `AGENTS.md` with the project rules.
- TODO: split `src/Tuning/Tuning.php` into one class per wizard step.

## [1.64.0] - 2026-12-17

### Added

- `tune align` and `tune phase` take `--from=HZ --to=HZ` (API `from`, `to`) as the region instead of the one
  around the loudest crossing, for groups that share a band such as two subs. The phase allpass stays inside it.
  Only one bound, a bound outside 20 to 20000 Hz or less than an octave is refused before any sound.
- Align and phase proposals and takes record `from`, `to` and `region` (`manual` or `auto`); the phase take saves
  its match under `phase`, and both summaries name the region.
- `docs/event-runbook.md`: the sub groups get `--from=40 --to=160` in the event wizard.
- TODO: the wizard overlap mode for groups sharing a band, and region fields on the Tuning page.

## [1.63.1] - 2026-12-17

### Fixed

- `tune align`: a repeat in which a group has no clear arrival, such as with a silent first mic, drops the step's
  earlier proposal, so apply cannot write it.
- `tune verify`: third octaves no mic heard (at the floor) leave the offset removal and the band count, so silence
  no longer passes; with fewer than two heard bands the band verdict stays open.
- TODO: the multi-mic wizard review keeps findings 2, 4, 5 and 6; the event runbook names the version that fixes 1
  and 3.

## [1.63.0] - 2026-12-17

### Changed

- Faders on touch: a tap only focuses the fader and keeps its value, a drag moves it from its value along the
  fader instead of jumping to the touch point, and the page still scrolls across it. Mouse and pen keep the native
  jump to the click.

## [1.62.0] - 2026-12-17

### Added

- Hall sessions tab (`docs/hall-sessions.html`): `session-report` on `measure` takes draws the bench loopbacks, the
  noise floors, every box per mic with its coherence, the Tecnares side by side per way, box against box, raw
  against show and the probes against the noise floor, each with the rows of the session's take log. Takes no
  section claims land in "Other takes".
- Hall sessions: a caption marks sets without repeats as "Single takes, no scatter band"; each section says
  whether the notebook's fans ran faster than in any silence take and what that can change, and the section
  "Notebook fans" lists fan1 and fan2 min–max per take from `<take>.context.json`.
- `tools/take-fixture.sh` also cuts `measure` takes and copies the take log `context.md`.

### Changed

- `tune context` also merges the thermal-log samples into `measure` takes, timed by the WAV named in `wav`.
- `tools/take-fixture.sh` skips context files handed over by a glob; they travel with their take.

## [1.61.1] - 2026-12-17

### Fixed

- Several mics: a third octave averages only the mics that heard it, paired by centre frequency, so a silent mic
  no longer lowers the band and a missing band no longer pairs the wrong ones or aborts verify.
- `tune align` with mics that disagree on the invert drops the step's earlier proposal, so apply cannot write it.
- `tune phase` with mics that disagree on whether B sums with A inverted refuses the step like `align`.
- `tune start` refuses a mic or `--mic-map` input on a reference input of any DSP.
- `tune check` shows the take's warnings, such as the one mic per shot of a `--mic-map` take, in the CLI, the API
  (`warnings`) and the browser; the device rig says so before the first shot plays.
- A take JSON whose further mic records name other inputs than `mic_inputs` is refused instead of swapping mics.
- The mic channel error names the allowed range and that the inputs must differ.

## [1.61.0] - 2026-12-17

### Added

- `tune start --cal=<input>:<file>` (repeatable, API rig key `cal`): a calibration file per mic, such as those of
  `mic-match`, corrects that mic's magnitudes and bands before eq, level, system EQ and verify average the mics.
  The take JSON names the files (`cal`) and keeps the curves (`calibrations`).
- `tools/hall/`: `take-ways.sh` (probe, way and single takes on the board with guarded DCX mute writes),
  `sync-takes.sh` (missing takes from the board, sha256 on both sides) and the analysis scripts `analyse_take.py`,
  `band_snr.py`, `compare_takes.py`, `raw_vs_show.py`, `box_phase.py` and `ceiling_reflection.py`, with a README.

### Changed

- `autoeq --cal` is repeatable as `<input>:<file>` and corrects each mic before the average; a bare `<file>` now
  corrects the first mic only.
- The `--cal` parser of `measure` moved to `Calibration::options()`, shared by `measure`, `tune` and `autoeq`.

## [1.60.0] - 2026-12-17

### Added

- `sdwa5-dsp:mic-match <take.json>`: calibration files that bring further mics onto one mic, from a take with the
  capsules side by side, for `measure --cal=<input>:<file>`. They go to `files/calibration/`, now tracked in git.

## [1.59.0] - 2026-12-17

### Added

- Tuning wizard with any number of mics: `tune --mic-channel=1,2,3`, the API rig key `mic_channels` and a mic list in
  the browser record every mic per shot on both rigs. EQ, level and system EQ fit the power average of the mics;
  align, phase and check solve per mic, propose from the first mic, show the spread and refuse opposite polarities.
  The take JSON adds `mic_inputs` and per shot `mics`; older takes load as one mic.
- Hall rig tab: the stack to scale, front and side, with box names and amplifier channels.

### Changed

- Hall rig tab: floor plan and section seen from the mics, as one stands in the hall.

## [1.58.0] - 2026-12-17

### Added

- `tools/hall/countdown.sh`: chimes to leave the hall before a take, and two after it.

### Changed

- Tabs Home rig and Home sessions, formerly Rig geometry and Session plots; every page's title and heading match its
  tab.
- Hall rig tab: the hall's floor plan is turned like the section across the hall and stands above it at its scale.

## [1.57.0] - 2026-12-17

### Added

- Wiring tab: drawings of the whole chain, the NL4 pinout and the board's connections. Hall rig tab: serials of the
  Tecnare 1 and 2.
- Wizard takes on the device rig store the whole device state before each shot (`states`).
- The editor says when the board has not confirmed a change after 2 s.

### Fixed

- On a stalled wifi a write ends after 6 s with a message, so a Mute waits behind it no longer than that, and the
  controls show what the bridge last reported. A silent event stream is opened again after 10 s.
- Wizard, Auto EQ and `filter-shapes` read the state they restore under the measurement lock.
- Retries, removed positions, a new Auto EQ session and `filter-shapes` keep every recording.

## [1.56.0] - 2026-12-17

### Added

- Red notice in the editor's footer after a measurement that was cut off, with a button that puts the device back
  (`POST /api/measuring/restore`); `GET /api/measuring` names its start time in `restore`.

### Fixed

- A closed terminal or a dropped `ssh -t` during a measurement switches the tone off and restores the mutes.
- The restore after a measurement waits for a bridge that restarts, up to 30 s, as it does for a lost device.
- The restore file is on the disk before the tone starts.
- The restore after a measurement is sent again when the device connected anew during the write, and `status` names the
  bridge's `connection`.
- Ctrl+C in `bench` also stops its filter shapes.

## [1.55.0] - 2026-12-17

### Added

- Wiring tab (`docs/wiring.html`): signal chain, 8x8, DCX, amplifiers, speaker cables, board and stored states of the
  Krampustek rig.
- Tuning wizard, `tune` and Auto EQ warn about a clipped mic, as `measure` does; proposals and verifications carry the
  warnings of their takes, and `check` flags the output.
- `align` warns when it delays group A after another alignment; `docs/automation.md` names the order of groups.

### Changed

- Hall rig tab: pitched ceiling, section across the hall, Tecnare 1 to 3 on `out5`, cabling after the OUT3/OUT4 swap.
- Routing tab: Krampustek feeds the SKRAM from OUT3 and the Flexy from OUT4.

### Fixed

- A device that dropped off no longer counts as settled, also DSP 2 of a session.
- `tune revert`, `tune set` and Auto EQ's Apply and Revert read the device again and name every setting it did not
  take; after a failed revert the session still offers the revert.
- A DCX2496 revert that fails puts the state before it back instead of leaving the outputs muted.

## [1.54.0] - 2026-12-17

### Added

- `sdwa5-dsp:dcx restore --any-target` writes a file saved from another port or device id, refused without it.
- `sdwa5-dsp:dcx set` gives stereo-linked ways the same value and refuses two values for them or one value named twice.

### Fixed

- DCX2496: every write mutes the outputs that play, switches the links off, writes, switches the links on and unmutes
  last, with the whole state compared after each step. A link no longer shifts a crossover frequency, and a write that
  fails leaves the outputs muted.
- DCX2496: a frequency more than 1/6 octave from the device's range is refused.
- DCX2496: a failed write of the wizard is undone; `tune apply` records its paths before it writes.
- DCX2496: `tune revert` puts the device's own values back from its per-DSP backup instead of the 8x8's value steps.
- DCX2496: the undo command names port and id and is printed before the write; `restore` refuses a device that changed
  since its state was shown.
- DCX2496: ping and dump answers must carry the asked device id, a lost end of frame resyncs at the next start, a line
  that takes no bytes for 2 s and an unplugged adapter fail, and one lock covers every path of an adapter.

## [1.53.0] - 2026-12-17

### Added

- `files/presets/`: versioned states of the 8x8 and the DCX2496, two pairs of 2026-12-17.
- File > Open preset file, `/api/preset` and `/api/upload` take a raw `.bin` dump of `sdwa5-dsp:dump`.
- VIM3 environment: `10.42.0.69` is a trusted host.

### Fixed

- Applying a preset file stops the gain riders and mutes every output first, and gives the outputs their own mutes back
  last, so no speaker plays with half of its routing, crossover and limiter written.

## [1.52.0] - 2026-12-17

### Added

- Editor: red notice with a Switch off button in the footer while the test tone plays.
- Editor: the tuning wizard and Auto EQ ask before they play noise, with level and outputs.
- Tuning and Auto EQ: a session lock, 409 for a second step from the console or another browser; apply and revert take
  the measurement lock.
- API: optional `session` in the requests of tuning and Auto EQ that play noise, 409 when that session was replaced.
- Switching the test tone off during a take stops the take and its remaining shots.
- `tools/test-gestures.mjs`: browser checks of wheel, double click, touch tap and test tone notice.
- TODO: the branches parked on 2026-12-11.

### Changed

- TODO: the event's routing item records the first RS-232 read of the DCX, its output layout and its
  Butterworth 24 filters.
- `docs/vim3.md`: the board's USB limits, two USB-A sockets, a USB-C socket that stays a device and header pins
  out of reach in the case.
- TODO: review findings of 2026-12-16, without a show lock (owner, 2026-12-17).
- TODO: the lag search of `measure` and the wizard on sub takes.

### Fixed

- Editor: a tap on the bar of a changed field and a double click on a fader ask before the reset, with both values.
- Editor: the wheel moves only the focused fader, one step per 100 px instead of one per event.
- Editor: undo and redo leave out the test tone and phantom power.
- API: requests release the PHP session before the controller runs, so Mute no longer waits for a take of the same
  browser; the wizard sends one live poll at a time.
- Editor: Mute and the test tone's Switch off work while an undo, a recall or a tuning write runs.
- `sdwa5-dsp:tune set` records the paths before the write and holds the locks of apply.
- Measurement lock: a lock file created by another user works.
- `docs/hall-rig.html` and TODO: the take command names the reference input in `--channels`.

## [1.51.0] - 2026-12-16

### Added

- udev rule and ddev passthrough for the DCX2496's USB-to-RS-232 adapter (`udev/70-sdwa5-dsp.rules`,
  `.ddev/docker-compose.hidraw.yaml`); ModemManager ignores the adapter.
- Hall rig tab (`docs/hall-rig.html`): the floor-singles layout of the hall measurement to scale, a Tecnare
  side view, one mic on the floor, the stack spot, the setup order, the box order with the outputs of the
  MARK cabling and the readings still to take.
- TODO: MARK findings (restore points, fader click selects, delay command, FPM audio drop-in) and the noise
  build-up to a pop at MARK, cause unknown.
- TODO: three mics in every measurement (multi-mic wizard, mic matching as calibration files); the hall
  measurement of a stack and of every box alone, each box on one floor spot.
- TODO: proposals for the analyzer worker's start directory, the notebook cable as a path of its own in
  `docs/vim3.md` and `measure --neutral`.

### Changed

- `docs/measurements.md`: B1 repeated on 2026-12-16 after the repair of OUT8; every output reads -0.1 to +0.2 dB
  against OUT7.
- TODO: VIM3 board item updated.
- TODO: event section updated for the week at Egitlweg 6; Auto EQ mic test moved to the hall with three mics;
  per-mic analyzer traces for any number of mics; PRV driver in the self-build.
- TODO: the fader tap proposal applies maybe only to the phone UI.
- Hall rig tab: the hall view draws the Egitlweg 6 hall, 1600 × 1100, with S in place, the top view carries readings ① to ③.

### Removed

- TODO: event item 6, the B1 repeat after the OUT8 repair (done).

### Fixed

- `docs/measurements.html` re-rendered: it lacked the B1 results of 2026-12-16.
- Hall rig tab: minimum wall distances for spot S instead of a 5 m free run, in the table, the top view's labels and a to-scale view of the smallest hall.
- Hall rig tab: Krampustek's venue, Gasthof Gut Staudham, apart from the Egitlweg 6 hall.
- Hall rig tab: spot S midway between the side walls of the Egitlweg 6 hall, from a first-order wall model, instead of unequal distances to opposite walls.
- `docs/vim3.md`: the user `sdwa5-dsp` also needs the group `dialout` for the DCX2496's RS-232 adapter.

## [1.50.0] - 2026-12-11

### Added

- `sdwa5-dsp:dcx`: a Behringer DCX2496 over RS-232 (`search`, `ping`, `state`, `set`, `restore`); readback twice
  byte-equal, writes verified by readback, a backup and its undo command before every write.
- `App\Dcx`: SysEx frames, dump decoding and patching, `TtyPort` (stty, lock file), `Dcx` (device operations);
  `Tables` generated from DuinoDCX and dcx-ui by `tools/dcx2496-tables.mjs`.
- `DcxBridge`: the DCX2496 as a further DSP of a tuning session in the 8x8 output schema; `tune start
  --dsp=dcx:<port>[,<id>]` and the rig key `{dcx, id}`.
- Editor: DCX2496 page with a read-only readback (`GET /api/dcx`).

### Changed

- `DspSet` takes any `BridgeApi`; `DeviceRig` refuses shots on a DSP without a test tone.
- TODO: item 8 is the DCX2496 bench test.

## [1.49.1] - 2026-12-11

### Changed

- Home rig: the 30 s before a run are counted down by six chimes that come faster towards the start, mostly at
  half volume (`tools/home-rig/chime-half.wav`)

### Fixed

- `tools/home-rig/quiet-takes.sh`: `FAN_CTL` defaults to the renamed `fan-ctl` of clevo-fan-control, and a regular
  file left at the FIFO path by a failed run no longer blocks the next one

## [1.49.0] - 2026-12-11

### Added

- `tune run`: take series over speaker × mic cells of the laptop codec with fan pacing through `fan-ctl`, a room
  listen before and after each take, and retakes of a take that room noise disturbed (kept as
  `.DISTURBED-room-noise-<try>`); `MixerCell`, `RoomNoise`, `Runner` (runs any plan of named takes).

### Changed

- `tools/home-rig/run-devices.sh` calls `tune run` and adds the thermal context afterwards; the Redmi screenshot
  is dropped; `quiet-takes.sh` puts the fan FIFO into the checkout's `var/`.
- `tune take` and `tune run` share one take path.

### Fixed

- Docs: the speaker that disturbed the `gate-*` takes of 2026-12-11 was in the flat, not at a neighbour.

## [1.48.0] - 2026-12-11

### Added

- `ComparisonRun`: plans speaker comparison takes over mics (with ALSA capture source), signals (laptop rig
  `level`, `period`, `seed`) and repeats, named `cmp-<mic>[-<signal>]-<n>`, numbers continuing after existing
  takes.
- Speaker comparison: a `speaker-spec.txt` in the take directory is the reference instead of the speaker average,
  level-aligned per condition.

## [1.47.0] - 2026-12-11

### Added

- Analyzer "Follow measurements": an idle analyzer starts with any take on the take's device, mic and reference,
  lists the takes with a choice of take and mic, and resumes its own capture or ends 5 s after the measurement
  lock is free; `POST /api/analyzer/follow`, `POST /api/analyzer/select`, status in the frame response.
- `RecorderFactory::create()` passes the take's mic and reference inputs to `Analyzer::follow()`.

## [1.46.0] - 2026-12-11

### Added

- `tools/home-rig/`: take, mixer, device-run, root fan wrapper, Redmi screenshot and level meter scripts of the
  home rig, parameterised; `take.sh` stops when the checkout's bridge socket is missing.
- Docs: flagged takes of 2026-12-11.

### Fixed

- CHANGELOG: blank line inside the 1.44.0 list.

## [1.45.0] - 2026-12-11

### Added

- Speaker comparison: `cmp-<mic>[-<signal>]-<n>` takes, one shot per speaker, give a session report section
  with a per-take level table and a ranking by RMS deviation from the speaker average per mic
  (`SpeakerComparison`, `SpeakerComparisonSection`).

### Changed

- TODO: speaker comparison mode shrunk to the matrix runner, model spec reference and a real home-rig run.

## [1.44.0] - 2026-12-11

### Added

- Laptop rig: a warning per shot whose best octave SNR is below 10 dB, stored in the take JSON; `tune take`
  exits 1, take kept, when no shot reaches 3 dB (muted mic, wrong input, speakers off).
- `check` flags "low SNR" instead of "dead" below 10 dB; a failed `align` repeatability gate names a low SNR.
- Tests on real home-rig takes in `tests/fixtures/low-snr/`.
- TODO: speaker comparison mode, high priority
- Docs: home rig mic position A3 (86 high, 15 to Out1, 40 to Out2) drawn, A2 dashed; geometry readings.
- TODO: semantic zoom for the routing graph and rig drawing, phones as a second take mic, take start countdown.

### Changed

- TODO: analyzer follow measurements, replaces the auto-resume proposal

## [1.43.1] - 2026-12-11

### Changed

- Split `SessionReport` into one `ReportSection` class per chart section under `App\Tuning\Report`, with the take
  loading in `SessionTakes` and shared helpers in `Sections`; the rendered report is unchanged.

## [1.43.0] - 2026-12-11

### Added

- `tune revert` also restores values written with `tune set` during the session.

### Changed

- `tune set` refuses values outside the device range before writing; high pass, low pass and PEQ frame builders check
  frequency, slope, Q, gain and type indices. `--help` names the raw units.

## [1.42.1] - 2026-12-11

### Fixed

- `tune context --thermal` refuses a missing or unreadable journal instead of emptying the thermal data of every take.
- Review of 1.39.0 to 1.41.0 done; level meter docblocks split per function.

## [1.42.0] - 2026-12-11

### Added

- Analyzer: mean ± SD band of the averaged frames behind the mic, reference and transfer magnitude traces.
- Docs: mic capability and spec tables (headset, notebook, phones, ECM8000) in measurements.md.
- Docs: home rig drawing with mic position A2 and the planned phone spots; geometry readings for them.
- Docs: home rig walls (brick behind the speakers, double window, door) and the wooden floor.
- Docs: room level for the neighbours with two phones and fan context; carpet and floor spot in the drawing.
- Docs: notebook fan noise spectrum at 40 to 100 % duty; Rotel turned down 10 dB with a live meter.
- TODO: live level-to-target meter in the editor (proposal).
- Docs: TV (Sony KDL-40Z4500, spec sheet) above the table in the home rig drawing and geometry.
- TODO: excitation variety and length (high priority), room level for the neighbours, phones as mics,
  data model extensions, device page with QR pairing (proposals).
- TODO: capture and store all take context (high), thermal-log backfill, quiet fan mode, measurement database (proposals).

## [1.41.0] - 2026-12-11

### Added

- Laptop rig: `--period` sets the excitation period to 65536, 131072 or 262144 samples; the take JSON stores it.
- Laptop rig: warning when the room's decay after the last shot reaches the period (`Decay`), with the
  period to pass instead.

### Changed

- Laptop rig: without `--seed` every take plays a fresh random seed, stored in the take JSON.
- Laptop rig: the silent tail after the last shot lasts one period at least.

### Removed

- TODO: excitation variety and length (done).

## [1.40.0] - 2026-12-11

### Added

- `tune take` stores `<take>.context.json`: temperature and load before and after, ALSA mixer, `--amp`,
  `--position` and `--note`.
- `tune context --thermal=<file>` merges the `thermal-log` fans and temperatures of each take's span into its context.
- Session report section "Take context" with fans, temperature, load and settings per take, flagging changed context.
- Thermal context backfilled for every take fixture.
- `tools/take-fixture.sh` copies a take's context file.

### Removed

- TODO: take context and thermal-log backfill items (done).

## [1.39.0] - 2026-12-11

### Added

- Analyzer card "Level to target": live band level against a target with deviation, direction arrow and OK zone.
- Measurement state light in the editor head, red while any `arecord` runs; `GET /api/measuring`.

## [1.38.0] - 2026-12-11

### Added

- Crew login for the editor, the API, the event stream and uploads: Symfony security, 30-day remember-me, login throttling, logout in the File menu.
- API answers 401 JSON without login; the editor then opens the login form.
- VIM3: HTTPS only with redirect, server certificate from an own root CA with name constraints (`deploy/vim3/sdwa5-cert.sh`, Vaultwarden).
- VIM3: nftables host firewall, motd shows firewall state and certificate days left.
- Docs: login, certificates, crew device setup and firewall in `docs/vim3.md`.

### Changed

- Event stream releases the session lock before streaming.

## [1.37.0] - 2026-12-10

### Added

- Docs: professional baseline of the realtime analyzer with its gaps; gaps filed as TODOs.
- Analyzer delay search independent of the FFT size, 0 to 341 ms (117 m), every fourth frame.

### Changed

- Analyzer removes the delay as a delay line on the reference window instead of a phase rotation.

### Removed

- Analyzer hint to use FFT size 16384 or more for the played reference.

## [1.36.0] - 2026-12-10

### Added

- Analyzer uses a followed laptop-rig take's played signal as reference, with a hint for FFT sizes below 16384.

### Changed

- Analyzer resets the removed delay when the followed take or reference changes.

## [1.35.0] - 2026-12-10

### Added

- Session report section "Crossover and alignment": crossover, planted polarity flip and planted delay with their
  `phase` and `align` fixes, 3 takes each, mean with ±1 SD band and zoom; fixtures `tests/fixtures/home-crossover/`.
- TODO items: 4-channel crossover, `tune set` range checks, `tune revert` of `set` values, `check` and `align` at
  low SNR.

### Changed

- Speaker and mic matrix: ±1 SD band and zoom per mic; Bose and All sets retaken with background noise and SNR;
  Bose × headset from `bose-headset-1..3`.
- `docs/measurements.md`: matrix table with SNR at 1 kHz, new crossover and alignment section.

## [1.34.0] - 2026-12-10

### Added

- Analyzer capture source select (internal, headset, front mic) for cards with a "Capture Source" mixer control.
- `GET`/`POST /api/analyzer/source`, `App\Measurement\CaptureSource`.

## [1.33.3] - 2026-12-10

### Added

- Tooltips on every Analyzer control (en, de).

### Fixed

- Analyzer restart while running: stop waits until the old capture released the interface.

## [1.33.2] - 2026-12-10

### Fixed

- Analyzer stop, restart and hand-over under PHP-FPM: no pcntl signal constants (500 "Undefined constant SIGTERM").

## [1.33.1] - 2026-12-10

### Fixed

- Analyzer worker no longer ends during the hand-over to a take; follows a take before its file exists.
- ddev also serves `https://sdwa5-dsp.ddev.site` when the global `project_tld` names another TLD.

## [1.33.0] - 2026-12-10

### Added

- Analyzer follows every take live: status "Following take", "Take ended", and an error for missing inputs.
- `Recorder` takes an `onStart` closure, called with the WAV path before `arecord` starts.

### Changed

- Recordings no longer stop the analyzer; it hands over the interface and reads the take's WAV file.

## [1.32.0] - 2026-12-10

### Added

- `sdwa5-dsp:analyzer-worker`: one niced worker computes the analyzer frames; status line shows its FFT time.
- VIM3 load table and manual load test for the analyzer in `docs/vim3.md`.

### Changed

- Analyzer polls only read the newest frame; PHP-FPM no longer runs an FFT per poll and client.

## [1.31.0] - 2026-12-10

### Added

- Realtime analyzer tab: mic spectrum (RTA) and live transfer magnitude, phase and coherence against a reference input, with delay finder and polarity; FFT size, window, bands, averaging, ranges and traces set in the view; `/api/analyzer` start, stop and frame.
- Link from the tuning wizard to the analyzer.
- Auto EQ fit plot shows the phase of the fitted bands (`eq_phase`).

### Changed

- Every recording stops a running analyzer capture first.

## [1.30.1] - 2026-12-10

### Fixed

- Noise window ends before the first shot also when it starts early (negative lag); too short a lead stores no noise.
- SNR crossings and plot skip shots that play more than one output; legend names the shots.
- Signal-to-noise plot starts at 20 Hz like the other plots; the zoom chart shows the 10 dB limit too.
- Web UI check table shows the SNR column.

### Changed

- Tests share the synthetic transfer builder `TransferFixture`.

## [1.30.0] - 2026-12-10

### Added

- Laptop-rig takes store the background noise of their silent lead and each shot's SNR per octave (`Snr`).
- `tune check`: SNR column at the crossings, flag `noisy` below 10 dB.
- Session plots: Signal to noise section (`SessionNoise`), per take group mean ± 1 SD band, evaluated range, 10 dB limit and zoom chart.

## [1.29.0] - 2026-12-10

### Added

- `tests/fixtures/home-laptop-speakers/`: three repeat takes per mic, `notebook-headset-1` to `3` and `notebook-internal-1` to `3`.
- Krampustek routing graph: PSL measurement mic and MOTU M2, probably on the PSL control computer.

### Changed

- Session report, notebook speakers: one panel per mic with mean, ±1 SD band and zoom chart.
- Session report, speaker and mic matrix: notebook lines are the mean of the repeat takes.
- TODO: realtime analyzer (FFT frequency and phase response, spectrum analyser) raised to a section of its own
  at very high priority
- Routing graphs: measurement mics in a Mic column after the amplifiers.

### Removed

- `tests/fixtures/home-laptop-speakers/`: the single takes `front-2-master0` and `internal-1-master0`.

### Fixed

- `RigLoaderTest`: Krampustek has 11 columns with the Mic column.

## [1.28.0] - 2026-12-10

### Added

- Session report: speaker and mic matrix section, one panel per mic.
- `tests/fixtures/home-matrix/`: the nine matrix takes of 2026-12-10.
- `docs/measurements.md`: speaker and mic matrix of 2026-12-10.
- `docs/measurements.md`: published specs of the Rotel RA-820AX and Bose 301 Series II.
- Home routing graphs: amplifier power and speaker impedance and power handling in the labels.
- Headset mic identified as JBL Quantum 200, with its specs in `docs/measurements.md`, `docs/home-rig.html` and the routing label.
- Home routing graph: notebook sound card (Realtek ALC256) as a frame around playback and capture.
- Home routing graph: notebook speakers and built-in mic with their paths.

## [1.27.1] - 2026-12-10

### Fixed

- Several DSPs: a write refused by a later DSP is rolled back on the earlier ones, so revert misses nothing
- Per-DSP backups keep each DSP's gain riders
- Start refuses groups on DSPs the session does not have
- Several DSPs refuse history guards and riders

## [1.27.0] - 2026-12-10

### Added

- `RigGeometry`: optional taped `woofer.spacing` for boxes outside the table corners.
- `tests/fixtures/home-bose-c/`: Bose takes `d1-full-1` to `3` in the side-by-side layout with `geometry-d1.json`.
- `docs/measurements.md`: Bose pair side by side of 2026-12-10.

### Changed

- `RigGeometry`: side-wall reflections follow the pair's offset from the table centre.
- `SessionReport`: arrivals plot every `<prefix>-full-<n>` take, not only `a2-full-*`.
- `docs/home-rig.html`: mic of 2026-12-10 at 66/67 cm.
- `docs/home-sessions.html` includes `tests/fixtures/home-bose-c`.

## [1.26.0] - 2026-12-10

### Added

- `sdwa5-dsp:tune`: one session over several DSPs (`--dsp=<socket>,<reference input>[,<reference output>]`, API rig key `dsps`), outputs named `dsp2:out1`.
- `App\Tuning\Dsp`, `App\Tuning\DspSet`: DSP-qualified output indices and a merged state over one bridge per DSP.
- `App\Bridge\BridgeApi`: request interface of `BridgeClient` and `DspSet`.
- Per-DSP backup presets `backup-<id>-dsp<n>.json`.

### Changed

- The device rig plays each shot on its own DSP and refuses a shot over several DSPs.

## [1.25.0] - 2026-12-10

### Added

- `sdwa5-dsp:session-report`: section "Notebook speakers" with the headset and built-in mic takes of the notebook's speakers.
- `tests/fixtures/home-laptop-speakers/`: takes `front-2-master0` and `internal-1-master0`.
- `docs/measurements.md`: notebook speakers of 2026-12-10.

### Changed

- `docs/home-sessions.html` includes `tests/fixtures/home-laptop-speakers`.
- `docs/home-rig.html`: Out1 moved beside Out2 and the headset mic of 2026-12-10 (66/66 cm, 83 cm high) as current spot; R2 dashed.

## [1.24.0] - 2026-12-10

### Added

- Session plots: each chart downloads as SVG or PNG (2×) or copies as PNG, in the light or dark theme.
- Routing: the Tecnare is a frame with NL4 input, passive 6.5 kHz crossover, LF, MF and HF, in a new column
  Speaker crossover.
- Routing: bench arrows name 8x8 outputs and amplifier and UMC1820 inputs.

### Changed

- Routing: 8x8 ports in upper case (`OUT1`) on every rig.

## [1.23.4] - 2026-12-10

### Changed

- Every docs tab uses one content width, 1400 px (`--text`); charts, diagrams and Mermaid no longer break out.
- Full-range frequency axes tick at 20, 50, 100, 200, 500 Hz, 1k, 2k, 5k, 10k and 20k (was octaves up to 16k).

### Fixed

- Charts with a given y range, such as Fake 2-way, get round grid steps with a line at 0 dB.

## [1.23.3] - 2026-12-10

### Changed

- Zoom charts are as high as the chart above them (was 220 px under 360).
- Session plots keep chart text at its drawn pixel size when a chart scales with the page (`docs/charts.js`).

## [1.23.2] - 2026-12-10

### Changed

- Session plots draw main lines 2 px and reference lines 1 px (`SessionCharts::THICK`, `THIN`; was 3, 2 and 1).
- Chart strokes keep their pixel width when a chart scales with the page (`vector-effect: non-scaling-stroke`).
- Routing records that PSL measures its own Krampustek system with a MOTU M2 and SdWa5 its own; PSL's
  amplifiers and mics still open.

## [1.23.1] - 2026-12-10

### Changed

- Docs pages use up to 1800 px width, text blocks up to 1400 px (was 1240 and 860).
- Session plots draw every dot with radius 3 px (`SessionCharts::DOT`, was 5 and 6).

### Fixed

- Rig geometry drawings and text use the full page width (was capped at 860 px).

## [1.23.0] - 2026-12-10

### Added

- Verify per case draws the acceptance band, the judged third-octave band levels and a zoom chart.
- Fake 2-way draws the measured filters and their sum (c1-xo against a2-full) with ±1 SD bands and a zoom chart.
- Align per take states the R1 → R2 shift of session B (A7).

### Changed

- `Tuning::bandVerdict()` returns `bandOffset`, the band level offset removed before judging.
- Rig geometry row `mic to Out1 − mic to Out2` (was `mic readings 3 − 4`).
- Routing diagrams fit the window, fold per view with the first view of each rig open, and open full size on
  click.

### Fixed

- Zoom charts place the lower chart below upper charts of any height.
- Zoom charts keep dot series.
- A3 band label spacing (`1.6 kHz`).
- Verify legend keys the predicted sum as a solid line and lists the faded range.
- Real minus signs in Arrivals and the Rig geometry values.
- Session B spot names on Session plots (R1, R2).
- Routing notes the broken OUT8 panel connection.

## [1.22.0] - 2026-12-10

### Added

- Session plots charts for the simulated two-way crossover and the three Session B verification cases.
- Align take JSON records the full-bin solution.

### Fixed

- Align per take uses stored full-bin solutions. The former calculation from thinned points showed false
  inversions in Session B and incorrect delays.

### Changed

- Shared Session plots chart helpers moved to `SessionCharts`. The generated crossover chart replaces the
  hand-drawn SVG on the Measurements tab.

## [1.21.0] - 2026-12-10

### Added

- `sdwa5-dsp:bench`: the bench checks B0 to B6 of the device rig on loopbacks in one run, with numeric limits,
  a crashed take for the restore and a Markdown report; the device is put back in every case.
- Bridge op `config`: the raw configuration as hex.

### Changed

- `Channel::map()` parses the output maps of `sdwa5-dsp:tune` and `sdwa5-dsp:bench`.
- TODO: Sepp's data list for the DCX item, the multi-DSP session as item 9, the DCX tops until item 8.
- Docs and TODO: 6 Achenbach 18 at MARK Salzburg, none at Krampustek (owner, 2026-12-09); the DCX item notes
  the two generic RS-232 adapters.
- Docs and TODO: both December events are indoors, Krampustek at Gasthof Gut Staudham near Wasserburg.

## [1.20.2] - 2026-12-09

### Fixed

- Routing diagrams: a labeled link inside one column carries its label beside the arrow instead of far away.

### Added

- `docs/routing.md`: a heading with a rule above each view of a rig.

### Changed

- Krampustek routing after PSL (2026-12-09): the Soundcraft mixer is PSL's stagebox and only DSP, reached from
  the DJ mixers over 4 × XLR on a CAT core, followed by PSL's DSP amplifiers; PSL and Innschleife cabinets per
  type from `events/next-event-light.yaml` of sdwa5-3d.

## [1.20.1] - 2026-12-09

### Fixed

- Session plots: y-axis titles no longer overlap the widest tick label, such as "γ²" on "0.6" in Mic channels.
- Rig geometry: the labels "carpet" and "52.3" no longer touch the "84" dimension and the notebook mic ring.

### Added

- TODO: upstream report of the `maantje/charts` margin bug (proposal).

## [1.20.0] - 2026-12-09

### Added

- Routing model `App\Routing` (`Rig`, `Frame`, `Node`, `Link`, `RigLoader`, `Collapse`, `DotWriter`,
  `SvgPostProcessor`) and one model per diagram in `docs/routing/*.yaml`: home, bench, inside the 8x8, MARK
  Salzburg, Krampustek 2026-12-19.
- `sdwa5-dsp:render-routing`: one Graphviz SVG per frame depth, from all devices to every frame collapsed, with
  the DOT hash stamped in and dark-mode colors.
- Routing diagrams: software frame in the home notebook, SdWa5, PSL and Innschleife frames and the PSL control
  computer at Krampustek, Pioneer XDJ-RR, 2 × Reloop RP-7000 MK2 and the Xone:92 at both events, a Mixer
  column at MARK Salzburg.
- Tests: `RigLoaderTest`, `CollapseTest`, `DotWriterTest`, `RenderRoutingCommandTest` (freshness without
  Graphviz).
- `docs/fake-two-way.svg` on Measurements, Home laptop rig 2026-12-08: the fake 2-way of the align tests, Out1
  low-pass and Out2 high-pass LK-24 at 2520 Hz with their flat sum and the headset mic band.
- `docs/routing.md`, Home laptop rig: Out1 feeds the left box, confirmed by a beep on channel 1.
- `docs/home-rig.html`: the session B mic of 2026-12-09 (94.5 to Out1, 92.5 to Out2, 85.5 high) as the current mic
  in both views, with its direct and reflected paths, readings and dimensions, and a Session B column in the Mic
  position table; the session A mic is drawn dashed. The page comment keeps the current mic prominent.
- `TODO.md`: the rig drawing proposal also renders `docs/fake-two-way.svg`; the Graphviz redraw proposal gets a
  shared SdWa5 library for devices, patches, diagrams and audio math.
- `docs/docs.css`: images shrink to the page width.
- `tests/fixtures/home-bose-b/`: the gate takes of session B run 2 at R1 and R2 with their geometry.
- `docs/measurements.md`: Session B (2026-12-09), both runs, gates, cases A4 to A7 and the background noise from
  the silent lead of each take.
- `TODO.md`: background noise per take from its silent lead.
- `TODO.md`: multi-speaker and multi-system measurement with one mic per point, reduction points later; a wizard
  step that characterises one speaker; a realtime FFT graph; the session report plotting the wizard's own align
  solution.

### Changed

- `docs/routing.md` shows the generated SVGs instead of Mermaid blocks; the diagrams keep their size and scroll.
- `composer lint` checks `docs/routing`.
- TODO: Graphviz redraw replaced by its leftovers and an interactive collapse proposal; the shared library item
  names the routing model and the `DeviceSpec` overlap.
- `docs/routing.md`: the home and bench diagrams start at a Source column, the software pink noise and the
  8x8's own test tone; in the bench diagram a t.racks 8x8 Matrix frame holds the test tone and the DSP.
- `docs/home-rig.html`, `docs/measurements.md`: the usable mic zone spans the 1 dB level balance between Out1 and
  Out2 sideways instead of the 0.7 cm centre-line strip of the old case A5, labelled in the top view.
- `docs/home-rig.html`: the current mic is R2 of session B run 2, R1 dashed and the earlier session B spots small
  dashed; the Mic position section is a table of every spot with one note.
- `docs/home-sessions.html`: rendered from `tests/fixtures/home-bose` and `tests/fixtures/home-bose-b`, so
  Arrivals and Align show run 2 at R1 and R2; `RenderDocsCommandTest` renders both directories.
- `TODO.md`: event item 7 records the home rig run of steps 1 and 5.
- `docs/routing.md`: one box per amplifier and per transducer in the home and bench diagrams (Bose left and
  right; TIP10000q to Tecnare L, MM14K #1 to Flexy, MM14K #4 to SKRAM, an amplifier not noted to the
  Achenbach 18); the bench bridge links to the 8x8 frame; the event rig splits into MARK Salzburg and a
  Krampustek 2026-12-19 diagram: DJ controller, Korg Electribe and other sources play into a live mixer, the
  mixer into the PSL stagebox, and the stagebox feeds the 8x8, the PSL DSP and the Innschleife DSP, each system
  with its amplifiers and speakers, without the Achenbach 18; Mixer and System processor columns keep the
  arrows clear of the boxes; SdWa5's boxes carry a blue border.
- `TODO.md`: the shared SdWa5 library proposal names the diagram inconsistencies of 2026-12-09 and the domain
  rules a model would enforce.

### Fixed

- `docs/routing.md`: the intro names the 8x8 frame and three rigs, the bench text the 8x8 frame over source and
  processor.

## [1.19.4] - 2026-12-09

### Fixed

- `Align::solve()` searches two periods around the onset hint instead of one, since the hint lay ca. 25 samples
  above the answer in session B run 2 and missed a planted delay of 12 samples.

### Changed

- `docs/home-sessions.html`: session A's align per take re-solved with the wider window; the weak c1-xo takes
  scatter wider (±204 samples instead of ±38).

## [1.19.3] - 2026-12-09

### Fixed

- `Align::crossing()` needs a band coherence of 0.1 instead of 0.25 of both groups, since a real crossing of
  session B run 2 read 0.22.

## [1.19.2] - 2026-12-09

### Fixed

- `Align::crossing()` skips crossings where either group's mean coherence over the smoothing band is below 0.25,
  so noise above the mic band no longer wins over the real crossing.
- `Align::solve()` always searches delay 0, also when the onset hint lies more than one period away.
- `Align::solve()` never proposes a solution that sums worse than no change, also after the parabola refinement.

## [1.19.1] - 2026-12-09

### Fixed

- `sdwa5-dsp:rig-geometry --page` lists every mic position's readings (`mic.*` and `<position>_mic.*`), not only
  `mic.*` and `notebook_mic.*`.

### Added

- Home rig fixture and `docs/home-rig.html`: the first headset mic position of 2026-12-08 16:51 (143 to Out1,
  139 to Out2, 105 high), before it moved to P1.
- `docs/routing.md`: diagram of the event tuning setup on the VIM3, with OUT7 as the reference.
- Home rig fixture: the notebook mic of 2026-12-08 (from the wall, from the step's left side, below the table).

### Changed

- `docs/routing.md`: in every rig diagram the arrows carry the ports and channels (USB, OUT, IN, Front Mic in,
  channel 1), the boxes only the devices.
- `docs/routing.md`: arrows name both ends where the patch records them (OUT5, OUT6 to IN_A, IN_B; Out1, Out2 to
  ch 1, ch 2 and on to the Rotel's AV/AUX; TIP10000q ch 1+2 and 3+4 on one NL4 per Tecnare).
- `docs/routing.md`: device boxes name maker and model; the event diagram gives each cabinet's RMS rating and
  the kW each amplifier feeds, 34.30 kW in all.
- `docs/routing.md`: the event diagram starts at the DJ mixer on IN3 and IN4; the mics are two Behringer ECM8000.
- `docs/routing.md`: the event diagram gives the amplifier gains, each cabinet's impedance and the load per
  channel, and links the patch table for limiters, delays and crossovers.
- `TODO.md`: the routing header item becomes a proposal to redraw the rig diagrams in Graphviz, with arrows
  on the middle of the box sides.
- `docs/home-rig.html`: notebook mic marker in both views; the "Open" section goes, its note moves under Values.
- `docs/routing.md` and `TODO.md`: MARK Salzburg on 2026-12-12, Krampustek with PSL and Innschleife on
  2026-12-19, both on the VIM3.

## [1.19.0] - 2026-12-09

### Added

- Auto EQ with two mics: `--mic-channel=5,6`, `mic_channels` in the API and a list on the Auto EQ page record
  both at once and power-average them.
- `TODO.md`: proposal for a calibration file per mic.

### Changed

- Auto EQ sessions store `mic_channels`; sessions and requests with the older `mic_channel` still load.

### Removed

- `TODO.md`: the separate two-mic Automation item, merged into event item 4.

## [1.18.0] - 2026-12-09

### Changed

- `sdwa5-dsp:tune --rig=device` takes Out7 as the reference output by default, as at the event where OUT6 feeds
  the DCX2496; one constant `DeviceRig::REFERENCE_OUTPUT` feeds the command, the rig factory and the Tuning page.
- `docs/automation.md` and `docs/routing.md` name OUT7 as the event's tuning reference.
- `docs/routing.md`: "Inside the 8x8" ends in a Destination column with the output signal.
- `TODO.md`: the output plan is decided (repair OUT8, borrow OUT7 as the reference), and network access and login
  moves after the event, since only the crew has the WPA2 key of `SdWa5`.

### Added

- `TODO.md`: replace the line-break padding of the routing headers.
- `TODO.md`: proposal for a Markdown version of every docs tab.
- `docs/home-rig.html`: home rig drawn to scale, top and side view, with the mic zone and missing readings.
- `docs/home-rig.html`: the mic as set (readings 3 and 4, 105 high, 15 left of the centre line) beside the planned point.
- Home session A on the laptop rig: 17 take fixtures in `tests/fixtures/home-bose/`, `HomeBoseTest` for drift,
  linearity, noise floor, repeatability and a planted cut, results in `docs/measurements.md`.
- `tools/take-fixture.sh`: take JSON to test fixture, without audio, paths cut to basenames, points rounded.
- `TODO.md`: proposal for a first-pass lag of the transfer function that holds at low signal-to-noise.
- Home rig fixture: couch size and position, bare wall behind the speakers.
- `TODO.md`: proposal to draw the home rig and sweep the mic zone from the geometry fixture.

- `TODO.md`: DCX2496 remote control over RS-232 before the event, and the evaluation of Sepp's REW field measurement.
- Documented the Tecnare field measurement, verified DCX2496 serial control, and indexed the local REW dataset.
- `TODO.md`: page navigation with browser history now, Turbo once pages without live device state arrive.
- `TODO.md`: simulation baseline, simulating every speaker type before measuring and reconciling both.
- `TODO.md`: network access and login for the editor, API, event stream and uploads.
- `TODO.md`: proposal to pilot the simulation baseline on a home rig with impedance-derived Thiele/Small
  parameters and an amplifier loopback.
- `TODO.md`: proposal for a home testbed of the system tuning with an actively driven Bose 301 Series II.
- `TODO.md`: proposal that the Auto EQ leaves pass and allpass bands alone.
- `TODO.md`: the event of 2026-12-19 with the system tuning work in order and an output plan.
- `TODO.md`: owner's next steps, fetching the measurement gear from the van and preparing the stereo speakers.
- `TODO.md`: the Tulun TIP-10000Q joins the van trip as the testbed's second amplifier.
- A checksum-verified CI tool installer and five regression cases for valid and nested archives,
  corruption, failed downloads and preservation of an existing installation after failed verification.

### Changed

- `docs/docs.css`: intro, notes, tables and drawing with caption share one 860 px text width.
- `docs/routing.md`: the converter column is named "AD/DA converter".
- `docs/home-rig.html`: three text styles in the drawings, captions beside the drawings on wide screens.
- `docs/docs.css`: the tab bar stays on top while scrolling.
- `docs/routing.md`: a frame holds the boxes of one device, named inside it, with the column names above it; the
  bench 8x8 is one box in the processor column, the bench boxes name the amplifiers and speakers, and the
  source inside the 8x8 reads "Input signal".
- `docs/routing.md`: every diagram has one column per device type, the signal out along the top row and back
  along the bottom row, after the diagram conventions of the SdWa5 docs; diagrams may grow wider than the text.
- Home rig fixture: mic readings 3 and 4 (127 and 142) filled in.
- `TODO.md`: the dependency update and the `config/reference.php` churn are event items 1 and 2.
- `TODO.md`: the home rig pilot names IN7 or IN8 for the amplifier loopback.
- `TODO.md`: the simulation baseline follows the event of 2026-12-19.
- `TODO.md`: the simulation baseline is planned for statistical analysis in both directions, with prediction
  intervals, a randomised measurement plan, a Bayesian calibration and hold-out positions.
- GitHub Actions pins checkout v4, PHP setup v2, Composer install v3 and Node setup v4 to upstream
  commits and does not persist checkout credentials.
- gitleaks 8.30.1 is verified against its committed SHA-256 before extraction or installation.
- The README describes CI dependency maintenance.

### Fixed

- A delay above 32640 samples (680 ms) is refused on every write path with a 400, also by the history op and
  `tune set`.

### Removed

- `TODO.md`: the delay bound proposal and the separate OUT8 panel item, merged into event item 6.

## [1.17.4] - 2026-12-09

### Fixed

- Session report, Arrivals: only takes with nothing planted (`c1-xo-*`, `*-align-*`, `a2-full-*`), so a planted
  delay such as c3-xo-d12's no longer reads as an arrival.

### Added

- `tools/reanalyse-take.php`: re-analyses laptop-rig takes from their recordings with the current
  `TransferFunction`.
- `SessionReportCommandTest`: a take without a clear arrival is listed under Align.

### Changed

- Fixtures c1-xo-3 and c3-xo-d12 re-analysed with 1.17.3; Align shows three c1-xo takes with a prediction band,
  Arrivals all of c1-xo-1 to 3. `docs/home-sessions.html` regenerated.
- `AlignTest`: the lost arrival is c1-xo-1 without its Out1 onset.

## [1.17.3] - 2026-12-09

### Fixed

- The first pass of `TransferFunction` weights the cross spectrum with SCOT, Gxy / √(Gxx · Gyy), instead of
  H = Gxy / Gxx, so a low-passed way in broadband noise keeps its lag. The crossover shots c1-xo-3 and c3-xo-d12
  of 2026-12-08 now give onsets; the delays and onsets of the other shots move by at most 0.03 and 2 samples.

### Added

- `TransferFunctionTest`: the lag of a low-passed way in white noise as loud as the way, over five seeds.

### Changed

- `docs/automation.md` and `docs/measurements.md` describe the SCOT weighting and the recovered shots.

### Removed

- `TODO.md`: the first-pass lag at low signal-to-noise.

## [1.17.2] - 2026-12-09

### Fixed

- A test build no longer rewrites `config/reference.php` without the dev blocks, which rebuilt the containers and
  restarted the bridge.

### Removed

- `TODO.md`: the `config/reference.php` churn.

## [1.17.1] - 2026-12-09

### Security

- Symfony 7.4.19 to 7.4.25 and Twig 3.29.0 to 3.31.1, which fixes the 32 advisories of `composer audit` and the 5
  Dependabot alerts (`symfony/http-client`, `symfony/routing`, `symfony/http-kernel`, `symfony/config`).

### Changed

- `symfony/stimulus-bundle` 3.8.0 and `symfony/flex` 2.12.0; `composer.json` floors raised by `bump-after-update`.
- `config/reference.php` regenerated with the updated configuration comments.

### Added

- `TODO.md`: proposal to update the held-back dev tools after the event, with a grouped `dependabot.yml`.

### Removed

- `TODO.md`: the dependency update.

### Fixed

- `TODO.md`: the total of the event items now counts every item.

## [1.17.0] - 2026-12-09

### Added

- `sdwa5-dsp:tune align --runs=N` and `runs` in the body of `POST /api/tuning/propose/align`: N takes, at most
  `Tuning::ALIGN_MAX_RUNS` (10), the majority polarity with the mean delay of its runs, `runs`, `half_width` and
  `gate` in the proposal; a run without a clear arrival is named in the error.
- `Tuning::ALIGN_GATE_SAMPLES`: the gate passes when every run has the same polarity and the 95 % prediction half
  width of the delays is at most 3 samples; a failed gate adds the warning "align does not repeat".
- `TuningTest`, `TuneCommandTest` and `TuningControllerTest`: repeated align, changing polarity, spread delays, a
  run without arrival, refused runs.

### Changed

- `Tuning::align()`: the take and solve moved to `alignRun()`.

### Fixed

- CHANGELOG 1.16.0: stray period in the verdict line.

## [1.16.0] - 2026-12-09

### Added

- `Tuning::bandVerdict()` and `Tuning::ACCEPT_DB`: `verify` adds `bands`, `worst`, `limit` and `pass`, every
  third-octave band in range within 1 dB of the prediction after the mean offset, null with fewer than two bands.
- `sdwa5-dsp:tune verify` and the Tuning page print the verdict ("Pass: …" or "Fail at …"); `verdict()` in
  `assets/lib/tuning.js` builds the page's line.
- `TuneCommandTest`: the verdict sentences and `tune verify align` after apply.

## [1.15.0] - 2026-12-09

### Added

- `App\Tuning\Statistics`: `meanAndSigma()`, `deviation()`, `averaged()`, `coherenceBand()` and
  `predictionHalfWidth()`, moved unchanged from `SessionReport` so the tuning core can use them; tests in
  `StatisticsTest`.

### Removed

- The same five methods from `SessionReport`.

## [1.14.0] - 2026-12-09

### Added

- Session plots: a result line above each chart (A2 and A3 verdicts with their worst band, arrivals per take
  group, align answers, γ² range per mic), computed from the fixtures.
- `SessionReport` sections carry `result`, `read` and `method` instead of `caption`.
- `docs/docs.css`: `.result` and `details.method`.
- `TODO.md`: proposal to move the chart helpers of `SessionReport` into `SessionCharts`.

### Changed

- Session plots: the caption under each chart is a short reading guide, the method and the per-take rows fold
  into "Method", and so does the page introduction with the excitation.

## [1.13.0] - 2026-12-09

### Added

- `sdwa5-dsp:rig-geometry --page=<html>`: writes the mic readings and every derived value between the
  geometry-values markers of a page; a test fails when `docs/home-rig.html` is stale.
- `docs/home-rig.html`: generated Values table after the drawings.

### Changed

- Links to the tab pages carry the tab title (Rig geometry, Session plots, Measurements), guarded by
  `RenderDocsCommandTest::testTabLinksCarryTabTitles`.
- `docs/home-rig.html`: page title instead of a value sentence, readings 3 and 4 settled by session A, sideways
  offset as the tool rounds it (16 ± 1), notebook mic readings as the open item.

### Removed

- `docs/home-rig.html`: the hand-copied value boxes and their `.kpi` rules in `docs/docs.css`.

## [1.12.0] - 2026-12-09

### Added

- `SessionReport::predictionHalfWidth()`: half width of the 95 % prediction band of one more value.
- Session report: `geometry-<prefix>.json` sets the tape-measure prediction of the takes `<prefix>-*`.
- Align per take: 95 % prediction band per take group of three or more runs.

### Changed

- Arrivals subtracts the prediction of each take's mic position.

### Removed

- `SessionReport::ALIGN_TOLERANCE` and the "first answer ± 2 samples" lines of Align per take.

## [1.11.0] - 2026-12-09

### Added

- `SessionReport::deviation()`: mean ± one sample standard deviation per point over several lines.
- `SessionReport::coherenceBand()`: coherence ± the random error of its estimate after Bendat & Piersol.
- Mic channels fixture: coherence on a 1/48-octave grid beside the third-octave bands, and the segment count.
- `SessionReport::setup()`: one sentence on the excitation, level and analysis of the takes, shown under the
  page title of the session plots.
- `docs/measurements.md`: the excitation of home session A.

### Changed

- Session plots: the bands of A2 and A3 are the mean ± 1 standard deviation of the A2 takes at 1/12 octave instead
  of lowest to highest take; A3 draws its noise band as ± √2 · s, the scatter of a difference of two takes,
  over the full range, faded outside 1 to 8 kHz.
- Session plots: the lower charts of A2 and A3 zoom into 1 to 8 kHz, and Mic channels gets a zoom of its 1 to 4 kHz
  gate band; dashed zoom lines link each band in the upper chart to the zoom below it.
- Session plots: Mic channels is drawn at 1/12 octave with the random error band of the coherence estimate
  instead of third octaves.
- Session plots: mean and measured lines are solid over the full range and drawn over translucent band edges.
- Frequency axis labels above 1 kHz carry one decimal (1.5k, 2.5k).
- Session plots: captions and legends use the decided statistics names (mean in dB, ±1 SD band, ± √2 · s band,
  acceptance band, random error band of γ², zoom chart, evaluated range, gate range); the arrivals chart
  names the sample standard deviation s instead of σ.
- `SessionReport::bandMarks()` renamed to `rangeMarks()`.

### Removed

- The spread chart under A2 and the deviation chart under A3, replaced by the zooms.
- `SessionReport::envelope()` and `SessionReport::spread()`.

## [1.10.0] - 2026-12-08

### Added

- `App\Tuning\Band`: chart series with a low line, a high line and the area between them filled.
- `SessionReport::envelope()`: lowest, highest and mean per point over several lines.

### Changed

- Session plots: A2 draws per way the band from the lowest to the highest take with their mean; A3 draws the
  prediction ± 1 dB and the scatter of the A2 takes around the measured change as filled bands.

### Removed

- `SessionReport::meanAndSigmaLines()`, replaced by `SessionReport::envelope()`.

## [1.9.2] - 2026-12-08

### Added

- `SessionReport::averaged()` and `SessionReport::meanAndSigmaLines()`.

### Changed

- Session plots: A2 draws the mean of the takes per way with mean ± σ instead of every take; A3 draws ± σ of the A2
  takes around the measured change; the A2 spread and the A3 deviation are averaged over 1/12 octave.
- Session plots: arrivals in two strip charts, first sound and loudest moment, one row per take group with its
  mean ± σ bar.

## [1.9.1] - 2026-12-08

### Changed

- Session plots: a legend above every chart, captions without colour names.
- Session plots: arrivals as a strip plot of the deviation from the tape-measure prediction, rows for the first
  sound and the loudest moment, mean ± σ per take group, values per take listed under it, plain-language caption.
- Session plots: A2 gets the spread over the takes per frequency with the 0.5 dB pass mark, A3 the deviation from
  the prediction with the ±1 dB pass mark, each as a smaller chart under the main one.

### Added

- `SessionReport::spread()` and `SessionReport::meanAndSigma()`.

## [1.9.0] - 2026-12-08

### Added

- `SessionReport::smoothed()`: |H| from 1 to 8 kHz, power-averaged over 1/12 octave from a shot's points.

### Changed

- Session plots: repeatability and the planted cut at 1/12 octave instead of third-octave bands, the predicted cut
  as a continuous curve; mic channel lines drawn curved.
- Session plots: frequency axes span 20 Hz to 20 kHz, lines faded outside the evaluated band, its edges dashed.
- Session plots: the align caption explains the dots and the invert or half-period ambiguity.

## [1.8.1] - 2026-12-08

### Changed

- `sdwa5-dsp:render-docs`: the title and first paragraph of a page stand in the mint top band, as on the
  hand-written pages.
- `docs/docs.css`: the Markdown pages share the left edge and the 860 px text width of the other tabs.

## [1.8.0] - 2026-12-08

### Added

- `sdwa5-dsp:render-docs`: Markdown pages of `docs/` as HTML with the tabs and GitHub's heading ids, links between
  rendered pages rewritten to their HTML, Mermaid drawn in the browser; `league/commonmark`.
- `docs/routing.md`: home laptop rig, bench rig and the signal chain inside the 8x8 as Mermaid diagrams.
- Routing and rendered Measurements tabs.
- `tests/fixtures/home-bose/mic-channels.json`: capture channel coherence of the headset as used in take a2-full-2
  and of the notebook mic; the mic channels plot of the session report draws from 200 Hz.
- A test that fails when a committed generated page in `docs/` is stale.

### Changed

- One tab partial for every page in `docs/`.

## [1.7.0] - 2026-12-08

### Added

- `sdwa5-dsp:session-report`: plots of home session takes (repeatability, planted cut, arrivals, align per take,
  mic channels) as `docs/home-sessions.html`, drawn with `maantje/charts`.
- `Align::solveTransfers()`: Align on two measured transfers with the onsets as hint, null without an onset.
- Onsets in the session A fixtures a2-full-1 to 5 and c1-xo-1 to 3.
- Tabs between `docs/home-rig.html`, `docs/home-sessions.html` and `docs/measurements.md`.

### Changed

- `align` uses `Align::solveTransfers()`.
- The styles of `docs/home-rig.html` moved to `docs/docs.css`, shared with the session report.

## [1.6.1] - 2026-12-08

### Fixed

- Step 5 (`align`) refuses a group without a clear arrival instead of searching around the first-pass lag.
- Step 1 (`check`) flags "late" from the onsets, so a box whose strongest arrival is a reflection is not flagged.

## [1.6.0] - 2026-12-08

### Added

- Transfer functions give the onset, the first arrival within 6 dB of the strongest, in the take JSON as `onset`.

### Changed

- Step 5 (`align`) searches around the difference of the onsets instead of the strongest peaks, which on a box
  with a strong reflection pointed 7 ms off.

### Fixed

- `RigGeometryCommandTest` expects no missing readings since the mic readings are in.
- `HomeBoseTest` passes PHPStan.

## [1.5.0] - 2026-12-08

### Added

- `sdwa5-dsp:rig-geometry` and `App\Tuning\RigGeometry`: a rig's tape readings with their uncertainty, derived
  positions, reflection delays and room modes with propagated uncertainty, and consistency checks that exit 1
  on a contradicting reading.
- `tests/fixtures/home-bose/geometry.json`: the measured geometry of the home rig.

## [1.4.0] - 2026-12-08

### Added

- Tuning: the values of a proposal can be edited before apply, with `sdwa5-dsp:tune edit <step> <path>=<value>`,
  `POST /api/tuning/edit` and the To column of the Tuning page, and the prediction follows the edit through one
  model of the output chains (`OutputChange`). Without values the proposal is restored. Only proposed settings
  are editable, and apply still refuses a setting changed since the proposal.

## [1.3.3] - 2026-12-08

### Fixed

- PEQ fitter: once every band is placed, it exchanges a band for a new one on the largest remaining deviation
  when that lowers the deviation, and drops a band whose removal raises the RMS deviation by less than 0.05 dB,
  so no band is spent on the flank of another or stacked on one that does the same. Frequency and Q, and gain
  and Q, also move together. Band responses are cached during a fit.

### Changed

- `TODO.md`: the PEQ fitter overlap item is done, and the event list is renumbered.

## [1.3.2] - 2026-12-08

### Fixed

- Tuning: a take that failed, for example with "device busy", no longer blocks its retry with "exists already".
- Tuning step 6: the allpass search and prediction take out the band the allpass replaces, and a peak or shelf
  there is named in a warning; a low or high pass in that band refuses the step.
- Tuning steps 3 and 7: a pass or allpass band on any output of a group stays on all of them, and outputs whose
  group bands differ from the first output's get a warning.
- Tuning step 7: the positions count from the last apply or revert, since a write makes earlier positions stale.
- Live view: a take refused by the measurement lock no longer wipes the events of the running take.
- Tuning step 4: the gain stops at -59.5 dB instead of muting at -60 dB, and the device rig without trim names
  outputs at compressor 1:1.0 whose gain it measures exaggerated.
- Tuning: the API refuses a positive device rig trim as the command does, and a second apply of a step answers
  "applied already" instead of "settings changed since the proposal".
- Docs: step 4 changes the gain of group B, not of the louder group.

## [1.3.1] - 2026-12-07

### Fixed

- Apply and revert on the Tuning and Auto EQ pages failed with "Cannot read properties of undefined", because
  `HistoryService.run()` did not return the result of its work.
- The Tuning page's Gains button sent a GET with a body, its groups field had an invalid pattern, its plot kept
  the live curves after a proposal, and its legend showed no colours.

### Changed

- Shorter Tuning setup labels; the explanations moved into the setup note.

## [1.3.0] - 2026-12-07

### Added

- The editor's Tuning page (`/api/tuning`): the session of `sdwa5-dsp:tune` in the browser, with the check
  table, one proposal per step with its change table, predicted curve, apply after a confirmation, read-back,
  verify overlay and revert. While a take records, the page polls `/api/tuning/live` and draws the mic spectrum
  (and the reference on the device rig) and every analysed shot (`App\Tuning\Live`,
  `App\Measurement\LiveSpectrum`, `App\Measurement\WavTail`).
- `sdwa5-dsp:tune` steps 2, 3, 4, 6 and 7: `gains`, `eq <group>`, `level <A> <B> --offset`, `phase <A> <B>`
  (Allpass1 or Allpass2 search across the crossover) and `system` (averaged system EQ), with the band split
  `start --bands=3,2,2` and `--target`. `verify <step>` checks any step against its prediction.
- `tests/Tuning/RewValidationTest.php` (group `local-data`): the tuning predictor against Sepp's REW field data,
  with results in `docs/measurements.md`.

### Changed

- The Auto EQ leaves active Low Pass, High Pass, Allpass1 and Allpass2 bands among its owned bands alone: it
  neither bypasses them while measuring nor counts or writes them, and names them in its warnings.
- `tune discard` and the Tuning page refuse to end a session whose changes are not reverted (409).
- A missing tuning session is a client error (400 in the API).

### Fixed

- Tuning proposals lost their warnings.

## [1.2.0] - 2026-12-07

### Added

- `sdwa5-dsp:tune take`: the laptop rig plays the outputs of the simulated device in software on a sound card,
  records one mic and measures every shot of a take on one time base: relative delay, polarity, coherence and
  third-octave |H|, saved as JSON.
- `sdwa5-dsp:tune set <path>=<value>`: raw state writes through the bridge's guarded history op.
- Tuning sessions: `sdwa5-dsp:tune start`, `check` (step 1: dead, inverted, unclear polarity, late, swapped
  ways), `align` (step 5: delay and polarity of one group against another around their crossing), `apply` with a
  confirmation, `verify` against the predicted sum, `revert` to the backup, `status` and `discard`. The session
  backs up the whole state as a preset file and writes only through the guarded history op.
- `sdwa5-dsp:tune --rig=device`: the DSP's test tone per shot with a reference loopback, `--mic-map` for ways on
  other inputs.
- `docs/automation.md`: system tuning section; README usage lines and the `App\Tuning` namespace.
- `HistoryPatch::changes()`, `Playback::exclusive()`, `Recorder::start()`, `Transfer::points()`, `WavWriter`,
  periodic pink `Excitation`, `SoftwareOutputs` and `Duplex` playback with recording.

## [1.1.0] - 2026-10-05

### Added

- `sdwa5-dsp:filter-shapes` walks PEQ types, HPF and LPF slopes, delay and polarity on one output and compares
  each loopback measurement with the filter model.
- `App\Filter` models the 8x8's filters with `Biquad`, `Crossover`, `Prototype`, `BesselNorm`, `Section`, `Chain`
  and `Complex`.
- `App\Measurement\ShapeMatch` and `FilterCase` divide a setting's recording by the base recording and describe
  one setting.
- `tests/fixtures/filter-shapes.json` holds a walk of Out7, and `DeviceShapesTest` checks the model against it.
- docs/automation.md documents the command, and the README lists it.

### Changed

- The auto EQ fits with the 8x8's measured peak shape instead of the RBJ peaking biquad.
- `Playback::apply()` writes settings inside one run, so several recordings share the tone and one restore.
- `Solo` warns when every input an output takes is muted or at gain raw 0, because the test tone enters the inputs
  before their gain and mute.

### Removed

- The TODO entry about the old laptop clone.

## [1.0.0] - 2026-10-05

The project is renamed from trackdsp to sdwa5-dsp and published as `SdWa5/dsp`. It runs on the VIM3 at events,
so this is the first release with a stable major version.

### Added

- MIT license.
- A `legacy:` env var processor. Every `SDWA5_DSP_*` setting is also read under its old `TRACKDSP_*` name, and a
  set old name takes precedence, so an installation from before the rename keeps its `.env.local`.
- docs/vim3.md describes the migration of a board from the old names.
- TODO entry for a separate dark and light switch of the plots.
- The README names the vendor material that the MIT license does not cover, and says that the project is not
  affiliated with Thomann.

### Changed

- **Breaking:** the package is `sdwa5/sdwa5-dsp`, the command line `bin/sdwa5-dsp`, the console commands
  `sdwa5-dsp:*`, the settings `SDWA5_DSP_*`, the API header `X-Sdwa5-Dsp`, the ddev project `sdwa5-dsp`, and the
  deploy files, system user and paths on the board use `sdwa5-dsp`. The old console names stay as aliases and
  `bin/trackdsp` calls the new file until a later release.
- The editor's per-browser settings move to the `sdwa5-dsp-` prefix. A value stored under `trackdsp-` is read once
  and moved. The language cookie is `sdwa5_dsp_locale`, the old `trackdsp_locale` is still read, and choosing a
  language deletes it.
- The README, `composer.json` and the GitHub description name the gain riders, measurements and Auto EQ, and the
  README status no longer speaks of a branch.
- TODO.md: work left in an old clone is carried over to a fresh clone of `SdWa5/dsp` as a patch and never pushed.
- `.gitignore` covers the ddev router certificates in `.ddev/traefik/`.

### Removed

- The TODO item for the repository rename and description, which this release resolves.
- The folder path and the folder list from the vendor file dialog screenshots, and a private venue's network name
  from docs/vim3.md, in every version before publication.

## [0.87.0] - 2026-10-04

### Added

- Secret scanning with gitleaks over the working tree and the full history, as a CI job and in `.gitleaks.toml`.

### Changed

- The CI workflow runs on push and on demand with read-only permissions, and no longer on pull requests.
- The browser checks in `tools/` default to `https://trackdsp.ddev.site`, and `TRACKDSP_TEST_URL` overrides it.
- The WSL tools in `legacy/python/tools/` take the Windows home from `WIN_HOME`, falling back to the current user.
- The clone URL and the credits name the repository `SdWa5/dsp` and the handle GitiGlitzer.
- TODO.md records that `.prs` writing is decided, and that the vendor parity evidence, the `.prs` work and the
  meter red top wait for a session with the DSP.

### Removed

- The compare links at the end of this file, because the history was rewritten before publication and their
  commit hashes no longer exist.

## [0.86.0] - 2026-10-04

### Changed

- The Aux moved from the function page tabs to a channel tab of its own between In8 and Out1, as in Sub Control. It shows the mute dot and the changed triangle, whose click resets the Aux after a confirmation. It keeps its column in every link placement and hides with the Aux.

## [0.85.0] - 2026-10-04

### Added

- A click on a changed mark resets what it marks to the factory default. The bar of a field resets that field, and linked channels follow. The triangle of a channel tab resets the channel and its linked channels, and the bar of a page tab resets that page on every channel, both after a confirmation with the count. Names and link groups stay, and every reset is one undo step ("Reset setting", "Reset channel", "Reset page").

### Fixed

- The bars of changed page tabs stayed visible while "Mark changed settings" was off (0.84.0).

## [0.84.0] - 2026-10-04

### Added

- Display Settings > Changed settings switches the marks of changed settings and the counts on the page tabs off, each on its own, per browser. The tooltip of a tab follows them.
- FBQ shows the changed-setting bar.

### Changed

- An input gain counts as changed from 0 dB instead of from the factory's muting bottom step.
- Link membership no longer counts as a changed setting.
- A changed page tab shows its bar in a span of its own (`.tab__mark`).

## [0.83.0] - 2026-10-04

### Changed

- The channel pages hold Bands and Selected band in one PEQ section, which folds both at once. Each of them still folds on its own, and saved fold states stay as they were. The Panels list names them "PEQ / Bands" and "PEQ / Selected band".

## [0.82.0] - 2026-10-04

### Changed

- A gain muted by its lowest step alone looks apart from its Mute button. The Mute button is outlined in red instead of filled, as on the channel tab, and the gain knob becomes a red ring instead of a filled red knob.
- Changed settings are marked in violet instead of crimson, so a mark no longer reads as a mute, in both themes.

## [0.81.1] - 2026-10-04

### Changed

- "Mute hidden channels" never unmutes. Showing a channel again or switching the option off leaves its Mute as it is, so the browser keeps no record of the channels it muted.

## [0.81.0] - 2026-10-04

### Added

- While "One control per link group" is on, a note below the placement options, in Display Settings and in the Link dialog, says that the placement orders only the Matrix, the routing graph and the selector lists, since tabs, strips and EQ switches show one control per group. The grouping tooltip says the same.

## [0.80.0] - 2026-10-04

### Added

- "Mute hidden channels" under Channel Visibility, off by default and kept per browser. While it is on, hiding a playing channel mutes it on the device and showing it again unmutes it. A channel that was muted before it was hidden stays muted. Only that channel is written, not its link group, each change is one undo step, and a page load never mutes anything. It is the one display setting that writes to the device, and its tooltip says so.

## [0.79.0] - 2026-10-04

### Changed

- Sub Control, Group Control, the Aux routes, AutoMix and Camera Select and the Auto EQ outputs leave out hidden channels, as the matrix and the routing graph already do. Their group checkboxes still reach hidden members, and a group with no visible member loses its checkbox. Display Settings keeps every channel, so a hidden one can be shown again.
- The Auto EQ neither measures nor writes a hidden output. A checked hidden output keeps its box for when it shows again, and a start with hidden outputs only is refused with a message.
- The "Hidden channels" heading in Display Settings is now "Channel Visibility" ("Kanalsichtbarkeit").

## [0.78.1] - 2026-10-04

### Fixed

- The test helper that starts the real bridge waits until the bridge reports that it listens, not only until its socket file exists. A unix socket is bound and creates its file before it accepts connections, so a test could connect in between and get "Connection refused". The scripted bridge got the same fix in 0.68.0, which removed the cause of the `PlaybackTest` failure of 2026-10-03. A new test connects right after the start.

## [0.78.0] - 2026-10-04

### Changed

- The matrix orientation in Display Settings is a single choice of the matrix rows, "Outputs and Aux" or "Inputs and Aux", instead of the "Inputs as matrix rows" checkbox, as the Link matrix layout already is. Each option has its own tooltip.
- "One control per link group" gets its own heading in the Link Groups card, so it no longer reads as a fourth placement.

### Fixed

- The PHP display and tooltip tests follow the moved grouping checkbox and the matrix radio pair. 0.77.0 had left two of them failing.

## [0.77.0] - 2026-10-04

### Changed

- "One control per link group" moves from the Channels card of Display Settings to the Link Groups card, below the placement. A `channelview` controller now writes only the visibility or the grouping it holds, so the two cards cannot overwrite each other.

## [0.76.0] - 2026-10-04

### Added

- The Link Groups card of Display Settings chooses the Link matrix layout (lower half, upper half or full matrix). It shares the browser preference with the corner button of the Link matrix, and the channel display browser test checks both directions.

## [0.75.0] - 2026-10-04

### Added

- The Link matrices get a corner button like the routing matrix. It cycles the lower half with the column headers below it (the default), the upper half mirrored on the diagonal with the row headers on the right, and the full matrix. The choice is kept per browser.
- In a half a lit cell takes the later channel of its pair out of its group, so every member stays removable. The full matrix keeps the column rule.
- Pointing at a Link matrix cell or header fades every channel a click there would not change, as on the Matrix page.
- Unit tests cover the half layouts, the click rule and the hover focus, and the channel display browser test checks the layouts, cell alignment and gaps in every placement.

### Fixed

- Stacked placement leaves a gap in the Link matrix only before and after a link group, no longer before every unlinked channel. Header backgrounds stay out of the gap, as in the routing matrix.
- Empty and lit Link matrix cells share their top edge instead of sitting 1 px apart on the text baseline.

## [0.74.0] - 2026-10-04

### Added

- An Edit menu with Undo, Redo and Clear History, and the shortcuts Ctrl/Cmd+Z, Ctrl/Cmd+Shift+Z and Ctrl+Y, step through up to 100 device edits of the browser session. Entries name the action and setting, disabled entries explain why, and results are announced in a live region. Text fields keep their native undo.
- Each drag, wheel burst, committed text edit, toggle, reset, group selection, gain correction, copy, link change, preset or factory recall, applied preset file, Auto EQ Apply or Revert and manual rider change is one action. Linked members, including hidden ones, are recorded together.
- `POST /api/history` and the bridge `history` op replay one step. They check every expected value, link membership and affected rider setting before queueing anything, restore only changed fields and mask bits, and rebuild compound commands from the current state.
- Regression tests cover history grouping, branching, limits, unknown values, queue failures, every editable command family, routing bits 0, 7 and 8, changed link membership, guarded rider replay and mocked desktop/mobile menu, shortcut and conflict behaviour.

- A ddev `post-exec` and `post-composer` hook restarts the bridge daemon once its code changed since it started, unless device writes are queued.

### Changed

- Incoming bridge state is kept apart from optimistic browser edits, and the send queue reports batch outcomes. Rider ticks pause while replayed frames are written.
- Display preferences, navigation, incoming state, meters and automatic rider movements never create history entries. A reload, disconnect or target change clears history, as does a failed write whose result cannot be read back.

## [0.73.0] - 2026-10-04

### Added

- The Matrix routing graph edits direct input/output and Aux connections by dragging from either endpoint, with a connection preview, compatible targets and mouse, touch and keyboard controls. Matrix and Aux selectors update immediately through the existing routing commands.
- Double-clicking a graph connection removes it. Focused connections also support keyboard removal. Edits preserve unrelated routing bits and independent destination behavior.
- The TODO list records medium-priority editor-wide undo and redo work.

## [0.72.0] - 2026-10-04

### Added

- The Gain-page EQ overview can show separate Input, Output and Aux plots. Display Settings and the local Separate plots shortcut synchronize immediately and preserve curve selections, channel visibility, link-group selections and magnitude/phase preferences. Combined remains the default.
- Separate overview plots have canvas-specific hover highlighting, responsive columns, empty-state messages and redraw correctly after resizing or expanding their panel.

## [0.71.1] - 2026-10-04

### Fixed

- The Link dialog separates browser group-name fields into labelled Input and Output rows. Fields wrap within their side on narrow screens, matching Display Settings.

## [0.71.0] - 2026-10-04

### Added

- Display Settings provides a dedicated browser preference page for appearance, channels, link groups, meters, EQ plots, matrix orientation and panel expansion. Each settings section folds independently and remembers its browser state.
- English/German tooltips explain all Display Settings controls and section headings, including generated group-name fields, group selectors and shared panel choices.
- Linked input/output detail pages provide a synchronized browser-only link-group name field, preserving shared marks, name limits and individual device rename bindings.
- Channel names are editable in the Channels section through shared device controls, with the Names dialog retained as a synchronized shortcut.
- Shared preference notifications synchronize page controls with local shortcuts, including channel-specific EQ choices, overview selections and group names.
- Regression tests cover preference compatibility, malformed storage, session fallback, translated page inventory and mocked desktop/mobile synchronization.

### Changed

- Display Settings separates channel names into Input, Output and Aux rows, link-group names into Input and Output rows, and panel choices into page rows. Controls within each row wrap together on narrow screens.
- Selected band controls sit below PEQ Bands on input, output and Aux pages, retaining independent collapse controls.
- Display Settings has its own header-menu entry. Channels retains channel actions. The page replaces the channel-display modal and inline link and meter options.
- One control per link group also consolidates Display Settings visibility, Gain EQ overview selections and channel EQ options. Mixed-state group controls include hidden members, retain individual stored choices and stay available for hidden-group recovery.
- Display preferences preserve existing keys and defaults. Hidden channels remain independently configurable, and shared panel keys appear once.

### Fixed

- Channel-page titles omit repeated names. The group-name input occupies the title row without a duplicate label. Grouped pages show one ID/name field pair for every linked member below, including hidden members, with no repeated leader ID. Every device rename keeps its individual binding.
- Grouped channel tabs and Gain EQ overview switches show every member name, including hidden members. Live member renames refresh their captions and tooltips. Shared channel captions put all member IDs once before the names, with no repeated suffix; individual display remains unchanged.
- Link colours fill whole stacked group frames, including padding around compact selectors. Member controls remain readable, disabling colours removes the fill, and dimmed overview groups remain neutral.
- Hidden channels has its own heading. Its Input, Output and Aux columns match Gain EQ overview and Channel EQ plots; columns stack on narrow screens. Grouping and Show all retain separate rows. Group-name fields share link colours and icons in both entry points.
- Channel EQ settings follow shared link ordering and stacked group headings without hiding individual preferences.
- Browser-only EQ display controls and panel headers remain editable while offline.
- Browser preference writes remain readable for the current visit when storage is unavailable or rejects a write.

## [0.70.0] - 2026-10-03

### Added

- Channels offers browser display settings for individual input/output/Aux visibility and one processing control per link group.
- Input and output section headers offer independent Show all actions. The visibility dialog follows link colours, icons, ordering and stacked placement and provides mixed-state group visibility checkboxes.
- Hidden channel pages offer an inline warning, Unhide channel and Open Gain page actions.
- Additional mixed-state group selectors cover Aux routing, Sub/Group membership, AutoMix, Camera and Auto EQ outputs while retaining all individual choices.
- Regression checks cover browser preferences, sparse layouts, representative changes, masked group writes, translations and mocked desktop/mobile views.
- TODOs record grouped Bands/Selected band sections, directly accessible Aux compressor controls, draggable dynamics thresholds and configurable dynamics curve displays.

### Changed

- Processing strips, channel tabs and Gain EQ switches use the lowest visible linked member when grouping is enabled. Group EQ switches retain every member's curve-selection preference.
- Matrix and routing graph filter hidden endpoints while keeping individual visible channels and original group identities. Visible Aux keeps its independent bottom row; hiding it removes its displayed graph edges and unused bottom row.
- Group selectors live in link-group headers throughout the UI, including mixed visibility selectors in the display dialog. Labels show group names and icons; tooltips identify members. Grouping preserves individual channel order and stacked placement.
- Stacked channel tabs omit the repeated coloured group-edge shadow beneath their shared header.
- Channel pages place Bands, Selected band and Gain first, then HPF/LPF and channel-specific sections in a consistent order. HPF and LPF retain their vertical stack, and existing control bindings and collapse keys remain unchanged.
- Gate follow plots recover to a visible representative or display an empty state. Comp follow plots fall back to visible Aux when all outputs are hidden, or show an empty state when Aux is hidden too.

## [0.69.1] - 2026-10-03

### Fixed

- The Aux page places its compressor curve beside the threshold fader, with the Set button below the fader,
  using the same layout as output channel compressor sections.

## [0.69.0] - 2026-10-03

### Added

- Both matrix orientations include Aux as a source and destination, with its unsupported self-route disabled.
- One shared Aux input/output selector view serves the Aux page, Gain page and Sub Control dialog.
- Regression tests cover Aux routing masks, shared views, translations, hover focus and link placement.
- A UI configurability TODO records per-browser controls to hide unused input and output channels.
- A highest-priority TODO records placing the Aux compressor plot beside its faders.

### Changed

- The read-only routing graph places Aux between input and output columns in a separate bottom row, displays both route directions and keeps direct lines clear of its node.
- Hovering the central Aux node highlights its incoming and outgoing routes in both matrix and graph.
- Matrix change marks include Aux input selection, using the existing factory defaults.

## [0.68.0] - 2026-10-03

### Added

- File Open inspects JSON and vendor preset files without a bridge or device. A read-only preview keeps missing values unknown and live settings unchanged; applying the original file is a separate confirmed action.
- A vendor parity inventory maps the 22 tabs, 34 named forms and observed menus to controls and explicit evidence gaps.
- A local coverage checker validates the inventory, screenshot paths, source counterparts and generated report.
- Help builds RS232 packets locally with named documented commands and captured Group commands, including mute and matrix channel masks, plus raw CMD/data bytes.
- About shows the application version declared in composer.json.
- EQ Reset asks for confirmation before changing any band in the shared input, output and Aux editor.
- Show all filters labels every PEQ band and both crossover filters, independent of bypass, saved per channel in the browser. Labels show effective bypass and retain the selected crossover type. PEQ labels use the same bypass or flat-gain red as their knobs.
- The wheel over HPF/LPF points changes filter type while preserving bypass, using the existing linked-channel controls.
- Double-clicking PEQ, HPF and LPF points toggles individual bypass through the shared channel controls.
- Every fader restores its factory default on double-click, with the existing gain-unity overrides preserved.

### Changed

- The inventory audit is complete with 49 matched groups, 24 concrete unresolved outcomes and no confirmed implementation gap. The completion checker follows that outcome rule; individual evidence TODOs replace the umbrella item. The README describes measured coverage instead of claiming every vendor dialog exists. Connected-device audit checks are recorded separately as postponed work.
- A second vendor preset sample saved with EQ bypass, test tone and feet selected is byte-identical to the original fixture. The preset documentation records both samples and the user-observed offline reopening behavior. Test tone resets to its default while EQ bypass and delay unit stay unchanged.
- The Windows screenshot batch records file choosers, Group command boundaries, sibling EQ overlays and the separate channel-name and preset-name popups. Equivalent comparison in the existing EQ overview closes that audit item.

### Fixed

- The scripted test bridge waits for listener readiness instead of socket-file existence, avoiding reproduced startup connection refusals without consuming scripted status answers.

## [0.67.0] - 2026-10-03

### Added

- Stacked link groups in the routing graph get a head with their code and colour, as the stacked strips have
- Hovering a link group's bar in the matrix or its head in the routing graph brings out its channels and their
  connections in both

### Fixed

- The matrix group bars no longer reach into the gaps between groups
- The link group headers of the stacked strips span the whole block

## [0.66.0] - 2026-10-03

### Added

- The matrix on the Matrix page has a title and folds like the routing graph

### Changed

- Stacked, the matrix heads each link group with one bar and the routing graph frames it, so the group code shows
  once per group instead of on every channel

## [0.65.0] - 2026-10-03

### Added

- Hovering on the Matrix page shows in the matrix and in the routing graph alike. A cell or a line brings out its
  connection and its two channels, a channel itself and its connections

## [0.64.0] - 2026-10-03

### Added

- An output delay fader's knob turns red at 0, no delay

## [0.63.1] - 2026-10-03

### Changed

- Band 1's point on the EQ curve is orange instead of red

### Fixed

- A band's point and a HPF or LPF square on the EQ curve turn red as well while they do nothing

## [0.63.0] - 2026-10-03

### Added

- The selected band's knobs turn red while the band is bypassed or a Peak or shelf sits at 0 dB, a HPF or LPF knob while its Bypass is on

## [0.62.0] - 2026-10-03

### Added

- With stacked link placement, pointing anywhere at a link group's block in the EQ overview picks out the group's curves

## [0.61.2] - 2026-10-03

### Fixed

- The grey single-filter curve stays after dragging a band point or a fader, until a click lands elsewhere

## [0.61.1] - 2026-10-03

### Fixed

- Clicking into a field of a PEQ band's row selects that band

## [0.61.0] - 2026-10-03

### Added

- Pointing at a PEQ band's point, row or faders, or at the HPF or LPF, shows that filter alone and greys out the other filters

## [0.60.0] - 2026-10-03

### Added

- While a PEQ band, the HPF or the LPF is being edited, the EQ curve shows that filter alone in grey with its area shaded

## [0.59.0] - 2026-10-03

### Added

- The EQ overview draws linked channels in one colour, the link group's while link colours show
- Pointing at a curve or a switch in the EQ overview greys out every other curve and switch outside its link group

## [0.58.0] - 2026-10-03

### Added

- Mag and Phase checkboxes on every EQ curve and on the EQ overview show the magnitude, the phase or both, kept per channel

### Fixed

- The phase axis is labelled in degrees from -180° to +180° instead of dB
- The phase includes the HPF and LPF, so a crossover turns it through the plot
- The phase wraps from -180° to +180° without a line across the plot

## [0.57.2] - 2026-10-03

### Added

- Screenshots of the vendor editor's fader ranges and defaults in `tools/shots/ranges/`

### Fixed

- The compressor release fader starts at 1 ms instead of 10 ms, as in the vendor editor
- The Aux compressor's attack fader ends at 200 ms and its release fader at 999 ms, as in the vendor editor's Aux dialog
- The AutoMix and Camera threshold faders start at -50 dB instead of -90 dB, as in the vendor editor
- The echo delay fader ends at 400 ms instead of 1000 ms, as in the vendor editor
- A delay shown in metres or feet uses 343.5 m/s instead of 343 m/s, as the vendor editor does

## [0.57.1] - 2026-10-02

### Fixed

- The gate threshold fader ends at +20 dB instead of 0 dB, as in the vendor editor

## [0.57.0] - 2026-10-02

### Added

- The knobs of a compressor's threshold, ratio, attack and release faders turn red while the compressor is off (ratio 1:1.0 or threshold +20 dB), with the reason in the tooltip

## [0.56.0] - 2026-10-02

### Changed

- A gain fader's knob also turns red while the gain sits at the bottom, and only the knob turns red, no longer the filled track
- Sliders draw their own track and knob, with the filled part following the value (`assets/lib/range.js`)

## [0.55.0] - 2026-10-02

### Removed

- Knee fader on the Comp page, the output tabs, the Aux page and in the Aux compressor dialog, with its tooltip and the `knee` value format
- `--knee` option of `trackdsp:compressor`, which now always sends back the knee byte the device holds

## [0.54.0] - 2026-10-02

### Added

- Orange Limit lamp above the red top of every output meter, lit while byte 51 of the meter reply has the output's bit set, with "Limiter working" in the tooltip
- `limiting` field in the bridge's meters event and `Matrix::parseLimiting()`
- Limiter column in `trackdsp:meters`
- The simulated device sets the limiting bit of an output whose compressor works and whose level reaches its threshold

## [0.53.0] - 2026-10-02

### Added

- Gate curve above the strips of the Gate page and compressor curve above the strips of the Comp page, input level against output level with the threshold as a red dot, as in the vendor editor. The plot follows the strip touched last and folds like the other panels
- A small curve beside the faders of the Gate group of every input tab and the Comp group of every output tab, in the Comp group of the Aux tab and beside the faders of the Aux compressor dialog
- `assets/lib/dynamics.js`, with tests, and tooltips and titles in English and German

## [0.52.0] - 2026-10-02

### Added

- The knob of a gain fader turns red while its channel is muted, on the Gain page, the channel and Aux tabs, in Sub Control and Group Control, with a tooltip line in English and German, the way a gain at its lowest step lights the Mute button

## [0.51.0] - 2026-10-02

### Added

- A dashed mark on every meter at the gate threshold of an input or the compressor threshold of an output and the Aux, with the threshold in the meter's tooltip
- Meters in the Channels menu, which shows or hides the mark and by default limits it to a gate above -90 dB and a compressor off 1:1.0 below +20 dB, kept in the browser, in English and German
- `assets/lib/meters.js` and `assets/lib/meterview.js`, with tests
- `TODO.md` item to check that every feature of the vendor editor exists in trackdsp

## [0.50.0] - 2026-10-02

### Added

- `TODO.md` item in Protocol, which checks on the device whether EQ bypass also takes out the HPF and LPF

## [0.49.0] - 2026-10-02

### Added

- Mag and Phase above the EQ overview on the Gain page, which switch every shown curve between magnitude and phase as on a channel tab. The overview stays a view, so it has no drag hint

## [0.48.0] - 2026-10-02

### Changed

- EQ Bypass on the channel and Aux tabs is red while it is on, like the Bypass of a band
- While EQ Bypass is on, the Bypass of every PEQ band shows red too, with a tooltip in English and German that EQ Bypass does it, as Mute does for a gain at its lowest step

### Added

- `bandBypassed()` in `assets/lib/eq.js`, with a test

## [0.47.3] - 2026-10-02

### Fixed

- The Bands panel of the input, output and Aux tabs has a border and a legend like the groups beside it, and its table still scrolls inside it on a narrow window

## [0.47.2] - 2026-10-02

### Fixed

- The EQ overview on the Gain page draws the Aux curve, dotted in a colour of its own, and has a switch for it after the outputs, in its legend and its tooltip in English and German

## [0.47.1] - 2026-10-02

### Fixed

- The fields of the Auto EQ Setup and Fit steps and of the gain rider dialog follow their labels instead of sitting at the far edge of their grid cell

## [0.47.0] - 2026-10-02

### Added

- Gate group on every input tab, with the threshold, attack and release of the Gate page
- Comp and Delay groups on every output tab, with the compressor and the 1:1.0 gain warning of the Comp page and the delay and its unit of the Delay page
- Aux compressor strip on the Comp page, after the outputs, with the Aux meter
- Aux strip in Sub Control, between the input and the output strip, on the Gain page and in the Sub Control dialog, with the Aux gain, meter, mute and the inputs that feed the Aux
- Tooltips for the new groups, in English and German, and the Sub Control tooltip names the Aux

### Changed

- The gate faders of an input sit in a template of their own, which the Gate page and the input tab share

## [0.46.1] - 2026-10-02

### Fixed

- A stacked link block on the Comp, Gate, Delay and Gain pages grows no wider than its strips can fill, so it no longer leaves an empty strip's width beside its members
- The buttons of the 1:1.0 gain warning on the Comp page show their whole text, and the second one goes to a line of its own when both do not fit

## [0.46.0] - 2026-10-01

### Added

- `TODO.md` section Editor, whose item links crossover points between outputs, the frequency and optionally the slope

## [0.45.0] - 2026-10-01

### Added

- Demo button in the connection dialog, which switches the bridge to the simulated device, with a tooltip in English and German

### Changed

- The target field of the connection dialog no longer names `demo` in its placeholder, and it stays empty while the bridge is on the simulated device
- The connection menu hint and the dialog tooltip name the demo

## [0.44.1] - 2026-10-01

### Fixed

- The footer shows tooltips on the preset number, the preset name and the Store and Recall buttons, in English and German
- The top bar shows tooltips on the device ID and the Online, Offline or Demo button

## [0.44.0] - 2026-10-01

### Added

- `TODO.md` section First, whose item checks the laptop clone for uncommitted Automation work before anything there continues

## [0.43.0] - 2026-10-01

### Fixed

- Save preset file stores the running gain riders in the JSON, and Open preset file brings them back. A file without riders, a vendor `.prs` file or one saved before this version, stops them. A rider with a bad setting refuses the file before anything is written

### Added

- Bridge op `riders`, which replaces every running rider with a given list

## [0.42.0] - 2026-10-01

### Changed

- Gain riders belong to a preset. Storing a user preset keeps the running riders for its slot, and recalling it brings back exactly those. A slot stored without riders or before this version recalls with none, like the factory default. The riders file holds `{"riders": [...], "presets": {...}}` and still reads the plain list of earlier versions
- The store and recall dialogs and their tooltips say that the gain riders go with the preset

## [0.41.0] - 2026-10-01

### Changed

- A gain rider is one for its link group: starting, changing or stopping it on any member does so for every member, which all show "Rider on" with the same settings. Inputs linked after their riders started take the settings of the rider on the lowest input. The dialog title names the group
- Recalling the factory default (F00) stops every gain rider. A user preset keeps them
- Linking keeps each channel's own name, and the confirmation says so

### Fixed

- A linked channel that moved to another link group kept its old settings, because its flags stayed 0 and no copy of the new master was sent

## [0.40.0] - 2026-10-01

### Added

- A gain rider on a linked input rides its whole link group as one: the power mean of the members' meters, the same gain written to every member, and a pause when somebody else changes any member's gain. A second rider in the same group stands by. The status line names the members, and every other member reads "Ridden with In3"
- A tooltip on every section and dialog title, for example EQ overview, Input, Output, EQ curve, Routing graph, the Auto EQ steps and every dialog of the menu

### Changed

- A setting changed on a linked channel goes to every channel of its group on every page, so linked channels follow in demo mode too. Besides mute, phase, mode and +48V, this now covers gain, gate, compressor, delay, FBQ, PEQ bands, high and low pass and EQ bypass. Only the name stays per channel
- The 1:1.0 fix buttons fix every output of a link group
- "Keep level" says how far it falls short where the level at 1:1.0 lies beyond +12 dB, for example "(+12.0dB, 9.3 dB short)" for an output at +12 dB

## [0.39.0] - 2026-10-01

### Added

- "Keep threshold" above the 1:1.0 fix buttons: ticked, both buttons set only 1:1.1 and leave the threshold as set, so levels above it get compressed slightly. Kept in the browser and shared by every output

### Removed

- The 1:1.0 warning on the output strips of the Gain page. It stays on the Comp page

## [0.38.0] - 2026-10-01

### Added

- Names for link groups, up to 12 characters, typed in the Link dialog. A name replaces the code (L1, L2 …) on the channel tabs, the group headers, the Link matrix, every channel label and the routing graph, and is cut short where a badge runs out of room. It is kept in the browser and keyed by the group's side and lowest channel (`linkName()` and `linkNameKey()` in `assets/lib/link.js`)

### Changed

- The menu option "Group code" is now "Group code or name", and the heading "Link display" no longer names the channel tabs and the Link dialog only
- The routing graph nodes are wider, so a group name fits next to the channel name

## [0.37.0] - 2026-10-01

### Added

- The link display (code, icon, colour) shows on every channel label inside the pages, as on the channel tabs. The Link dialog leaves it out, since it shows the groups being edited
- The link placement applies inside the pages: the strips of Gain, Gate, Comp and Delay, the EQ overview switches, the route buttons of Sub Control, Group Control and the Aux, the Auto EQ outputs, the matrix and the routing graph. Stacked gathers a group under one header, strips form a block that runs across, and the matrix leaves a gap around each group (`linkplace_controller.js`, `linkPlacement()` and `linkGaps()` in `assets/lib/link.js`)

### Changed

- The link display settings live in `assets/lib/linkview.js`, so every section follows a change at once

## [0.36.0] - 2026-10-01

### Added

- Routing graph next to the matrix: In1-In8 and Aux on the left, Out1-Out8 on the right, a line per connection coloured by its source. Hovering a channel brings out its lines. It folds like the other panels (`routing_controller.js`, `assets/lib/routing.js`)

## [0.35.0] - 2026-10-01

### Changed

- Page tabs show their changed-setting count as a badge next to the name instead of a corner triangle. Before, the count was only in the hover text

## [0.34.1] - 2026-10-01

### Fixed

- The two 1:1.0 fix buttons looked alike. Each now names the gain it sets, for example "Exact gain (-6.0dB)" and "Keep level (-8.0dB)"

## [0.34.0] - 2026-10-01

### Added

- Stacked channel tabs: each link group column gets a header with the group's code, icon and colour, and its hover text names the members

### Changed

- Stacked channel tabs: the members of a group share the column height equally, on a common row count for inputs and outputs (`lcm()` in `assets/lib/link.js`). A group member shows its link mark in the header instead of on its tab

## [0.33.1] - 2026-10-01

### Fixed

- Factory default (F00) in demo mode: the simulated device now restores `resources/factory_config.bin`. Before, it only changed the preset number and kept every setting

## [0.33.0] - 2026-10-01

### Added

- Tooltips on the controls of the browser editor in English and German, with what a control does and its unit. A widget finds its tooltip by its state path (`editor.tip.*`), so a fader shows the same one on every page and in every dialog
- Tooltips on the panels and dialogs whose names are abbreviations or vendor terms: FBQ, HPF, LPF, PEQ, Selected band, Sub Control, Group Control, AutoMix, Effect, Camera and the Aux compressor and source
- `EditorTooltipTest` checks that every tooltip text reaches a control in both languages

### Changed

- A switch keeps its tooltip when the device reports no value or the gain mutes the channel. The state message goes on a line above it

### Removed

- The TODO item for tooltips

## [0.32.0] - 2026-10-01

### Added

- Every function page tab shows a corner triangle and a changed-setting count when its controls differ from factory defaults.
- The Auto EQ tab tracks output PEQ settings and bypass state even without a measurement session.
- Page-mark tests cover each page, reset to defaults, unknown values and display preferences.

### Fixed

- Node test files are excluded from AssetMapper so test-only imports cannot break public asset serving.

## [0.31.0] - 2026-10-01

### Added

- The browser editor supports English and German through Symfony Translation catalogues.
- Help > Language offers English, Deutsch and Automatic with a persistent browser cookie.
- The editor chooses its language from the menu cookie, `TRACKDSP_LOCALE`, the browser header, then English.
- Locale precedence, catalogue parity, translated rendering and browser translation helpers have regression tests.
- Translation YAML checks run in CI. A GitLab test configuration is adapted from the sibling Symfony project.

### Changed

- Browser control labels, confirmations, connection messages and rider status use the selected language.
- The translated muted-gain display also parses back to mute.

## [0.30.1] - 2026-10-01

### Changed

- "Shape per group" in the link display settings is now "Icon per group"

## [0.30.0] - 2026-10-01

### Added

- "Shape per group" in the link display settings, combinable with the code, which then shows the code and the shape next to each other (`linkMark()` in `link.js`)
- The link display settings below the two Link matrices too, in step with the Channels menu (`_linkview.html.twig`)
- Stacked placement in the Link dialog: each link group is a block with one header naming its members, with a gap before each further group (`linkUnits()` in `link.js`)

### Changed

- The Link matrices follow the placement after every click and every settings change, not only when the dialog opens
- A colour per group without the code no longer brings a shape along. A browser that stored the code switched off gets the shape switched on

## [0.29.0] - 2026-10-01

### Added

- "Keep level" next to the 1:1.0 fix on the output strips: it moves the gain to the level the output had at 1:1.0 before it sets 1:1.1 from +20 dB (`heardGain()` in `scale.js`)

### Changed

- The 1:1.0 fix button is now "Exact gain", and the warning names the setting both buttons use

## [0.28.0] - 2026-10-01

### Added

- TODO item for change marks on every page tab

### Changed

- The Link dialog is a channel x channel matrix per side instead of a dropdown per channel. A cell links its row and column channel and merges their groups, a lit cell takes the column channel out of its group (`toggleLink()`, `normalizeGroups()` in `link.js`). A group lights as a block with its code, colour or shape, and with the placement side by side or stacked its members are moved next to each other when the dialog opens

### Removed

- `groupsFromPartners()` and `partnersFromGroups()`, which only the dropdowns used

## [0.27.0] - 2026-10-01

### Added

- "Open preset file" also reads a `.prs` file saved by the vendor editor (`Device::fromVendorPreset()`). `/api/upload` tells it from a trackdsp JSON file by its magic. The file carries no test tone, delay unit and EQ bypass, so the upload leaves them on the device as they are
- The vendor file layout in `docs/protocol.md`, and the sample file as `tests/fixtures/vendor/SdWa5_Default_Preset_3_DSPs.prs`
- TODO item for showing the routing as a graph next to the matrix

### Changed

- `Device::$delayUnit` may be null for unknown, and `allFrames()` then sends no delay unit
- The editor uploads the chosen file as it is instead of as text, so a binary file arrives intact

### Removed

- The TODO item for an offline mode: the editor starts in demo mode, and opening a preset file there sets it up without a device

## [0.26.0] - 2026-10-01

### Added

- Folds on the channel and Aux pages: the EQ curve, the band table, and each group beside it (Selected band, HighPass, LowPass, FBQ, Gain, Comp, AutoMix, Effect, Camera, Select). The channel pages share their fold keys, so they fold together

## [0.25.0] - 2026-10-01

### Added

- Placement of linked channels in the Channels menu: in channel order, side by side, or stacked per link group, where the members of a group share one column of the channel tabs (`linkLayout()` in `link.js`)
- The Link dialog shows the group code, colour and shape like the channel tabs and arranges its cells by the same placement

### Changed

- Link dialog: each dropdown lists the other seven channels of its side with their names, and links chain into groups (`groupsFromPartners()`, `partnersFromGroups()`). This replaces the group numbers of 0.24.1
- A stored "Linked channels side by side" becomes the placement "side by side" (`linkView()`)

## [0.24.2] - 2026-10-01

### Changed

- Matrix: the Out headers sit on the right (outputs as rows) or at the bottom (inputs as rows), so the In headers are always left or on top and the signal runs from In to Out. The corner button moves with them

## [0.24.1] - 2026-10-01

### Changed

- Link dialog: the dropdowns name the link groups L1-L4 like the channel tab badges, and the note says they pick a group, not a channel

## [0.24.0] - 2026-10-01

### Added

- Warning on the output strips of the Comp and Gain page while an output runs at compressor ratio 1:1.0 with a gain other than 0 dB, with a button that sets 1:1.1 from +20 dB (`gainwarning_controller.js`, `exaggeratesGain()` in `scale.js`)
- `warnings` in the answers of `/api/autoeq/start` and `/api/autoeq/record`, listed on the Auto EQ page, and the same warnings printed by `trackdsp:autoeq` before it measures (`AutoEq::warnings()`)

### Changed

- `Solo::exaggeratedGain()` holds the 1:1.0 check that `trackdsp:measure` already used, and `Solo::EXACT_RATIO`/`EXACT_THRESHOLD` are public

### Removed

- The TODO item for flagging an output at compressor ratio 1:1.0 with a gain

## [0.23.0] - 2026-10-01

### Added

- EQ overview at the top of the Gain page: the EQ curves of every input (solid) and output (dashed) in one plot, from `eqoverview_controller.js`. A switch per channel shows or hides its curve and only changes the plot, as in the vendor editor. The hidden curves are kept in the browser, and the panel folds

### Removed

- The TODO item for an EQ overview on the Gain page

## [0.22.0] - 2026-10-01

### Added

- Link display options in the Channels menu, each on its own and kept in the browser: the group code (L1, L2 …), a colour per group, and linked channels side by side on the channel tabs. A colour without the code comes with a shape per group
- `linkOrder()` in `assets/lib/link.js`, the tab order with linked channels next to each other

### Changed

- The gap between the input and the output tabs goes before the first output shown, rather than before the ninth tab

### Removed

- The TODO item for a configurable link display

## [0.21.2] - 2026-10-01

### Added

- A TODO item for tooltips on the controls of the browser editor, above all for abbreviations

### Fixed

- The rider dialog's highest gain follows "Allow a highest gain above 0 dB": up to +12 dB with it and 0 dB without, and a higher value drops to 0 dB when the box is cleared. Before, the form took a boost that the bridge then refused

## [0.21.1] - 2026-10-01

### Changed

- A Mute button lights up while its channel's gain is at raw 0, on the Gain page, the channel pages and the Aux page. Only the display changes, the mute flag is not written

## [0.21.0] - 2026-10-01

### Added

- Foldable panels: Input, Output, Sub Control and Group Control on the Gain page and the four steps of the Auto EQ page fold down to their title, from `collapse_controller.js`. Folded panels are kept in the browser
- `fold` macro in `templates/editor/_widgets.html.twig` for the title button of a foldable panel

### Removed

- The TODO item for collapsible sections

## [0.20.0] - 2026-10-01

### Added

- The corner cell of the matrix is a button that swaps rows and columns, with the inputs as rows. The choice is kept in the browser
- `assets/lib/prefs.js` for view preferences kept in the browser, with tests

### Changed

- The theme choice goes through `assets/lib/prefs.js`, under the same storage key as before

### Removed

- The TODO item for the matrix swap

## [0.19.0] - 2026-10-01

### Added

- Sub Control next to the channel strips and Group Control below them on the Gain page

### Changed

- The Sub and Group Control strips come from one partial, `templates/editor/_subgroup.html.twig`, for the dialogs and the Gain page

### Removed

- The TODO item for Sub and Group control on the Gain page

## [0.18.3] - 2026-10-01

### Added

- A TODO item for a button in the matrix corner that swaps rows and columns

### Fixed

- In the Link and Names dialogs a channel name now sits next to its control, and the gap of 24px falls between the cells

## [0.18.2] - 2026-10-01

### Added

- TODO items for a configurable link display, Sub and Group control on the Gain page, and collapsible sections

## [0.18.1] - 2026-10-01

### Added

- A TODO item for an EQ overview on the Gain page

## [0.18.0] - 2026-10-01

### Added

- `Scale::GAIN_MUTED` in PHP and `GAIN_MUTED` in `assets/lib/scale.js`, gain raw 0
- `RiderSettings::LOWEST_GAIN_DB`, -59.5 dB
- `trackdsp:gain` warns when the value is gain raw 0, which mutes the channel
- The browser editor accepts "mute" as a gain value
- A TODO item to check on the device that gain raw 0 mutes an output and the Aux

### Changed

- The browser editor shows a gain at raw 0 as "Muted" instead of -60.0 dB, and the channel tab of such a channel gets a hollow mute dot
- `trackdsp:status` reads the whole configuration and shows `MUTED(gain)` for a channel whose gain is at raw 0
- The gain rider's lowest gain is -59.5 dB. A rider with a lower `min` is refused, and a saved one is skipped with a warning when the bridge starts
- The rider dialog allows -59.5 dB as the lowest value for the lowest and highest gain
- The README names `TRACKDSP_TRUSTED_HOSTS` for a ddev with another `project_tld`

### Removed

- The TODO item for gain raw 0

## [0.17.0] - 2026-09-30

### Added

- `trackdsp:bridge --target-file`, by default the socket path with `.target.json`. Every `connect` and `disconnect` saves the target and whether the bridge should be connected there, and a start without `--target` takes both from it
- `demo` in the bridge status, true while the target is the simulated device
- The editor shows "Demo" instead of "Online" and a banner while the bridge is on the simulated device, from `assets/lib/connection.js`
- A TODO item to rename the repository and give it a description

### Changed

- The ddev daemon starts the bridge with `TRACKDSP_TARGET=demo` rather than `--target=demo`, so the saved target wins over it

### Fixed

- After a restart of the ddev web container the bridge came back on the simulated device instead of the device the editor had chosen, and writes went to the demo without a warning

### Removed

- The TODO item for the bridge coming back on the demo target

## [0.16.0] - 2026-09-29

### Added

- `trackdsp:measure --reference=<ch>` prints the transfer function of every other recorded channel against the reference loopback, with delay, polarity, coherent range and third-octave bands of magnitude, phase and coherence, on live recordings and on `--wav` files. The JSON file holds it per channel under `transfer`, and `reference_input` names the reference
- `App\Measurement\TransferFunction`, a dual-channel FFT in two passes with the sub-sample delay from the analytic impulse response
- `App\Measurement\Transfer` for the result and the `Polarity` enum
- `Fft::transform()` and `Fft::inverse()` for complex signals
- `FittedBand::phaseAt()` gives the phase of the RBJ peaking filter
- `Signals::delay()` delays a test signal by a fractional or negative number of samples
- `App\Measurement\Jit` switches PHP's JIT on for `trackdsp:measure` and `trackdsp:autoeq`, which makes their FFTs about twice as fast
- `.ddev/php/jit.ini` reserves the JIT buffer in ddev and leaves the JIT off for every other process
- `docs/automation.md` and `docs/measurements.md` describe the transfer function and its first results on the bench and speaker recordings
- TODO items for localization, the JIT on the VIM3 and the phase in the Auto EQ plot

### Changed

- `Fft::power()` is built on `transform()` and gives the same values

### Removed

- The TODO item to measure a transfer function

## [0.15.2] - 2026-09-29

### Added

- `docs/measurements.md` covers the auto EQ and the gain rider on the device

### Removed

- The TODO item to verify the gain riders and the auto EQ on the device, which both passed

## [0.15.1] - 2026-09-29

### Added

- `docs/measurements.md` covers the speaker and amplifier tests with one Tecnare, one Flexy, one SKRAM and one Achenbach 18, the noise floor and hum of the amplifiers, the mic matching and the SPL offset

## [0.15.0] - 2026-09-29

### Added

- `trackdsp:measure --restore` replays the restore file that a crashed measurement left behind
- `App\Measurement\Interrupt` and `Interrupted`. `trackdsp:measure` and `trackdsp:autoeq` set the flag on Ctrl+C and SIGTERM
- `Playback::restoreFile()` and `Playback::recover()`, and the constructor arguments `$reconnectTimeout` (30 s) and `$interrupt`
- The scripted test bridge can reject writes with a bridge error code

### Changed

- A measurement saves its restore frames and the settings of the paused gain riders to `<socket>.measure.restore.json` before the setup and deletes the file only after a clean restore. No measurement starts while the file is there
- The setup and the test tone go to the bridge in one write, and so do the tone and the restore
- When both the recording and the restore fail, the error names both and keeps the first one as previous

### Fixed

- A setup write that failed or timed out skipped the restore, although the bridge still applies a write whose client has gone
- A device that dropped off during a recording kept the test tone on and the other outputs muted. The restore now waits up to 30 s for the reconnect and sends the frames again
- Ctrl+C cut the settle short and the recording started anyway. It now skips the recording, drops one that ends after the signal and ends the remaining positions of the auto EQ
- A failing restore replaced the error of the recording, so the reason of the first failure was lost

## [0.14.0] - 2026-09-29

### Added

- `Scale::dbToMeter()` and the constants `Scale::METER_ZERO`, `METER_PER_DOUBLING` and `METER_FLOOR`
- `docs/measurements.md` covers the mirror image of a working compressor at every ratio, the meter calibration, the limiter onset and the frequency dependence of the threshold, and `docs/protocol.md` documents the meter scale

### Changed

- Meter levels are calibrated decibels on the scale of the compressor threshold, with 128 steps per doubling and 0 dB at 15906. A 1 kHz sine at unity gain reads -27.8 dB, the level at which a limiter holds it. `trackdsp:meters`, the browser meters, the bridge's meter events and the gain rider use the new scale, so a rider target or silence level saved in `<socket>.riders.json` before this version means something else now and needs to be set again
- The gain rider judges silence on the level before the gain, which is the meter level minus the gain, and counts a meter at its floor as silence at any gain
- The meters of the demo device move between -40 and -10 dB

### Fixed

- The meter levels came from a formula that did not fit the device. An idle input read -6.0 dB, the test tone -0.2 dB and a real step of 8.1 dB showed as 0.7 dB
- The gain rider stopped raising the gain after a loud source. A quiet source that followed read below the silence level at the gain the loud one left behind, so the rider took it for a pause and held the gain

## [0.13.1] - 2026-09-29

### Added

- `docs/measurements.md` with the setup, the commands and the results of the first loopback measurements of the UMC1820 and the 8x8
- `trackdsp:measure` warns about a played output at compressor ratio 1:1.0 whose gain is not 0 dB, and counts such a gain as not flat on the reference output

### Fixed

- A `--trim` of `trackdsp:measure` on an output at compressor ratio 1:1.0, the factory setting, came out stronger than asked (-20 dB as -23.4 dB, +6 dB as +9.7 dB) and added the spectrum mirrored at 24 kHz. Such an output now runs at 1:1.1 from +20 dB for the recording and gets its compressor back afterwards
- `trackdsp:measure` analysed the first milliseconds of a recording, where the UMC1820 sometimes starts with a click. A muted input read -75.5 instead of -108.7 dBFS, and the peak and the crest factor of quiet signals were wrong. The analysis now leaves out the first 100 ms
- The device model did not read the test tone frequency, which the 8x8 keeps at footer byte +50. The editor showed 1 kHz whatever the device held, and every restore of `trackdsp:measure` and the auto EQ wrote 1 kHz back

## [0.13.0] - 2026-09-29

### Added

- `trackdsp:measure` plays the device's test tone (pink or white noise, a sine or none) on some outputs alone or on every output as set, while a reference output keeps playing for the loopback. It records inputs of the interface and prints RMS, peak, crest factor, clipped samples and third-octave bands, absolute or relative to one input, with warnings about what can mislead a recording. The recording and a JSON file of the results stay in `var/measure/`, and `--wav` analyses an existing recording without the bridge
- `App\Measurement\Playback`, `Solo`, `TestTone` and `Levels`, `App\Model\Links`, and `Spectrum::bands()` for third-octave levels in dBFS
- `trackdsp.measure_dir` parameter

### Changed

- The auto EQ plays and restores through `Playback`, which `trackdsp:autoeq`, the Auto EQ page and `trackdsp:measure` share. The lock `<socket>.measure.lock` replaces the page's `record.lock` in the auto EQ directory

### Fixed

- The auto EQ started the settle and the recording before the device had taken the bypass and the test tone, since the bridge answers a write once it is queued. It now waits until the bridge has sent every write
- `trackdsp:autoeq` and the Auto EQ page could record at the same time, because only the page took a lock

## [0.12.0] - 2026-09-28

### Added

- ALSA in ddev: `.ddev/config.alsa.yaml` installs alsa-utils and `.ddev/docker-compose.alsa.yaml` binds the host's `/dev/snd` and allows the ALSA devices only, so the auto EQ records inside ddev, also after replugging the interface
- `TRACKDSP_CAPTURE_DEVICE`, the capture device of `trackdsp:autoeq`, the auto EQ API and the Auto EQ page when none is given. The page lists it also when `arecord` does not see it
- `RecorderDeviceTest` in the PHPUnit group `device`, a one-second recording from `TRACKDSP_TEST_CAPTURE`

### Fixed

- A one-channel recording through plughw averaged every input of a multichannel interface, so the auto EQ with the mic on input 1 of a UMC1820 recorded all ten inputs at -20 dB each. arecord now captures two channels at least

## [0.11.0] - 2026-09-28

### Added

- USB in ddev: `.ddev/docker-compose.hidraw.yaml` mounts the host's `/dev` at `/run/host-dev` and allows the hidraw devices, so the bridge and the command line in the web container reach an 8x8 on the laptop's USB, also after replugging
- `TRACKDSP_HIDRAW_SYSFS` and `TRACKDSP_HIDRAW_DEV` set where the USB search looks

### Changed

- The udev rule is now `udev/70-trackdsp.rules`. Remove an installed `99-trackdsp.rules`

### Fixed

- The udev rule gave the desktop user no access, because its number came after systemd's `73-seat-late.rules`
- The discover test found a real USB device on the machine running the tests

## [0.10.0] - 2026-09-28

### Added

- The browser editor marks every setting that differs from the factory default, with a bar on the control and a corner triangle on its channel tab or the Aux tab
- Preset occupancy: `Matrix::presetOccupancy()`, `preset_stored` in the device state, a "Stored" column in `trackdsp:presets`, and empty slots in the store and recall dialogs, which cannot be recalled
- `trackdsp.factory_config` parameter and `App\Model\FactoryDefaults`

### Changed

- The bridge re-read also reads the preset occupancy (50 steps)
- Storing a preset in the device state also makes it the active preset and puts its name into the header, like the device

### Fixed

- A preset recall or store waits up to 3 s for the ACK instead of 0.15 s per try over USB, since the device answers only after its flash work
- The store and recall dialogs showed the name of the neighbouring slot

## [0.9.0] - 2026-09-28

### Added

- `resources/factory_config.bin`, the configuration read after a factory reset

### Changed

- `trackdsp:compressor` takes every value not given from the compressor on the device and needs at least one value

### Fixed

- A preset file upload also writes the EQ bypass of the inputs, outputs and Aux, the Aux name, Sub control, Group control, the delay unit and +48V when the file knows it, and ends with an activate. A file without groups leaves the groups of the device alone
- An uploaded preset file with a value outside the device's range gets a 400 instead of a 500
- Save preset file in the browser editor shows an error in the error line instead of opening a JSON page when no device is connected

### Removed

- The DJ and 1:1 buttons on the output and Aux compressors
- `--dj` of `trackdsp:compressor`

## [0.8.0] - 2026-09-28

### Added

- `resync` in the bridge status, the progress of a running re-read

### Changed

- The bridge re-reads the device one request per loop pass and answers clients in between, instead of blocking every request for about 3.3 s over USB. Writes during the re-read are applied again to its result
- Over USB a request waits 0.15 s per attempt and is tried up to 5 times instead of 1 s and 3 times, since the 8x8 loses about one request per 0.2 to 0.3 s of continuous traffic
- The VIM3 bridge unit re-reads every 60 s again instead of every 600 s

## [0.7.0] - 2026-09-27

### Added

- Khadas VIM3 appliance setup in `deploy/vim3/` (bridge unit, PHP-FPM pool, Caddyfile, login banner, env template), the Ethernet role switch `sdwa5-wan-dhcp` for the Deco WAN port, and `docs/vim3.md` with the off-grid network and power cut measurements

## [0.6.0] - 2026-09-27

### Added

- Auto EQ page in the browser editor: setup, recordings per position or WAV upload, mic calibration, fit with a plot of the measurement, target, EQ and prediction, apply, verify positions with the bands on, revert and a list of backups
- `/api/autoeq` endpoints for the auto EQ steps, with the session kept in `var/autoeq/session.json`
- Gain riders run inside the bridge: socket ops `ride` and `unride`, `POST /api/ride` and `/api/unride`, the settings in the bridge status and the live values in the `meters` event
- The bridge keeps the gain riders in `<socket>.riders.json` (`--riders-file`) and starts them again after a restart
- Rider button, status line and settings dialog per input on the Gain page
- DJ and 1:1 buttons on every output compressor and the Aux compressor
- Channel names next to the channel ID wherever the ID appears in the browser editor
- Channel tabs with the mute state and the link group, a Tools menu and a theme switch for auto, light and dark
- Typed fader values with units, a double click resets gain and delay faders
- Peak hold and a clip mark on the meters
- `trackdsp:ride --list` and `--stop`

### Changed

- `trackdsp:ride` starts or changes a rider in the bridge and returns, instead of riding while it runs
- The auto EQ pauses the gain riders while it records, and waits the settle time before every recording instead of only the first one
- `trackdsp:autoeq` and the browser session share the measure, backup, apply and revert steps in `App\AutoEq\AutoEq`
- The Matrix page is a grid table with the channel names as headers
- Strips fill the page width and wrap on narrow screens, and the PEQ panel keeps the gain beside the filters

### Removed

- `trackdsp:ride --dry-run` and `--duration`

## [0.5.0] - 2026-09-27

### Added

- Browser editor at `/` with the Gain, Gate, Comp, Delay, Matrix and Aux pages, a page per input and output with the EQ curve, live meters and dialogs, built on AssetMapper and Stimulus without a build step
- Browser code tests with `node --test`, run by `composer ci` and a GitHub Actions job
- `trackdsp:discover` and `POST /api/discover`: device search on USB and on TCP 9761 of the local networks or `TRACKDSP_DISCOVERY_NETWORKS`, with devices whose connections are all in use listed as busy by their MAC prefix
- Target `auto`: the first device found, USB before the network. It is the new default of `TRACKDSP_TARGET`
- API writes need the header `X-Trackdsp`, and `TRACKDSP_TRUSTED_HOSTS` limits the host names the app answers to
- `trackdsp:ride`: gain rider that keeps an input at a target level through the bridge, with slew limit, deadband, gain window, silence freeze and a pause after manual changes
- `trackdsp:compressor`: sets the output or Aux compressor, `--dj` for a DJ default of 1:4 from -6 dB, 10 ms attack, 200 ms release
- `trackdsp:autoeq`: supervised auto EQ with pink noise, `arecord` measurement at several mic positions, mic calibration, target curves, a PEQ fit in raw device steps, backup, confirmation before writing and `--revert`
- FFT, WAV reader, Welch spectrum in fractional-octave bands and calibration file reader in `App\Measurement`
- `docs/automation.md`

### Changed

- A TCP connect timeout explains that the device accepts no new connection while all of them are in use
- `trackdsp:info` and the bridge report the address actually connected to, also for the target `auto`

## [0.4.0] - 2026-09-25

### Added

- `trackdsp:bridge`: owns the device connection and serves it over a unix socket with JSON lines, merges repeated writes to the same target, re-reads the device after preset changes and periodically, polls meters for subscribers and reconnects after errors
- JSON API `/api/status`, `state`, `write`, `connect`, `disconnect`, `refresh`, `upload`, `download` with an allow-list of write commands and range checks
- Server-sent events `/api/events` with `status`, `state` and `meters`, relayed from the bridge
- `DeviceState`: applies write commands to a cached configuration and keeps +48V, working status, test tone frequency and device ID
- The simulated device stores presets and restores them on recall, and answers the preset occupancy
- ddev runs the bridge as a daemon of the web container
- `docs/bridge.md`

### Changed

- The simulated device applies writes through `DeviceState`. A channel copy now also copies the mute state

## [0.3.0] - 2026-09-25

### Added

- Symfony 7.4 project on PHP 8.4 with ddev, php-cs-fixer (Symfony standard), PHPStan level 8, PHPUnit and a GitHub Actions workflow
- Protocol library: frame codec, stream reassembly, opcodes, channel indices, scales, value labels and builders for every editor command
- Transports for TCP 9761, Linux hidraw and a simulated device, hidraw discovery by USB VID/PID and a target factory
- `Matrix` client with reply matching, retries with session re-init and reads of info, IP, presets, configuration, groups and meters
- Device model of the 1277-byte configuration with JSON preset files compatible with the Python editor
- Console commands `trackdsp:info`, `presets`, `status`, `gain`, `mute`, `unmute`, `phase`, `route`, `dump`, `meters` and the `bin/trackdsp` short form
- Replay test that rebuilds all 4830 editor frames of the USB captures byte for byte
- `docs/protocol.md` as the English protocol reference, including the connect replies of `22` and `2C`

### Changed

- The Python implementation moved to `legacy/python/`
- `captures/README.md` and the udev rule comments are in English

## [0.2.0] - 2026-09-24

### Added

- Python library `trackdsp`: frame codec, USB (hidraw) and TCP transports, client, command builders and configuration model
- PySide6 editor with the Gain, Gate, Comp, Delay, Matrix, Aux and per-channel pages, menus, presets and live meters
- Command line `trackdsp`, Linux installer, udev rule and desktop entry
- `PROTOCOL.md` with the commands and the configuration layout
- Windows tools used for the protocol discovery (GUI automation, USBPcap captures)
- USB captures, test logs and screenshots of the vendor editor

