# Gain rider, compressor, auto EQ and measurements

Three tools take routine level and EQ work off the operator. Each of them works from the browser editor and
from the command line. The gain riders run inside the bridge (`sdwa5-dsp:bridge`). The auto EQ writes through
the bridge, so the browser editor stays usable at the same time. The compressor command talks to the device
directly. A fourth command, `sdwa5-dsp:measure`, checks outputs one at a time with the test tone and prints
levels and third-octave bands. It runs on the command line only. `sdwa5-dsp:tune` tunes groups of outputs in
steps, from a laptop with one mic or on the DSP itself.

## Gain rider

In the browser, the Gain page has a **Rider** button under every input. It opens the settings, and **Start
rider** hands them to the bridge. A line under the button shows what the rider does right now, for example
"Riding -3.4 dB", "At its limit", "Silent, holding" or "Paused after a manual change". **Stop rider** leaves the
gain where it is.

A rider on a linked input rides its whole link group as one. It takes the power mean of the members' meters,
so a stereo pair with panned material keeps its balance, and writes the same gain to every member. A member
whose gain differs when the rider starts is set to the rider's gain. A change to any member's gain by somebody
else pauses the rider, and once the pause ends the other members follow that gain.

The rider is one for the whole group. Starting, changing or stopping it on any member does so for every member,
which all show **Rider on** with the same settings, and the dialog title names the group ("Gain rider · In3 +
In4"). The rider on the lowest input rides, and the others stand by, so they never take each other's writes for
manual changes. Inputs linked after their riders started take the settings of the rider on the lowest input, and
a member without a rider gets one. Unlinked again, every member keeps riding on its own with those settings. The
status line of the leading rider names its members ("Riding -3.4 dB · In3+In4"), and every other member reads
"Ridden with In3".

Riders belong to a preset. Storing a user preset keeps the running riders for its slot, and recalling it brings
back exactly those, which take the preset's gains as they come. A slot stored without riders, or stored before
0.42.0, recalls with none, and so does the factory default (F00), so the factory gains stay as they are. The
bridge keeps the riders of every slot in its riders file next to the running ones, so they survive a restart.
A preset stored in the vendor editor or on the front panel carries no riders.

A preset file carries its riders as well. Save preset file writes the running riders into the JSON, and Open preset
file replaces the running riders with the ones in the file. A file without riders, a vendor `.prs` file or one
saved before 0.43.0, stops them.

```bash
bin/console sdwa5-dsp:ride in1                              # ride In1 towards -18 dB
bin/console sdwa5-dsp:ride in1 --level=-20 --min=-12 --max=0   # a second call changes the settings
bin/console sdwa5-dsp:ride --list                           # running riders with gain, level and status
bin/console sdwa5-dsp:ride in1 --stop
```

The rider reads the meters and adjusts the input gain of one channel so that its long term level stays at the
target. It is meant for a DJ input whose level changes from track to track, not for fast dynamics. That is the
compressor's job.

The riders run in the bridge, so they keep working without a browser and after the command has ended. The
bridge polls the meters while a rider runs, also without a client. It keeps the settings in
`<socket>.riders.json` (`var/bridge.riders.json` by default, `--riders-file` changes it) and starts the riders
again after a restart. The auto EQ and `sdwa5-dsp:measure` pause the riders while they record and start them
again afterwards.

| Option | Browser field | Default | Meaning |
|---|---|---|---|
| `--level` | Target level | -18 | target level in meter dB |
| `--min`, `--max` | Lowest gain, Highest gain | -20, 0 | gain window in dB, from -59.5 dB, since -60 dB is gain raw 0 and mutes the channel. It never leaves the window, and a gain outside it only moves back in |
| `--allow-boost` | Allow a highest gain above 0 dB | off | needed for `--max` above 0 dB |
| `--slew` | Fastest change | 0.5 | largest change in dB per second |
| `--average` | Averaging time | 5 | averaging time in seconds (power average) |
| `--deadband` | Leave alone within | 1 | no change while the average is this close to the target |
| `--silence` | Hold below | -45 | below this level before the gain the gain is frozen, so a pause between tracks does not pull it up |
| `--hold` | Pause after a manual change | 30 | seconds the rider pauses after somebody else changed the gain |

A gain change that did not come from the rider (browser editor, vendor editor, another command) counts as a
manual override. The rider adopts the new gain and pauses for the hold time. The device meters show the level
after the gain, and the rider compensates its average for every step it writes. For the same reason it judges
silence on the level before the gain, which is the meter level minus the gain. A quiet track after a loud one
therefore gets raised, even where the gain the loud track left behind puts its meter level below the silence
level. A meter at its floor counts as silence at any gain, since gain raw 0 reads the same as no signal. A muted
input is no pause. Its meter still shows the level, because the mute acts after it, so the rider keeps the
gain right for the moment the input is unmuted.

## Compressor: `sdwa5-dsp:compressor`

```bash
bin/console sdwa5-dsp:compressor out1,out2 --ratio=4 --threshold=-6 --attack=10 --release=200
bin/console sdwa5-dsp:compressor out1,out2 --threshold=-10
bin/console sdwa5-dsp:compressor aux --ratio=limit --threshold=-3
```

The 8x8 has compressors on the outputs and the Aux only. The command sets one or more values on several
compressors at once: `--ratio` (`4`, `1:4` or `limit`), `--threshold` (-90..20 dB), `--attack` and `--release`
in ms. At least one value must be given. Every value left out keeps what the device holds for that compressor,
so `--threshold=-10` changes only the threshold. The byte called knee has no option and always keeps the device's
value, because the vendor editor has no control for it and its meaning is unmeasured.

At ratio 1:1.0, the factory setting, the 8x8 applies every output gain but 0 dB more strongly than set and adds
the spectrum mirrored at 24 kHz (see [Solo](#solo)). The browser editor flags such an output on its strip on the
Comp page, with two buttons that set 1:1.1 from +20 dB. That never compresses below the output ceiling and keeps
the gain exact. The other compressor values stay as they are. Each button names the gain it sets, for example
"Exact gain (-6.0dB)" and "Keep level (-8.0dB)" for an output at -6 dB. With **Keep threshold** ticked, the
buttons set only 1:1.1 and leave the threshold where it is, so levels above it get compressed slightly. The
browser keeps that choice for every output.

- **Exact gain** keeps the gain value, so the output now plays at the level its fader shows. An output set to
  -6 dB that played at -8.2 dB gets 2.2 dB louder.
- **Keep level** first moves the gain to the level the output had at 1:1.0, from the model
  10 · log10((A² + A⁴) / 2) of [Measurements](measurements.md#output-gain-at-compressor-ratio-110). The model
  lies within 0.5 dB of the measurement up to +9 dB set. Above about +6 dB set that level lies beyond +12 dB, and
  the gain stops at +12 dB. The button then says how far the output falls short, for example "Keep level
  (+12.0dB, 9.3 dB short)" for an output at +12 dB, whose level at 1:1.0 the model puts at +21.3 dB. A muted
  gain stays muted.

On a linked output both buttons fix every output of the link group.

A gain that differs only in its value cannot fix 1:1.0 on its own, because the 8x8 also mirrors the signal at
24 kHz there, and that image is only gone at exactly 0 dB.

## Auto EQ

The auto EQ runs from the **Auto EQ** page of the browser editor or from `sdwa5-dsp:autoeq`. Both do the same
measurement and the same fit, described below.

### In the browser

The page leads through four steps. Every step is one request to `/api/autoeq`, and the session lives in
`var/autoeq/session.json`, so a reload of the page loses nothing.

Start and every recording answer with `warnings` about the chosen outputs, which the page lists above the steps
until the next answer. An output at compressor ratio 1:1.0 with a gain other than 0 dB is warned about, because
the fit would try to correct its exaggerated gain and its image above 24 kHz. `sdwa5-dsp:autoeq` prints the same
warnings before it measures. Neither refuses to measure.

1. **Setup.** Choose the outputs, the capture device (preselected from `SDWA5_DSP_CAPTURE_DEVICE`), the mic
   input, the seconds per position, the noise before each recording and the bands to use. Starting saves a
   backup of the device.
2. **Measure.** **Record position** plays the pink noise, records and analyses one position. The recording
   runs on the server, so `arecord`, the interface and the mic belong to the machine the web server runs on.
   **Upload WAV** takes a recording made elsewhere instead. **Load** reads a mic calibration file.
3. **Fit.** Set the target (flat or a tilt) and the limits, then **Fit**. The plot shows the measurement,
   the target, the EQ and the predicted result, the table the bands. Fitting again with other limits needs no
   new measurement.
4. **Apply and verify.** **Apply** writes the bands. **Record verify position** then measures with the bands
   on, and the next fit shows it as the verified curve next to the prediction. **Revert to backup** restores
   the PEQ of the outputs, **End session** ends it. Recordings and backups stay, the backups are listed at the end of
   the page with a Revert button each.

A target file (`file:`) is available on the command line only, so the web page cannot read files of the
server.

| Method | Path | Body | Does |
|---|---|---|---|
| GET | `/api/autoeq` | – | `{session, recorder, devices, device, backups}`: `recorder` is false without `arecord`, `device` is `SDWA5_DSP_CAPTURE_DEVICE` |
| POST | `/api/autoeq/start` | `{"outputs": [8, 9], "bands": 7, "device": "default", "mic_channels": [5, 6], "seconds": 8, "settle": 2}` | backup, new session. The older `"mic_channel": 1` is still accepted. Without `device` it records from `SDWA5_DSP_CAPTURE_DEVICE` |
| POST | `/api/autoeq/record` | `{"verify": false}` | records one position, blocks until done, 409 while another measurement runs on the bridge |
| POST | `/api/autoeq/upload?name=&verify=1` | a WAV file of up to 64 MB | adds it as a position, as a verify position with `verify=1` |
| POST | `/api/autoeq/remove` | `{"index": 0}` | removes one recording from the fit, its file stays as `….dropped-1.wav` |
| POST | `/api/autoeq/calibration` | "frequency dB" lines, empty to remove | sets the mic calibration |
| POST | `/api/autoeq/fit` | `{"target": "flat", "low": 60, "high": 16000, "max_boost": 3, "max_cut": 9, "max_q": 5, "tolerance": 1}` | fits, the result has the bands and the curves |
| POST | `/api/autoeq/apply` | – | writes the bands of the last fit |
| POST | `/api/autoeq/revert` | `{"backup": "backup-<time>.json"}`, the session's backup without it | restores the PEQ |
| POST | `/api/autoeq/discard` | – | ends the session, its recordings stay |

Every answer except `GET` carries the session as `{"session": ...}`. Errors are `{"error": "..."}` with 400,
409 (no device, or a measurement running), 500 (the recording failed), 503 or 504 as in the rest of the API.

### On the command line: `sdwa5-dsp:autoeq`

```bash
bin/console sdwa5-dsp:autoeq out1,out2 --device=plughw:CARD=UMC1820,DEV=0 --mic-channel=1 --positions=3
bin/console sdwa5-dsp:autoeq out1,out2 --device=plughw:CARD=UMC1820,DEV=0 --mic-channel=5,6 --positions=3
bin/console sdwa5-dsp:autoeq out1,out2 --cal=ecm8000.txt --target=tilt:-1 --apply
bin/console sdwa5-dsp:autoeq out1,out2 --wav=var/autoeq/measure-20260927-120000-1.wav
bin/console sdwa5-dsp:autoeq out1,out2 --revert=var/autoeq/backup-20260927-120000.json
```

The auto EQ is supervised and runs before the show, not during it. One run does this:

1. Saves the device state as a preset file `backup-<time>.json` in `--dir` (default `var/autoeq`).
2. For each of `--positions` positions it saves the restore to a file (see [Restore](#restore)), pauses the
   gain riders, bypasses the PEQ bands it owns on the
   chosen outputs (bands 1 to `--bands`) and starts the device's pink noise on every routed output. Keep the
   level safe before starting. With more than one position it asks before each recording.
3. Waits until the device has taken these writes, lets the noise settle for `--settle` seconds (default 2) and
   records the measurement mic with `arecord` for `--seconds`.
4. Switches the test tone back, restores the bands and starts the riders again.
5. Analyses the recordings and averages them.
6. Fits peaking bands to the target and prints them with the deviation before and after.
7. Writes the bands only with `--apply` or after a confirmation, whose default is no. Unused owned bands are
   set flat and bypassed. Without a write, the original bands are restored.

The tone and the bands are restored when a recording fails. Ctrl+C before or during a recording puts them back,
skips the recording and ends the remaining positions. See [Restore](#restore) for a device that drops off. `--revert` restores the PEQ of the outputs from a backup. `--wav` analyses existing
recordings instead of measuring and leaves the device untouched until the write.

Only one measurement runs on a bridge at a time. The Auto EQ page, `sdwa5-dsp:autoeq` and `sdwa5-dsp:measure`
share the lock `<socket>.measure.lock` (`var/bridge.measure.lock` by default), and the one that comes second
fails with "Another measurement is running on this bridge".

### Measurement

- One or two mono measurement mics on inputs of the interface, `--mic-channel` counts from 1. With two
  (`--mic-channel=5,6`) both record at once and each position's spectrum is their power average. One
  calibration file applies to both, so use a matched pair. `--device` is the ALSA
  capture device, by default `SDWA5_DSP_CAPTURE_DEVICE`, and `arecord -l` lists them. Recordings are 48 kHz,
  32 bit, with two channels at least. Asked for a single channel, plughw averages every input of a multichannel
  interface into it, while from two channels up it copies them one to one.
- `--cal` reads a calibration file with "frequency dB" lines (the usual format of mic calibration files,
  header lines are skipped) for the first mic, `--cal=<input>:<file>` for another one; it is repeatable, and each
  mic loses its curve before the mics are averaged. Without it a mic is taken as flat. The browser page keeps one
  file that applies to the average.
- The analysis is a Welch power spectrum (16384-point FFT, Hann window, 50 % overlap) summed into
  1/6-octave bands on a 24-points-per-octave grid from 20 Hz to 20 kHz. Pink noise reads flat.
- Several positions are averaged in the power domain, which evens out room modes at single spots.
- ddev has `arecord` and the host's sound cards (`.ddev/docker-compose.alsa.yaml`). Inside ddev `default` is
  the laptop's own codec, so `.env.local` names the interface in `SDWA5_DSP_CAPTURE_DEVICE`. PipeWire has to
  let go of the card first, `pactl set-card-profile <card> off`.

### Fit

| Option | Default | Meaning |
|---|---|---|
| `--target` | flat | `flat`, `tilt:<dB per octave>` (pivot 1 kHz) or `file:<path>` with "frequency dB" lines |
| `--low`, `--high` | 60, 16000 | range to correct in Hz |
| `--bands` | 7 | bands it owns, from band 1 up. An active Low Pass, High Pass, Allpass1 or Allpass2 band among them stays as it is, is not bypassed while measuring, and is named in the warnings |
| `--max-boost` | 3 | largest total boost at any frequency in dB |
| `--max-cut` | 9 | deepest cut of one band in dB |
| `--max-q` | 5 | narrowest cut. Boosts are never narrower than Q 2 |
| `--tolerance` | 1 | deviations up to this size are left alone |

Only the shape counts. The measurement is shifted to the target's mean level first, and the output gain is
not touched. Every new band goes to the largest remaining deviation, with its width taken from where the
deviation falls to half. After each band all bands are refined in raw device steps (1/30 octave, 0.1 dB, one
Q step), so nothing is lost when they are written. Frequency and Q, and gain and Q, also move together, so a cut
can narrow and deepen in one step. When every band is placed, each band in turn is taken out, the rest refined
and a new band placed on the largest remaining deviation; the exchange stays when it lowers the deviation. Then a
band whose removal raises the RMS deviation by less than 0.05 dB goes, so no band is spent on the flank of
another or stacked on one that does the same.

Peaks are cut as measured. A dip counts only as far as it survives 1-octave smoothing. Narrow dips are
usually room cancellations that more power cannot fill, so boosting them wastes headroom. The filter model
is the 8x8's own peak at 48 kHz, which the loopback walk of `sdwa5-dsp:filter-shapes` measured (`App\Filter\Biquad`).
A boost has its poles at the band's frequency with the band's Q, so a band is wider than the RBJ peak of the
same Q. Measure again after writing to verify the fit.

The fit plot also draws the phase of the fitted bands together (`eq_phase`, degrees, ±180° on the ±18 dB
scale), so the phase cost of a correction shows next to its magnitude.

## Measurements: `sdwa5-dsp:measure`

`sdwa5-dsp:measure` plays the device's test tone on some outputs through the bridge, records inputs of the
interface and prints their levels and third-octave bands. With `--reference` it also prints the transfer
function of every channel against the reference loopback. It is meant for checking the measurement chain, the
8x8 and the speakers one output at a time. Every recording stays in `--dir` with a JSON file of its results,
so it can be analysed again later. A running realtime analyzer hands the interface over to the recording and
follows it ([Realtime analyzer](#realtime-analyzer)), so its live capture never makes a take fail as busy.

```bash
bin/console sdwa5-dsp:measure out3 -c 1,2,6 --trim=-20             # pink noise on Out3 alone, Out8 keeps playing
bin/console sdwa5-dsp:measure out7 -c 5,6 --relative=6             # a loopback against the reference loopback
bin/console sdwa5-dsp:measure out3 -c 1,6 --reference=6            # delay, polarity and phase of Out3 at mic 1
bin/console sdwa5-dsp:measure out7 -c 5 --signal=sine:100          # level of a 100 Hz sine
bin/console sdwa5-dsp:measure -c 1 --signal=none                   # generator off: noise floor and hum
bin/console sdwa5-dsp:measure -c 1,2,5,6 --wav=var/measure/stage1-loopback.wav   # no bridge needed
```

The argument names the outputs to play, and every other output is muted for the recording. Without it every
output plays as set. One run does this:

1. Takes the measurement lock, reads the device state from the bridge and plans the solo (see [Solo](#solo)). Every frame of the setup
   and of the restore is built before the first write.
2. Saves the restore to a file, pauses the gain riders, mutes the other outputs, sets the compressor of a trimmed output at ratio 1:1.0 to
   1:1.1 from +20 dB, trims the played ones and unmutes a played output that is muted. 0.2 s later it starts the
   test tone in a write of its own: with the tone in the same write, outputs about to be muted still played a
   burst of it (measured in the hall on 2026-12-17, `Playback::QUIET`).
3. Waits until the device has taken these writes, fades the played outputs in over `--fade` seconds, lets the
   tone settle for `--settle` seconds and records `--seconds` from `--device`.
4. Fades the played outputs out, switches the tone back to what it was and, 0.2 s later when the tone has died
   away, puts the gains, the compressors and the mutes back and starts the riders again. This also happens when the recording fails. Ctrl+C before or during the recording skips it
   and puts the device back.
5. Prints the levels and the bands, with `--reference` also the transfer functions, and saves the recording
   and its JSON file in `--dir`. `state` in that file holds the settings of the 8x8 before the take.

`App\Measurement\Measurer` does the take and its analysis for the command and the editor. It holds two channels in memory
at most, so that a long take with several mics fits PHP-FPM's memory limit.

| Option | Default | Meaning |
|---|---|---|
| `-c`, `--channels` | 1 | inputs of the interface to record and analyse, counted from 1, for example `1,5,6` |
| `-d`, `--device` | `SDWA5_DSP_CAPTURE_DEVICE` | ALSA capture device, recorded as for the auto EQ (see [Measurement](#measurement)) |
| `--signal` | pink | `pink`, `white`, `sine:<Hz>` or `none`. A sine takes the nearest of the device's 31 frequencies (20 Hz to 20 kHz in third octaves) and is refused more than 1/6 octave away from it. `none` switches the generator off, so whatever arrives at the analog inputs plays |
| `--trim` | 0 | dB added to the gain of every played output except the reference. Each output is trimmed from its own gain and held within -60..+12 dB. A trimmed output at compressor ratio 1:1.0 runs at 1:1.1 from +20 dB for the recording, see [Solo](#solo) |
| `--allow-boost` | off | needed for a positive `--trim` |
| `--reference-output` | out8 | output that keeps playing, unmuted and untrimmed, so that every recording also holds its loopback. `none` plays the outputs given and nothing else. At the event pass `--reference-output=out7`, because OUT8 drives the Achenbach there |
| `--seconds` | 10 | recording length in whole seconds, 2 at least |
| `--settle` | 2 | seconds of tone before the recording |
| `--fade` | 0.5 | seconds over which the played outputs, not the reference, step from -60 dB to their gain after the tone starts and back before it stops, in steps of 0.05 s, each taken by the device before the next. Without it the abrupt onset overshot the steady tone by 1 to 3.4 dB on the SKRAM in the hall (`tools/hall/pop-capture.php`, 2026-12-17). `0` for none. The wizard's device rig fades the same way |
| `--cal` | – | mic calibration file for the first recorded channel, or `<channel>:<file>`. It can be given once per channel and corrects the bands only |
| `--relative` | – | shows the other channels relative to this input |
| `--reference` | – | input that records the reference loopback, recorded also when `--channels` lacks it. Every other recorded channel gets its transfer function against it, see [Transfer function](#transfer-function) |
| `--wav` | – | analyses this recording instead of measuring, without the bridge. The JSON file is written only with `--save` |
| `--save` | `measure-<time>` | base name of the recording and its JSON file in `--dir`. An existing file is never overwritten |
| `--repeats` | – | takes a set of this many takes named `<save>-r1`, `-r2` and so on, see [Take sets](#take-sets). Needs `--save`, and `--reference` for the comparison |
| `--reason` | – | why a set has fewer than three takes |
| `--restore` | – | replays the restore file a crashed measurement left behind and stops, see [Restore](#restore) |
| `-s`, `--socket` | `SDWA5_DSP_BRIDGE_SOCKET` or `var/bridge.sock` | bridge socket |
| `--dir` | `var/measure` | directory for recordings and results |

Symfony Console reads `-c=1,5,6` as `=1,5,6`. Write `-c 1,5,6` or `--channels=1,5,6`.

### Take sets

`--repeats=3 --save=tops-before --reference=6` takes a set (`App\Measurement\MeasureSet`): one countdown, then the takes
under one measurement lock. A set leaves these files, never overwrites one and never deletes one:

| File | Content |
|---|---|
| `<set>-8x8.bin` | the 8x8 before the first take |
| `<set>-rN.wav`, `<set>-rN.json` | recording and result of take N |
| `<set>-rN.context.json` | CPU temperature and load before and after, the mixer, and from the Event page also event, mic places, amplifier, note, tuning session and the DCX2496's sha256 |
| `<set>.set.json` | takes, verdict, warnings, flag and note |

- The verdict (`App\Measurement\Agreement`) compares the takes per mic in third-octave bands from 40 Hz to 16 kHz, each
  band against the reference input, so that a change of the noise itself cancels. Bands more than 12 dB below the
  loudest one do not count. The set is accepted when no band differs by more than 1 dB between two takes.
- Takes of 10 s often differ by more than that at 40 to 50 Hz, so a set takes 20 s.
- The 8x8 is read again after every take. A setting that changed ends the set with an error that names it. A set that
  ended early keeps its takes and has no verdict.
- Fewer than three takes need `--reason`. A set is refused before any sound when a file of its name exists or the disk
  lacks room for it.
- The command exits 1 when the set is not accepted or ended early.

### Solo

- Linked outputs play together. Asking for `out2` plays Out1 and Out2 when the two are linked, and the command
  says so. Every member gets its own mute and gain frame.
- A played output that is muted plays for the recording and is muted again afterwards.
- At compressor ratio 1:1.0, the factory setting, the 8x8 applies every output gain but 0 dB more strongly
  than set and adds the spectrum mirrored at 24 kHz ([Measurements](measurements.md#output-gain-at-compressor-ratio-110)).
  A trim at -20 dB would act as -23.4 dB and lift the top octave by several dB. So a trimmed output at 1:1.0
  runs at 1:1.1 from +20 dB for the recording, which never compresses below the output ceiling and keeps the
  gain exact, and it gets its own compressor back afterwards. The command says so in a note.
- A linked reference output is refused, and so is a reference output among the played ones.
- Warnings name what can make a recording misleading. These are a played output without a routed input, a
  compressor on a played output, a played output at 1:1.0 whose own gain is not 0 dB, an output group or the
  sub control that mutes or lowers a played output, an Aux that takes inputs and is not muted, a test tone that
  was already on, and a reference output that is not flat (PEQ, HPF, LPF, compressor, a gain off 0 dB at 1:1.0,
  delay or inverted phase).

### Levels and bands

- The analysis leaves out the first 100 ms of every recording. The UMC1820 sometimes starts a capture with a
  click shorter than 5 ms, up to -16 dBFS on a line input that is silent afterwards, which would spoil the
  levels of quiet inputs.
- The levels are in dBFS. The table shows RMS, peak, the crest factor (peak minus RMS) and the samples at full
  scale (|x| ≥ 0.9999). A full-scale sine reads -3.01 dBFS RMS. Silence reads "silent", which is -200 dB in
  the JSON file. A warning names every input that clipped or delivers digital silence.
- The bands are the 31 third octaves of the test tone from 20 Hz to 20 kHz. They come from a Welch power
  spectrum with a 65536-point FFT (Hann window, 50 % overlap), so that the 20 Hz band gets enough bins. Their
  powers add up to the RMS level of everything between 17.8 Hz and 22.4 kHz.
- `--relative` shows the difference to that input, for the RMS in the level table and per band in the band
  table. The difference between two inputs includes the difference of their preamp gains, so compare two
  outputs recorded on the same pair of inputs.
- The JSON file holds the settings of the run (signal, played outputs, reference output, trims, notes,
  warnings, seconds, settle) and per channel the levels, the calibration file and the bands, rounded to
  0.01 dB.

### Transfer function

`--reference` names the input that records the reference output's loopback, for example IN6 for Out8. The
reference has to be one of at least two recorded channels. Every other channel then gets its transfer function
against it, on a live recording and on a `--wav` file alike. The interface records both inputs with one clock,
so no drift correction is needed.

- The analysis is a dual-channel FFT (`App\Measurement\TransferFunction`). Welch's method with Hann windows and
  50 % overlap gives the auto spectra Gxx and Gyy and the cross spectrum Gxy. The transfer function is
  H = Gxy / Gxx and the coherence is γ² = |Gxy|² / (Gxx · Gyy). Both signals of a segment go through one
  complex FFT.
- The first pass uses 65536 points and finds the whole-sample lag from the peak of the cross correlation with
  SCOT weighting, Gxy / √(Gxx · Gyy), within ±682 ms. Unlike H it does not raise the bins above a low-passed
  way's band, where a weak mic records only noise. The second pass shifts the reference by that lag and computes H and γ² with 16384 points, which gives
  bins of 2.9 Hz. It averages up to 32 segments, about 2.8 s of the recording, and refuses fewer than 8,
  because the coherence of a few segments reads too high. A recording of 2 s is enough for a lag up to about
  350 ms.
- The delay is the peak of the envelope of the analytic impulse response. Every bin counts by its coherence, so
  bins without signal add no noise. The envelope is evaluated on a grid of 1/8 sample around the peak and
  refined with a parabola. Without a peak at least 20 dB above the envelope's median there is no delay. The
  delay covers everything between the two inputs, which means the output path past the loopback, any delay set
  on the output, the processors and amplifiers in the chain and the air.
- The polarity comes from the phase of the analytic impulse response at the peak. It reads normal within ±45°
  of 0°, inverted within ±45° of 180° and unclear otherwise. For a way that is coherent over fewer than
  3 octaves, the command adds a note. There the peak gives the group delay of that band, and the way is aligned
  by its phase in the crossover region instead.
- The phase leaves out the measured delay, so a pure delay reads 0° at every frequency. Without a delay it leaves
  out the whole-sample lag.
- The bands are the third octaves of the level bands. Each gives the power mean of |H| in dB, the phase of the
  coherence-weighted mean of H/|H| and the mean γ². A band's phase is hidden below a mean γ² of 0.5.
- The summary names the widest run of adjacent bands with γ² of 0.5 or more as the coherent range, which is the
  band a way plays in, and the mean γ² inside it.
- A reference that clips or is silent gives a warning and no transfer functions, while the levels and the bands
  still count. A reference below -50 dBFS RMS gives a warning, since the interface noise then lowers the
  coherence.
- The magnitude includes the difference between the preamp gains of the two inputs, like `--relative`. Compare
  outputs recorded on the same pair of inputs.
- The JSON file names `reference_input` and holds per channel a `transfer` with the lag, the delay in samples
  and in ms, the delay the phase leaves out (`aligned`), the onset, the polarity, the phase and the ratio of the
  peak, the mean coherence, the coherent range, the segments, the warnings and the bands.
- The onset is the first envelope maximum within 6 dB of the peak, searched up to 20 ms before it, in whole
  samples. It differs from the delay where a reflection outweighs the direct sound, as on a Bose 301 whose
  strongest arrival came 7 ms after the direct sound ([home laptop rig](measurements.md#home-laptop-rig-2026-12-08)).
- The FFT runs in plain PHP. `sdwa5-dsp:measure` and `sdwa5-dsp:autoeq` switch PHP's JIT on at their start
  (`App\Measurement\Jit`), which makes it about twice as fast where the JIT is set to `off` with a buffer, as
  in `.ddev/php/jit.ini`. One pair of a 10 s recording then takes about 2 s in ddev.

### Restore

`sdwa5-dsp:measure`, `sdwa5-dsp:autoeq` and the Auto EQ page share one restore:

- Before the setup, the frames that put the device back and the settings of the paused gain riders are saved
  to `<socket>.measure.restore.json` (`var/bridge.measure.restore.json` by default). A measurement whose
  restore file cannot be saved does not start.
- The restore also runs when the setup writes fail or time out, since the bridge still applies a write whose
  client has gone.
- When the device drops off or the bridge restarts, the restore waits up to 30 s for the connection and sends the
  frames again, also when the device connected again during the write. Sending them twice is safe, because they carry
  absolute values. The riders start again even when the device stays gone, as long as the bridge runs.
- Only a restore that the device has taken deletes the file. The error then names both failures when the
  recording failed as well.

While a restore file is there, no measurement starts and the error names the file, because the next snapshot
would take the device as it was left for the original. Once the device is connected again, replay the file:

```bash
bin/console sdwa5-dsp:measure --restore        # prints what it put back, or "Nothing to restore."
```

The editor's footer shows a red notice with the start time of the cut-off measurement and the button "Put the device
back", which does the same (`POST /api/measuring/restore` with that `time`), but waits only 5 s for a lost device. The
replay also undoes a mute or tone set by hand since then. A closed terminal or a dropped `ssh -t` ends a measurement
like Ctrl+C: the device is put back, or the file stays when it is not reachable.

Deleting the file instead keeps the device as it is. After a crash of the bridge, start it first, since the
replay goes through it.

Ctrl+C or SIGTERM sets a flag that the settle and the wait for the device check every 0.1 s. The recording then
does not start, a recording that ends after the signal is dropped, and the restore runs without waiting for
another signal.

### Mic matching: `sdwa5-dsp:mic-match`

`sdwa5-dsp:mic-match` turns a matching take into calibration files that bring further mics onto one mic. In the
take all mics record the same noise with their capsules side by side, for example take 0 of the hall
([Hall rig](hall-rig.html)).

```bash
bin/console sdwa5-dsp:measure -c 1,2,3,6 --reference=6 --relative=1 --save=match
bin/console sdwa5-dsp:mic-match var/measure/match.json        # files/calibration/match-in2.txt and -in3.txt
bin/console sdwa5-dsp:measure -c 1,2,3,6 --reference=6 --cal=2:files/calibration/match-in2.txt --cal=3:files/calibration/match-in3.txt
bin/console sdwa5-dsp:tune start --rig=device --mic-channel=1,2,3 --cal=2:files/calibration/match-in2.txt --cal=3:files/calibration/match-in3.txt --group=…
```

- The reference mic is `--relative`, by default the take's `--relative`, else input 1. The take's reference
  loopback is no mic and gets no file.
- A file holds per third-octave band the further mic's level minus the reference mic's, as "frequency dB" lines.
  `--cal` subtracts it from the bands, so the further mic then reads as the reference mic. A reference mic with a
  calibration of its own passes it on.
- A band is left out where either mic reads silence or lacks the band, and, with `--reference` in the take,
  where either mic's coherence against the loopback stays below γ² 0.5. `--cal` interpolates over such a gap and
  holds the outermost kept band beyond the ends.
- A further mic that the take already corrected with `--cal` gets no file, nor does one with fewer than two usable
  bands. The command then exits 1.
- The files are named `<take>-in<input>.txt` in `--dir` (`files/calibration/` by default, tracked in git). They are
  read only, and the command refuses to overwrite one, because takes name them. It prints them
  with the bands left out, the largest correction per mic and the `--cal` options.
- `sdwa5-dsp:tune` and `sdwa5-dsp:autoeq` take the same `--cal` options and correct each mic before the mics are
  averaged ([Several mics](#several-mics)).

## Filter shapes: `sdwa5-dsp:filter-shapes`

```bash
bin/console sdwa5-dsp:filter-shapes out7 --input=5 --reference-output=out6 --reference=6
bin/console sdwa5-dsp:filter-shapes out7 --input=5 --reference=6 --cases=peq,hpf
```

The command walks filter settings on one output and measures each one over the output's loopback against a
reference loopback. Both outputs play pink noise alone, and the other outputs are muted as in `sdwa5-dsp:measure`.
The first recording takes the output as set, and every later setting is divided by it, which leaves that setting's
own magnitude and phase. Each setting is then compared with the filter model in `App\Filter`. `--cases` takes `all`,
the groups `timing`, `peq`, `hpf` and `lpf`, or single case ids such as `peak-1k,hpf-lk24`. The tone, the gains and
every changed filter value are put back afterwards, also after Ctrl+C. The JSON in `var/measure/` keeps the points
of every setting, and `tests/fixtures/filter-shapes.json` was taken from a walk of Out7 on 2026-09-30.

## Realtime analyzer

The editor tab Analyzer shows the spectrum of one or more mic inputs (RTA) and, with a reference input, the live
transfer function mic/reference of each: magnitude, phase and coherence, with a delay finder and the polarity per
mic, and the average over the chosen mics. The tuning wizard links to it.

On a card with a "Capture Source" mixer control, such as a laptop's internal, headset and front mic, the capture
form selects it (`GET`/`POST /api/analyzer/source`, `App\Measurement\CaptureSource` through `amixer`). It is a
setting of the whole card, so measurements on that card record the same source.

Start runs one detached `arecord` on the board into `var/analyzer/live.wav` that records every chosen mic input
(up to 8, typed as `1, 2, 3`) and the reference together, for at most 600 s, and one frame
worker `sdwa5-dsp:analyzer-worker` under `nice 10` (`App\Measurement\Analyzer`, files in `var/analyzer/`), pinned
with `taskset` to the CPUs of `SDWA5_DSP_WORKER_CPUS` when set (`2-4` on the VIM3, an invalid list pins nothing),
and with the JIT on where the CLI opcache allows it ([vim3.md](vim3.md#compute)). Every
other recording hands the interface over when it starts (`RecorderFactory::create()` → `Analyzer::follow()`): the
analyzer's `arecord` ends, so a take never finds the interface busy, and the worker reads the take's WAV file
instead. The tab shows "Following take", shows an error when the take lacks one of the analyzer's mic or
reference inputs, and shows "Take ended" once the file is unchanged for 10 s. It keeps polling, so the next take shows by
itself; the analyzer's own capture resumes only on Start. A recording outside `RecorderFactory`, such as
`tools/hall/pop-capture.php`, cannot hand over: it refuses to start before any write while the live capture runs
(`Analyzer::refuseWhileLive()`), names the Stop button and `POST /api/analyzer/stop`, and never stops it.

"Follow measurements" (`POST /api/analyzer/follow`, kept in `var/analyzer/follow.json` across Stop) makes the
analyzer follow every take: an idle analyzer starts by itself with the take's device, mics and reference
(`RecorderFactory::create()` passes them), and an idle tab watches `GET /api/analyzer` every 2 s and shows it. It
shows every mic of the newest take, since the take's WAV holds every recorded channel; the take list chooses
another take (`POST /api/analyzer/select`), and the mic toggles choose among its mics. Once no
`*.measure.lock` next to the bridge socket is held (read from `/proc/locks`, never taken) and the newest take has
not grown for 5 s, longer than the 1 s between the shots of a laptop-rig run, it resumes its own capture of Start,
or ends when it had none. A phone capture joins by calling `Analyzer::follow()` once it records under the
measurement lock. The worker and its arecord start while the take holds the session and measurement locks, and
inherit none of them: every lock (`FileLock::acquire()`, the DCX port lock) and the DCX and 8x8 device handles open
close-on-exec, because a flock lasts in every process that holds its descriptor.

A laptop-rig take writes `<name>.play.wav` and has no
reference input, so while following it the worker uses the same frames of the played signal, summed over its
channels, as the reference. aplay's start offset of some 0.1 s stays as the delay; Find delay removes it. The played signal already passed the simulated device, so the curves show
speaker and room. The
worker reads the newest samples (`WavTail`) once per interval and writes one frame (`AnalyzerFrame`) to
`frame.json`: per mic and fractional-octave band the mic power, the reference power and the cross spectrum
conj(ref)·mic, plus that mic's last found delay and its sign, and once per frame a sequence number, the settings
it used and its compute time. Mics with the same removed delay share one reference window and its FFT
(`AnalyzerFrame::computeMany()`), so a frame costs one FFT per mic plus one per distinct delay. A poll of `GET /api/analyzer/frame` hands its settings to the worker (`settings.json`) and
returns the newest frame, so any number of browsers costs one FFT per interval; with two browsers the last poll's
settings win. The browser (`assets/lib/analyzer.js`) skips a frame it has seen or of older settings, averages the
sums of every mic over frames in one pass (`MicAverager`) and derives the curves. H = Sxy/Sxx, coherence
|Sxy|²/(Sxx·Syy). Load on the VIM3:
[vim3.md](vim3.md#realtime-analyzer-load), measured times: [vim3.md](vim3.md#compute).

Every fourth frame the worker searches the delay of one mic (`DelaySearch`), the mics in turn, independent of the
FFT size: a linear cross correlation of the newest 16384 mic frames against the newest 32768 reference frames. So
the search costs the same for any number of mics, and with three mics each is searched every twelfth frame. The
frames between show each mic's last result of the same take and reference. Find delay takes each mic's delay and
sends them with every poll (`delays=1:100,2:300`); the server works as a delay line per mic and reads the
reference window that many frames earlier than that mic's window. Both windows then hold the same content at any
FFT size, and each mic's phase shows what is left after its own time of flight. A mic earlier than its reference
is not searched.

| Search range | Delay | Distance at 343 m/s |
|---|---|---|
| 0 to 16384 frames at 48 kHz | 0 to 341 ms | 0 to 117 m |

| Setting | Where | Values |
|---|---|---|
| FFT size, window, bands per octave | server, per poll | 4096 to 65536; hann, blackman-harris, flattop, rect; 1/3 to 1/48 |
| Averaging | browser | exponential (weight of the newest), fixed count, none; mic, reference and transfer magnitude show mean ± SD of the averaged frames as a shaded band (weighted SD for exponential) |
| Update interval, frequency and level range, traces | browser | |
| Per mic: shown, in the average | browser, kept per browser (`analyzer.mics` in localStorage) | all shown and in the average by default |
| Spectrogram source | browser | average or one mic |

| Call | Body | Answer |
|---|---|---|
| `GET /api/analyzer` | – | running, device, mics, mic (the first), reference, remaining s, capture devices |
| `POST /api/analyzer/start` | `{"device", "mics": [1, 2, 3], "reference"}`, 1 to 8 different inputs, reference null for the RTA alone and none of the mics; `"mic": 1` stands for `"mics": [1]` | status |
| `POST /api/analyzer/stop` | – | status |
| `POST /api/analyzer/follow` | `{"on": true}` | status with follow, takes, selected, shot_gap |
| `POST /api/analyzer/select` | `{"source", "mics"}` of a listed take, `"mic"` for one, neither for all its mics | status, 400 for another take or input |
| `GET /api/analyzer/frame?size&window&per_octave&delay&delays&interval` | delay for every mic, delays per input (`1:100,2:300`) instead | `{"frame": {freqs, mics: [{input, mic, ref, re, im, rms, delay, polarity}], seq, settings, compute_ms, running}}`, null before the first, and `status`; 409 without a capture |

### Several mics and their average

With several mics the plots show each mic as a thin trace in its own colour, one line style per curve (spectrum
dashed, transfer magnitude and phase solid, coherence dotted), and the average over the mics chosen for it as bold
traces in the curve colours, with the SD over the averaged frames shaded around it. One mic looks as before. Per
mic two toggles under the legend choose whether it shows and whether it is part of the average; both start on,
and the choice is kept per browser. The reference shows once, as part of the average.

The average is a power average per band over the chosen mics, computed in the browser from each mic's band sums
after the frame averaging (`combine()` in `assets/lib/analyzer.js`):

| Curve | Average |
|---|---|
| Spectrum (RTA) | 10·log10 of the mean of the mics' powers \|X\|² |
| Transfer magnitude | 10·log10 of the mean of \|H\|² = \|Sxy\|²/Sxx² |
| Coherence | mean of the mics' coherences |
| Reference | 10·log10 of the mean of the reference powers |
| Phase, delay | not defined for an average; the phase plot shows the mics only |

A mean of powers, not of dB, keeps a deep notch at one position from pulling the average down further than the
energy it lacks, as in the spatial averaging of the professional tools. The level to target reads the same power
average.

### Professional baseline

The analyzer features in this section and their documentation have first priority alongside the event workflow.
Each procedure should identify its reference, units and a reproducible check. For level comparisons, see
[Relative level and sensitivity](method.md#relative-level-and-sensitivity).

The analyzer aims at the practice of professional dual-channel tools such as Smaart and SysTune. The pro column
follows their published feature sets and is not measured here. Open rows are TODOs under "Realtime analyzer".

| Feature | Professional practice | sdwa5-dsp | State |
|---|---|---|---|
| Transfer function, coherence | Averaged cross spectrum (H1), coherence per band | Sxy, Sxx, Syy averaged in the browser | done (1.31.0) |
| Delay compensation | Reference delay line; delay search separate from the display FFT | Delay line; search over 0 to 341 ms every fourth frame | done (1.37.0) |
| Delay tracking | Repeated search, optionally applied by itself | Applied on Find delay | open |
| Delay resolution | Fractional samples | Whole samples, 20.8 µs at 48 kHz | open |
| Time windows | Multi-time-window: long windows low, short windows high | One window for all bands | open |
| Impulse response | Live impulse response and ETC view | none | open |
| Coherence blanking | Magnitude hidden below a coherence threshold | none | open |
| Spectrograph | RTA over time | Mic spectrum of the last 20 s under the RTA, one row per frame | done (1.67.0) |
| Several measurements | Several mic/reference pairs, a spatial average, stored traces as overlays | Up to 8 mics against one reference in one capture, each with its own delay, and their power average; no overlays | mics done (1.69.0), overlays open |

### Spectrogram

Directly below the spectrum plot the spectrogram shows the spectrum of the last 20 s, newest row on top:
frequency on the plot's log axis and margins, so each column sits under the same frequency, and the level as
colour on the view's level range, with a colour bar in dB below. Each new frame gives one row of its raw,
unaveraged band powers, from the own capture or a followed take alike, so it costs no capture or FFT of its own.
With several mics a row is the power average of the mics in the average (all of them while none is), or the one
mic chosen under "Spectrogram of" in the view; another choice clears the image.
A row is as tall as the frames since the last one (seq) times the interval, so a missed poll leaves no gap in
time. A row is drawn alone, by shifting the image and putting one pixel row on top; the whole image is redrawn
only on resize, a changed range and when shown again. While the browser tab or the Analyzer page is hidden,
rows are only kept. Start and another take or input in the take list clear it; a changed band resolution
keeps the older rows with their own bands. "Spectrogram" in the view hides it. The code is
`assets/lib/spectrogram.js`; one `Waterfall` draws one row source.

### Level to target

The Analyzer card "Level to target" sums the averaged mic power (the power average of the mics in the average,
or of all mics while none is) over a band (default 500 to 4000 Hz, above the
fan noise) and shows it against a target in dBFS: the deviation in dB, ▼ to turn down, ▲ to turn up, and ✓ in
green inside the OK zone (± tolerance). It reads while the analyzer runs, for turning an amp knob or TV volume to
a level (`bandLevel()` and `meterReading()` in `assets/lib/analyzer.js`).

## Measurement state light

A round light right of the editor menu is red and pulses with "Measuring: keep quiet" while a test signal plays
or a take records: takes, noise captures, Auto EQ and tuning shots and `measure`, started from the editor or the
CLI. It is amber with "Analyzer listening (holds the audio interface)" while only the realtime analyzer's live
capture runs, green when idle and grey while the board does not answer. A take beside a listening analyzer stays
red and its text names both; "Follow measurements" alone holds nothing and shows nothing. A take with a dead
speaker or amp still shows red, so nobody talks into a noise take.

It polls `GET /api/measuring` once a second (`App\Measurement\MeasurementState`): `measuring` while a
`*.measure.lock` next to the bridge socket is held or an `arecord` other than the analyzer's own runs, `listening`
while the analyzer's own capture runs (`Analyzer::livePid()`), and `captures` with every `arecord` from `/proc`,
each with `analyzer` true for the live capture. `describeMeasuring()` in `assets/lib/measuring.js` picks the light.

## Countdown before takes: `sdwa5-dsp:countdown`

```bash
bin/console sdwa5-dsp:countdown set lead=30 end=on        # stored for the editor and every command
bin/console sdwa5-dsp:countdown show
bin/console sdwa5-dsp:countdown test                      # plays it once, also with a lead of 0
bin/console sdwa5-dsp:countdown start --name=tec-4        # before a script's first take; "end" after its last
bin/console sdwa5-dsp:measure out3 -c 1,6 --lead=10 --chime=none --no-overlay
```

Before a take or run the board counts down, so the person measuring can leave the room, and every open editor page
shows the run. It applies to `tune take`, `tune run` and the measuring steps of the tuning wizard (CLI and Tuning
page, once per step), `measure`, the Auto EQ page's recordings and `tools/hall/take-ways.sh`. The settings live in
`var/countdown/settings.json` (`App\Countdown\CountdownSettings`) and are set in the countdown card of the Tuning
and Auto EQ pages, `POST /api/countdown` or `countdown set`; the console options `--lead`, `--chime`,
`--chime-outputs`, `--chime-trim`, `--[no-]speech`, `--[no-]end-chime` and `--[no-]overlay` override them for one call.

| Setting | Default | Meaning |
|---|---|---|
| `lead` | 0 | Seconds of countdown, 0 = off: neither sound nor overlay |
| `gaps` | 15,8,4,2,1 | Seconds between the chimes, counted back from the start (the hall's pattern); every third chime and the last are loud |
| `via` | `pa` | `pa`: the 8x8's sine test tone on the PA; `board`: the chime file on the board's own ALSA output; `none`: overlay only |
| `outputs`, `trim`, `sine` | all, −30 dB, 1 kHz | PA chime outputs, trim on their gains and tone; trim and tone are first guesses until a listen in the hall |
| `loud`, `quiet` | 0, −6 dB | Level of the loud and the quiet chime |
| `speech` | off | Speaks the seconds left with `espeak-ng` or `spd-say` on the board's output; unavailable without either |
| `end` | off | Two loud chimes after the take |
| `playback` | `default` | ALSA device of the board's output, for `board` and the speech |
| `visual`, `size`, `vibrate` | on, normal, on | The overlay, its digits (`huge` fills the screen) and a phone vibration on the last 5 s (`navigator.vibrate`) |

The PA chimes run as a measurement (`PaChimes` through `Playback`): under the measurement lock, with the restore
file, the riders paused, the outputs held at the fade floor ahead of the tone, and the 8x8 put back exactly. They
never start while a recording runs (409).

**Overlay.** The process that counts down writes `var/countdown/state.json` (`CountdownState`): phase `countdown`,
then `measuring` with the take's expected length where known (`measure`, Auto EQ, the device rig), then `done` for
4 s. `GET /api/measuring` adds it as `countdown`, so the state light's poll feeds the overlay
(`countdownoverlay_controller.js`, `overlayView()` in `assets/lib/countdown.js`): blue "Leave the room", orange
"Quiet please" over the last 10 s, red "Measuring: keep quiet" with the recording seconds left, green "Done", grey
"Cancelled". A state whose process is gone, or 60 s past its expected end, counts as none.

**Cancel.** The overlay's Cancel sends `POST /api/countdown/cancel {"id"}`, which writes the run's id to
`var/countdown/cancel`. The measuring process watches it through its `Interrupt` (`Interrupt::watch()`), the same
flag Ctrl+C sets: a countdown stops before the take plays and a running take stops the way Ctrl+C stops it, with
the 8x8 put back by `Playback`. Neither the countdown nor a take writes the DCX2496 (the rigs skip it), so a cancel
leaves it as it is; in `take-ways.sh` it stays as the script's last mute write left it.

## System tuning: `sdwa5-dsp:tune`

```bash
bin/console sdwa5-dsp:tune take out1 out2 out1,out2 --rig=laptop --playback=plughw:CARD=PCH,DEV=0 \
    --device=plughw:CARD=PCH,DEV=0 --mic-channel=1 --save=pair
bin/console sdwa5-dsp:tune set outputs.1.phase=true outputs.1.delay=12
bin/console sdwa5-dsp:tune start --rig=laptop --group=low:out1 --group=high:out2
bin/console sdwa5-dsp:tune check --expect=out1:low,out2:high
bin/console sdwa5-dsp:tune align low high
bin/console sdwa5-dsp:tune edit align outputs.1.delay=6
bin/console sdwa5-dsp:tune apply align
bin/console sdwa5-dsp:tune verify align
bin/console sdwa5-dsp:tune gains
bin/console sdwa5-dsp:tune eq low
bin/console sdwa5-dsp:tune level low high --offset=0
bin/console sdwa5-dsp:tune phase low high
bin/console sdwa5-dsp:tune system
bin/console sdwa5-dsp:tune revert   # or keep, which ends the session with its changes
```

The command tunes groups of outputs in steps. Every step measures, proposes changes with their predicted effect,
writes them only after a confirmation (`--yes` skips it), and measures again against the prediction.

### Take series: `tune run`

```bash
bin/console sdwa5-dsp:tune run out1 out2 out1,out2 --rig=laptop --playback=plughw:CARD=PCH,DEV=0 \
    --device=plughw:CARD=PCH,DEV=0 --level=-15 --save='dev-{speakers}-{mic}-a3-{seed}' \
    --cells=bose:headset,notebook:internal --seeds=1,2,3 --floor=headset:<quiet take> \
    --fan-fifo=var/home-rig-fan.fifo
```

`run` takes the same shots in every speaker × mic cell of the laptop codec (`MixerCell`, card `PCH`) and seed,
unattended. Per take it runs the fans at full for `--settle` seconds (60), then low, sets the cell, listens to the
room for 3 s, takes, listens again and returns the fans to full. The loudest 0.5 s block per octave of both listens
and the take's lead noise are compared with the mic's floor, the per-octave minimum of the `--floor` takes and of
every clean take so far; without `--floor` the first take sets it. More than 6 dB in one octave from 250 Hz to
4 kHz is disturbed (`RoomNoise::DISTURBED_DB`, provisional): the take's files are kept with the suffix
`.DISTURBED-room-noise-<try>` and the take runs again after `--wait` seconds (120), at most `--retries` times (3).
The listens are stored as `<take>.room-before.wav` and `.room-after.wav`, the readings and the verdict under `room`
in the take context. A take that exists is skipped, a dead take is logged and the run goes on. The end is a table
per take; the exit code is 1 when a take ended disturbed or dead. Fans need `fan-ctl` of
`bestcodename/clevo-fan-control` on `--fan-fifo` (`tools/home-rig/quiet-takes.sh` starts it); without the option
the fans stay as they are.

### Rigs

A take measures shots, each a set of outputs that play together. All shots of one take share one time base, so
differences of delay and phase between them are meaningful.

| Rig | Plays | Timing reference | Options |
|---|---|---|---|
| `laptop` | the outputs of the simulated device, rendered in software (`SoftwareOutputs`) on a sound card | none: one recording holds every shot, and the unknown start offset of `aplay` and `arecord` cancels in every difference | `--playback`, `--device`, `--mic-channel`, `--map=out1:1,out2:2`, `--level=-20`, `--periods=3`, `--seed`, `--period=65536` |
| `device` | the DSP's pink test tone on the shot's outputs alone (`Solo`) | the reference output's loopback into an input of the interface, per shot | `--device`, `--mic-channel`, `--mic-map=out7:5,out5:7`, `--reference-output=out7`, `--reference-input=6`, `--trim=-20` |

The laptop rig runs on the simulated device only and never writes during a take. Its excitation is periodic pink
noise of 65536 samples (1.37 s) by default. Without `--seed` every take draws a fresh seed, stored in its JSON,
so the dips and distortion products of one noise realisation do not repeat across a take set; `--seed` fixes it
for a reproducible take. The period must outlast the room's decay, else the response time-aliases: pass
`--period=131072` (2.73 s) in a hall with an RT60 near 1.5 s. The silent tail after the last shot lasts one
period, and a decay that reaches 90 % of it gets a warning. Every shot plays a guard of 32768 samples before its analysed periods, which
covers the start offset of up to ±682 ms, the travel to the mic and the decay of the shot before. A compressor is
not emulated and gets a warning. A headset mic only shows differences at one position, never an absolute response.

At the event OUT6 feeds the DCX2496 and OUT8 the Achenbach, so OUT7, borrowed from the video mapping, carries the
reference; on the bench pass `--reference-output=out6` when Out7 is a measured way.

#### Several DSPs

One session covers the outputs of up to four DSPs on the device rig, one bridge per DSP with its own socket.
`--dsp=<socket>,<reference input>[,<reference output>]` adds DSP 2, DSP 3 and so on, in the API the rig key
`dsps` with `socket`, `reference_input` and `reference_output`. Their outputs are named `dsp2:out1` and so on
in `--group`, `--mic-map` and `--expect`, and labelled `DSP2 Out1`; DSP 1 keeps `out1`.

```bash
bin/console sdwa5-dsp:tune start --rig=device --reference-input=6 --dsp=var/bridge-rack2.sock,8,out7 \
    --group=low:out1,dsp2:out1 --group=high:out2
```

`DspSet` merges the states, with DSP n's Out k at `outputs.(n - 1) * 16 + k - 1`, and sends each change of an
applied proposal or a revert to its own DSP. Every DSP plays its own test tone into its own reference loopback, so
a shot stays on one DSP: a group may span DSPs for check, EQ and system, but a step that plays two groups together
(align, phase, verify of level) needs both on one DSP. Start writes `backup-<id>.json` for revert and one
`backup-<id>-dsp<n>.json` per DSP, with that DSP's riders, that the editor restores by hand. When a later DSP
refuses a write, the earlier DSPs are rolled back, and start refuses a group on a DSP the session lacks. The
laptop rig plays one DSP only. A DCX2496 joins as `--dsp=dcx:<serial port>[,<device id>]` (rig key
`{dcx, id}`), see [DCX2496](#dcx2496-over-rs-232-sdwa5-dspdcx). It has no test tone, so its outputs are set by
the session but not measured on their own.

#### Several mics

`--mic-channel=1,2,3` (API rig key `mic_channels: [1, 2, 3]`, the older `mic_channel` still works) records every
listed input in each shot and analyses each against the one reference, on both rigs; in the hall M1 to M3 sit on
inputs 1 to 3 with the loopback on input 6. The first mic drives the live view. The steps decide as follows
(`App\Tuning\Mics`):

| Step | With several mics |
|---|---|
| `eq`, `level`, `system`, their `verify` | fit the power average of the mics' magnitudes and third octaves, inside the first mic's coherent range; a third octave averages only the mics that heard it, paired by centre frequency |
| `align` | solves per mic and proposes from the first; the proposal lists every mic (`mics`) and the delay spread in samples (`mic_spread`); mics that disagree on the invert refuse the step and drop its earlier proposal |
| `phase` | solves per mic and proposes from the first; `mics` lists every mic's allpass, `mic_spread` the spread of their centre frequencies in Hz; mics that disagree on whether B sums with A inverted refuse the step like `align` |
| `check` | prints a table per mic and the arrival spread per output; mics that hear an output with opposite polarities refuse the step |

A further mic that gives no solution only warns. An output in `--mic-map` records its mapped input alone, so a take
with such a shot falls back to one mic per shot and says so before it plays and in the step's result,
`check` included. `start` refuses a mic or `--mic-map` input on a reference input of any DSP. The take JSON keeps the first mic where one-mic readers
find it and adds `mic_inputs` and per shot `mics`; a take without them, also an older one, is a one-mic take. With
one mic every result and every JSON stays as before.

`start --cal=<input>:<file>` (repeatable, a bare `<file>` for the first mic; API rig key `cal`, input => file)
keeps a calibration file per mic in the session, such as the files of `sdwa5-dsp:mic-match`. Every magnitude and
third octave of that mic loses the file's curve before the power average, as `measure --cal` does; align and phase
work on the transfers as recorded. The command stores absolute paths, so the browser finds the files too. The take
JSON names the files under `cal` and keeps their curves under `calibrations` (mic index from 0), which the system
step reads back. A take with a `--mic-map` shot leaves the calibrations out and warns.

Every take writes `<name>.json` with the rig, the device settings (the whole state before each shot as `states` on the
device rig, the played outputs as `settings` on the laptop rig), the transfer summary of every
shot and its response on 1/48-octave points. The laptop rig also keeps `<name>.play.wav` and `<name>.wav`, the
device rig one recording per shot. Takes share the measurement lock with `sdwa5-dsp:measure` and the auto EQ.
A take counts as done once its JSON exists, so a take that failed is retried under the same name and its WAV
files are renamed to `<name>.failed-1.wav` and so on. Nothing deletes a recording.

### Writes

`set <path>=<value>` and every applied proposal go through the bridge's `history` op (`HistoryPatch`). The op
checks that every value is still what the proposal was made against and refuses the whole write with a 409
otherwise, so a setting changed in the editor since the proposal is never overwritten. Values are raw state values:
`true`/`false`, integers, or strings. A repeated path keeps its last value.

### In the browser

The editor's **Tuning** page (`/api/tuning`) runs the same session file as the command, so a session started on
one continues on the other. Setup takes the rig options of `start`; the groups are typed as `low:out1 high:out2`.
Each mic input gets a calibration file of `files/calibration/`, further DSPs are typed as for `--dsp`, separated by
spaces, and Target also lists the curves `target-*.txt` of the open event. "Event setup" fills the form for the
[event runbook](event-runbook.md), with the calibration files of the event's newest matching set.
Step 1 shows the check table and step 2 the gains. The side each output should play, low or high, is
chosen beside it, as with `--expect`. One form chooses steps 3 to 7 and their groups, and
"Measure and propose" shows the proposal: its summary, the warnings, a change table (setting, from, to, and after
apply the value read back, marked when it differs) and the plot of the curves before and predicted, each shifted
to a 0 dB mean, since a take knows no absolute level. Until the step is applied, the To column takes
corrections as the editor shows its values (a delay in samples, or in ms with "ms"); each change predicts anew,
marks the edited rows, and "Back to the proposal" restores it. "Apply" writes after a confirmation as one undo step of the
editor's history, "Measure again" overlays the verify take, and "Revert all changes" writes the backup values.
"Level" moves the output gains of the ticked groups together by 0.5 or 1 dB, also as one undo step, and writes nothing
when one output is muted by its gain, at the end of its range or on a further DSP. "End session, keep the changes" ends
the session as `tune keep` does.

Every step that changes the session holds the lock `session.lock` in the session's directory, so the console and
every browser take turns and a second step answers 409. Apply and revert also take the measurement lock, so neither
writes into a running take. The locks open close-on-exec, so a process a step starts, such as the analyzer worker
under "Follow measurements", ends no later step by holding them. Auto EQ locks its session the same way. The page asks before every take, with the level and
the outputs, as Auto EQ does, and sends the id of the session it asked about as `session`: a 409 answers when another
browser replaced that session meanwhile.

While a take records, the measuring request blocks and the page polls `GET /api/tuning/live?since=<n>` every
0.5 s. The rig appends numbered events to `var/tuning/live.ndjson` (`App\Tuning\Live`): `start`, then about every
0.5 s a `record` event with the shot, the elapsed time, the mic RMS and an 8192-point Hann FFT of the newest
samples in 1/12-octave bands, averaged exponentially (`LiveSpectrum`, the reference input as well on the device
rig), a `shot` event with the analysed magnitude and coherence after each shot, and `done` or `error`. The numbers
keep counting across takes, so a page that polls with the last number it saw never repeats an event. A take
started on the command line shows on an open page too. The `start` event is written with a take's first measured
event, so a take that fails before it measured, such as one refused by the measurement lock while another tab
measures, writes no event and leaves the running take's events alone; its answer carries the error.

| Route | Body | Does |
|---|---|---|
| `GET /api/tuning` | – | session, rigs, capture devices, last live number, `event`, `calibrations` and `targets` as `[{name, path}]`, newest first |
| `POST /api/tuning/start` | `{rig: {rig, mic_channels: [1, 2, 3], …RigFactory keys}, groups: {low: "out1"}, bands: [3, 2, 2], target}` | backup and new session; `mic_channel: 1` still works; `dsps` takes objects or texts as for `--dsp` |
| `POST /api/tuning/check` | `{expect: {Out1: "low"}}` | step 1 |
| `GET /api/tuning/gains` | – | step 2 |
| `POST /api/tuning/propose/<eq\|level\|align\|phase\|system>` | `{group}`, `{a, b, offset}`, `{a, b, runs, from, to}`, `{a, b, from, to}` or `{}` | steps 3 to 7 |
| `POST /api/tuning/edit` | `{step, values: {"outputs.1.delay": 6}}` | correct the proposal before apply, `{}` restores it |
| `POST /api/tuning/apply`, `/verify` | `{step}` | write, measure again |
| `POST /api/tuning/set` | `{values: {"outputs.2.gain": 270}}` | write raw values in the session, `changes` as `[{path, before, after, now}]`; 409 without a session, 502 when the device did not take one |
| `POST /api/tuning/keep` | – | end the session with its changes, `kept` and `backup` name its files |
| `POST /api/tuning/revert`, `/discard` | – | revert, end the session (409 while changes are not reverted) |
| `GET /api/tuning/live?since=<n>` | – | live events after number n |

A take answers 409 while another measurement or an Auto EQ recording runs on the bridge.

### Session

`start` saves the whole state as a preset file (`var/tuning/backup-<id>.json`, the format of `/api/download`,
restorable with the editor's upload) and the session in `var/tuning/session.json`. `apply` waits for the
writes, refreshes the device, reads the changed paths back and lists every path it changed as touched; `set` during a session adds its paths too. `set` builds the
frames locally before it writes, so a value outside the device range (freq index 0..300, slope index into
`Labels::SLOPES` 0..20, delay 0..32640 samples at 48 kHz, PEQ gain 0..240, Q 0..100, type 0..6) fails with
nothing written. A step
that is applied already is refused with a 409 until it is proposed again or reverted. `revert` writes the backup
value of every touched path. `discard` refuses while something is touched.
`keep` ends the session and leaves the device as it is: `session.json` becomes `session-<id>.json`, the backup stays, and
the editor's File > Open preset file restores it later.

| Step | Action | Measures | Proposal |
|---|---|---|---|
| 1 | `check [--expect=out1:low,…]` | every output of every group alone | none; flags dead ("low SNR" instead when the shot's best octave is below 10 dB, where a live output looks dead), inverted, polarity unclear, late (onset 2 ms after the median), swapped ways, noisy (SNR below 10 dB at a crossing, from the take's silent lead), mic clipped |
| 2 | `gains` | nothing | none; lists the output gains every later step starts from |
| 3 | `eq <group>` | the group alone | peaking bands on the group bands of its outputs, fitted to `--target` inside its coherent range clipped to its passband |
| 4 | `level <A> <B> [--offset=0]` | group A alone, group B alone | the gain of group B so that its passband mean sits `--offset` dB above A's, over the shared band when both overlap by an octave |
| 5 | `align <A> <B> [--from=HZ --to=HZ] [--runs=N]` | group A alone, group B alone | delay and polarity of B (or A's delay when B would go negative) for the best sum an octave each side of the crossing, or across `--from` to `--to` |
| 6 | `phase <A> <B> [--from=HZ --to=HZ]` | group A alone, group B alone | an Allpass1 or Allpass2 band on one group that lowers the sum loss across the crossing, or with its frequency inside `--from` to `--to` |
| 7 | `system` | all groups together, once per call | peaking bands on the system bands of every tuned output, fitted to the average of the `system` takes since the last apply or revert, from 40 Hz to 16 kHz |

`start --bands=3,2,2` splits the seven PEQ bands of every tuned output into group EQ (bands 1 to 3), allpass
(bands 4 and 5) and system EQ (bands 6 and 7). Steps 3 and 7 leave a band of their range alone on every output
of the group when it holds an active pass or allpass filter on any of them, and name it. They fit from the bands
of the group's first output and warn when another output's bands differ.

Steps 3 and 4 work inside each group's passband: its coherent range clipped to the pass filters of its outputs in
the 8x8 state, the highest HPF and the lowest LPF over the outputs (`Equalise::passband()`). A side no output
filters stays open, such as tops on the 8x8 whose crossover sits in a DCX2496. Under an octave left refuses the
step. So step 3 places no band in a filter's slope, and step 4 compares no slope. Step 4 compares both groups over
the overlap of their clipped ranges when it spans an octave, as for two sub groups, and else each over its own, as
for subs against tops, where `--offset` is a tonal choice; `from` and `to` give the range used for B.

Step 4 clamps the gain to -59.5..+12 dB,
since raw 0 (-60 dB) mutes, and moves an output at compressor 1:1.0 to 1:1.1 from +20 dB (`Solo::EXACT_RATIO`), as
a solo measurement does. On the device rig with `--trim=0` it also names every output at 1:1.0 with a gain off
0 dB, which that measurement hears exaggerated. Step 6 first warns when the crossover types of both groups differ,
since matching them sets most of the phase, then searches the allpass frequency (and Q for Allpass2) on either
group, two octaves around the crossing or, with `--from` and `--to`, inside that region, as for `align`. The allpass takes the place of what its band holds, so the search and the prediction take that band out of
the measurement; a peak or shelf there gets a warning, and a low or high pass refuses the step. Step 7 takes
several positions by calling `system` once per mic position; each call adds a take and proposes from the average
of the takes since the last apply or revert, because every write makes the earlier positions stale.

With three groups or more, name the group that was aligned before as A, so B gets the delay. When B arrives later than
A by more than the delay B already has, `align` delays A instead and its earlier alignment no longer holds; the
proposal then warns.

`align` finds the highest crossing of the 1/6-octave smoothed magnitudes where both groups are coherent (mean
coherence over the smoothing band at least 0.1) and minimises the coherence-weighted sum loss
20·log10((|A| + |B|) / |A + B|) over two periods of the crossing frequency around the difference of the onsets, for
both polarities. Onsets put the hint up to ca. 25 samples off, more than one period at 2.3 kHz. The window always
includes no delay, and a solution worse than no change is replaced by no change. It refuses, and stores no proposal, when either group has no clear arrival (no onset, peak
less than 20 dB over the envelope median). `align low high --runs=5` takes and solves five times (at most 10), proposes
the majority polarity (none on an even split, so use an odd count) with the mean delay of its runs and adds a
repeatability gate: every run the same polarity and the 95 % prediction half width of the delays at most 3 samples
(`Tuning::ALIGN_GATE_SAMPLES`). The summary names the half width; a failed gate adds the warning "align does not
repeat", and apply stays possible. A run without a clear arrival refuses the whole align and names the run. The
API takes `runs` in the body of `propose/align`.

`--from=40 --to=160` (API `from`, `to` for `align` and `phase`) replaces the automatic region by a given one, for
groups that share a band and cross several times in it, such as two subs, where the loudest crossing depends on the
ripple at the mic. The delay window then uses the region's geometric centre as the crossing. Both bounds are needed,
within 20 to 20000 Hz and at least an octave apart, or the step refuses before any sound. Proposal and take record
`from`, `to` and `region` (`manual` or `auto`), and the summary names the region. `verify <step>` measures the shots of the step again and reports the deviation of the last one from
the predicted curve inside the step's range, after removing their mean offset, so only the shape counts. It also
gives a verdict on the third-octave bands in the range: pass when every band lies within 1 dB of the prediction
(`Tuning::ACCEPT_DB`, the acceptance band of home session A3), else fail at the worst band. With fewer than two
bands in range there is no verdict. The verdict informs only; the exit code stays 0 and revert stays your call. An inverted high pass often reads "polarity unclear" in `check`; `align` settles it.

#### Correcting a proposal

`edit <step> <path>=<value>…` (`POST /api/tuning/edit`, the To column of the Tuning page) changes the target
value of changes the proposal already makes, before apply. A setting the step did not propose stays a job for a
new proposal or the editor. The edited changes keep the proposal's values before, so apply still refuses a
setting changed since the proposal with a 409, and a value is validated as the write would validate it; a
delay above 32640 samples (680 ms) is refused. The
prediction follows the edit through one model for every step (`OutputChange`): the mean over the step's outputs
of their chain after the change divided by their chain before, with delay, polarity, gain, PEQ bands, EQ Bypass,
HPF and LPF as the laptop rig plays them and the compressor left out. Steps 3, 4 and 7 add its magnitude to the
measured curve; steps 5 and 6 rebuild the sum of both groups from the step's last take. `edit <step>` without
values restores the proposal as it was made. Apply, verify and revert work on the edited proposal as on any other.

### Bench run: `sdwa5-dsp:bench`

```bash
SDWA5_DSP_CAPTURE_DEVICE=plughw:CARD=UMC1820,DEV=0 bin/console sdwa5-dsp:bench
bin/console sdwa5-dsp:bench --mic-map=out7:5,out5:7 --reference-output=out6 --reference-input=6 --skip-shapes -y
```

The command runs the bench checks of the device rig on loopbacks in one go. Output A and output B of `--mic-map`
each play into the input named after them, and `--reference-output` plays into `--reference-input`. B gets the
planted errors. The first failing check stops the run, and the device is put back in every case, also after an
error or Ctrl+C. The reference output must not be linked with A or B.

| Check | Measures | Passes when |
|---|---|---|
| B0 | the raw configuration through the bridge's `config` op | it is read |
| B1 | A and B with polarity, phase, delay, filters, EQ and compressor neutral | each normal, third octaves 100 Hz to 10 kHz within ±0.2 dB of their mean, mean γ² ≥ 0.98; B − A within ±0.1 sample |
| B2 | B inverted and 12 samples late | the device reads both back; only B inverted; B − A 12 ± 0.1 samples |
| B3 | A low-passed, B high-passed at 1 kHz LK -24, B still inverted and late | align proposes invert and −12 ± 0.1 samples, changes only B's phase and delay, apply reads them back; the sum of both solos 500 Hz to 2 kHz within ±0.2 dB |
| B4 | revert and the planted values written back | the configuration equals B0 |
| B5 | a `sdwa5-dsp:tune take` killed by SIGKILL during its recording | it leaves the restore file, the replay works, the configuration equals B0 |
| B6 | `sdwa5-dsp:filter-shapes` on A, all cases (ca. 4 minutes, `--skip-shapes` skips it) | every case fits the model |

The bench works around three limits of the single commands. `dump` cannot open the device while the bridge holds
it, so the configuration comes from the bridge. `revert` puts back only what `apply` wrote, so the bench notes the
value of every path before it plants it and writes them back itself. `verify` records a sum shot on the input of
its first output only, so the bench sums the two solos numerically. The run directory `<dir>/bench-<time>/` keeps
the takes, the session backup, `before.bin`, `after.bin`, `shapes.json` and `bench.md`, the report table for
[docs/measurements.md](measurements.md).

## DCX2496 over RS-232: `sdwa5-dsp:dcx`

The Behringer DCX2496 is read and set over a USB-to-RS-232 adapter at 38400 baud 8N1 without flow control, as in
the field session (docs/measurements.md "DCX2496 serial control"). Framing, dump layout and parameter numbers come
from [DuinoDCX](https://github.com/lasselukkari/DuinoDCX) `Ultradrive.cpp` and its UI
[dcx-ui](https://github.com/lasselukkari/dcx-ui) `src/dcx2496/`; both sources agree on all 707 parameter
locations. `tools/dcx2496-tables.mjs` regenerates `src/Dcx/Tables.php` from them.

```bash
bin/console sdwa5-dsp:dcx search                       # every DCX2496 on the line: id, firmware, name
bin/console sdwa5-dsp:dcx ping                         # level LEDs, proof that device id 0 answers
bin/console sdwa5-dsp:dcx state --save=var/dcx/a.json  # readback (twice, byte-equal) as a table; --json for every value
bin/console sdwa5-dsp:dcx set out2.gain=-3 out2.mute=off out1.eq2.frequency=12000
bin/console sdwa5-dsp:dcx restore var/dcx/a.json       # writes every differing value back and checks the readback
```

`--port` names the adapter (default `$SDWA5_DSP_DCX_PORT`, else `/dev/ttyUSB0`), `--id` the device id set on the
DCX2496 (0 in the field). A path is `setup.<name>`, `inA`…`inC`, `inSum` or `out1`…`out6`, then `.eq<n>.` for EQ n
and the parameter in snake case as `state --json` lists it: `gain` (dB), `mute`, `delay_on`, `long_delay` (cm),
`short_delay` (mm, outputs), `polarity`, `source`, `highpass_filter` (`off`, `but6`…`lr48`),
`highpass_frequency` (Hz, nearest step), `eq_on`, `eq_number`, `eq2.gain`, `eq2.q` and so on. The delay in ms is
the distance divided by the speed of sound, 331.3 + 0.606 · T m/s with the set air temperature when delay
correction is on, else 20 °C.

`set` and `restore` show every change and ask before writing unless `--yes`. They save the state before to
`var/dcx/before-<time>.json` and print the `restore` command that undoes them, with this `--port` and `--id`,
before they write, so a failed write still has its way back. The question names the mute. A write sends at most 8 changes per direct command.
It mutes every output that plays and switches the links off, writes the settings, switches the links on again and
unmutes last, and reads the whole state back after each step. A step that fails leaves the outputs muted, and the error
names the step. Expect ca. 5 s of silence; a write of mutes alone has none. `restore` writes only the
difference it showed and refuses a device that changed since; it refuses a file saved from another port or device
id unless `--any-target`, and also takes the per-DSP backup `backup-<id>-dsp<n>.json` of a tuning session. Ping and
dump answers must carry the asked device id, so a second unit on the line cannot answer for it. A lock file in
`/run/lock`, named after the device a path resolves to, keeps the editor and the CLI from using the adapter at the
same time, also when one names `/dev/serial/by-id/…` and the other `/dev/ttyUSB0`. A line that takes no bytes for
2 s and an unplugged adapter fail instead of hanging. A frequency more than 1/6 octave from the device's range is
refused, so `out3.highpass_frequency=2.5` does not become 20 Hz. Preset recall is not implemented: neither source
covers it.

With a link on, the DCX2496 also changes values nobody wrote (measured in the hall on 2026-12-17). The crossover link
moves the partner of a crossover frequency by the ratio of the write: Out2's high-pass from 184 to 2510 Hz took Out1's
low-pass from 2510 to 20000 Hz. The stereo link A+B in configuration lhlhlh copies every setting of a way but mute, name
and source to the same way of the other systems. The links are off while this tool writes, so `set` gives the linked
ways the same value itself, lists them before it asks, and refuses two values for linked ways. It leaves the partner of
a crossover frequency alone, so name both sides. The wizard's writes and its revert work the same way.

In a tuning session the DCX2496 shows its six outputs in the output schema of the 8x8: gain (shown up to +12 dB),
mute, phase as polarity, delay in samples, HPF and LPF as frequency index and slope (BW -6/-12/-18/-24/-48,
BL -12/-24, LK -12/-24/-48), `eq_bypass` and nine PEQ bands (Peak, Low Shelf, High Shelf). A band is active while
its number is below the DCX's EQ number, so only the last bands can be bypassed. Other changes are refused. A write
that does not read back right is undone natively before the error goes up. `tune apply` counts its paths as
touched before it writes, so `tune revert` also covers a write that landed partly, and `tune revert` puts the
DCX2496's paths back natively from its per-DSP backup, because the schema loses values (+15 dB reads as +12 dB).
The editor's DCX2496 page reads the device on request. It shows every value of the readback as
the device groups it: the setup, inputs A, B, C and Sum, and outputs 1 to 6 with name, limiter, phase and filters.
A delay, EQ or dynamic EQ cell shows what `state` prints and opens into its details: the delay switch and distances,
the bands 1 to the EQ number (also while the EQ is off) and every dynamic EQ value. `App\Dcx\DcxSheet` formats both
the page and the `state` table, so both read alike; `GET /api/dcx` sends it as `sheet` beside the raw `state`.

The page's Write card does what `set`, `restore` and `state --save` do, through the same `App\Dcx\DcxWriter`:

| Route | Body | Answer |
|---|---|---|
| `GET /api/dcx/files` | | `presets` in `files/presets/`, `backups` in `var/dcx/`, newest first |
| `POST /api/dcx/preview` | `{"preset": name}`, `{"backup": name}` or `{"values": ["out1.gain=-3"]}`, optional `"any_target": true` | `sha256` of the state now, `changes` (`path`, `now`, `write`), `links` that are on |
| `POST /api/dcx/write` | the same with the preview's `sha256`, optional `"time": "18:05"` to log it | `sha256`, `sheet`, `backup`, `changes` |
| `POST /api/dcx/save` | `{"name": name}` | `name`, `sha256`; an existing preset is refused |

A write holds the measurement lock, so it answers 409 while a take runs, and also when the device changed since the
preview. An error after the backup names it. With `time` and an open event the write adds a row to the event's log; when
that fails, the answer holds `log_error` and the write still counts.

### Event page

An event is a directory `files/measurements/<date>-<name>/` with the log `context.md` and the mic places `spots.json`.
`App\Event\EventStore` keeps both, and `var/event.json` names the open one. The log is only appended to, and an existing
`context.md` is never replaced. Saving new places keeps the former ones as `spots-<date>-<time>.json`. Times come from
the browser, because the board's clock may be wrong at a venue.

| Route | Body |
|---|---|
| `GET /api/event` | |
| `POST /api/event/open` | `{"slug": "2026-12-19-krampustek"}`, created when new |
| `POST /api/event/log` | `{"time": "18:05", "step", "note"}` |
| `POST /api/event/spots` | `{"time", "temperature_c": 20, "inputs": {"1": {"mic", "spot", "distance_cm", "height_cm"}}}`, also logged |

Every route above answers `current`, `sessions` (newest first), `rows` (the last 30 of the log) and `spots`. Without an open
event the last two routes answer 409.

The card Show base writes the preset files of the server. For the 8x8 it uses `App\Preset\MatrixPreset`, as
`sdwa5-dsp:apply <file>` does: save the device to `var/presets/before-<date>-<time>.bin`, stop the gain riders, write the
dump, read back and name every setting that still differs. Name, test tone and the bytes the unit keeps for itself do not
count. The DCX2496 goes through `/api/dcx`.

| Route | Body | Answer |
|---|---|---|
| `GET /api/presets` | | `matrix` and `dcx` in `files/presets/`, `backups` of the 8x8 |
| `GET /api/presets/file/<name>` | | the listed `.bin` or `.dcx.json` file as a download, else 404 |
| `POST /api/presets/preview` | `{"preset": name}` or `{"backup": name}` | `differences`, such as `outputs.4.gain` |
| `POST /api/presets/apply` | the same, optional `"time"` to log it | `backup`, and the `differences` that remain |

Preview and apply hold the measurement lock, so they answer 409 while a take runs. Apply also refuses while a cut-off
measurement waits to be put back.

The card Pre-event check runs `App\Event\PreEventCheck`, as `sdwa5-dsp:pre-event <8x8 preset> <dcx preset>
[--expect-version=…]` does, which exits 1 when a line fails. `POST /api/event/check` takes `{"matrix", "dcx", "version",
"time": <unix seconds>, "clock": "18:05"}`, logs the result with `clock` and answers `{"lines": [{"key", "ok", "text"}]}`,
where `ok` is `null` when nobody can tell. The keys are `version`, `take`, `restore`, `matrix`, `dcx`, `slot`, `services`
and `clock`. It changes nothing.

The card Mics checks the inputs and matches the mics:

| Route | Body | Answer |
|---|---|---|
| `GET /api/event/mics` | | `files`: the calibration files of the event to use |
| `POST /api/event/mics/check` | `{"mics": [1, 2, 3], "reference_input": 6, "device", "seconds": 30, "time"}` | `take`, `ok`, `inputs` with `input`, `role`, `peak_db`, `peak_at`, `clipped`, `problem` |
| `POST /api/event/mics/match` | `{"set": "match", "relative": 1, "time"}` | `accepted`, `mics` by input with `spread`, `band`, `accepted`, `points`, `left_out`, `problem`, and `files` by input |

- The check (`App\Measurement\MicCheck`) records without a signal as `mic-check-<n>.wav` with the result in
  `mic-check-<n>.check.json`. It names digital silence, clipping, a mic without a tap above −50 dBFS, a mic whose loudest
  moment is not after that of the mic before it, and a loopback above −60 dBFS.
- The match (`App\Measurement\MicMatchSet`) takes a set of at least three takes without a calibration file and compares
  the curves of [Mic matching](#mic-matching-sdwa5-dspmic-match) per mic. When every mic agrees within 1 dB in all bands
  that every take has, it writes `<event>-<set>-r<N>-in<input>.txt` for every take, and those of the first take are the
  ones to use. Otherwise it writes nothing.
- Both log what they found.

The card Show pair sends `POST /api/event/pair` `{"time", "suffix": ""}`. `App\Event\ShowPair` reads both devices under the
measurement lock and then writes `<event>.bin` and `<event>.dcx.json`, or `<event>-<suffix>`, into `files/presets/`, never
over an existing file. The answer names `matrix` and `dcx` with `file` and `sha256`: the one of the 8x8 is that of the
file, the one of the DCX2496 that of its state, as in the file's own `sha256`. A DCX2496 that does not answer gives 409 and
no file.

The card Arrivals sends `POST /api/event/arrivals` `{"set"}`. `App\Event\Arrivals` turns the taped distances into times with
331.3 + 0.606 × temperature m/s and compares the differences between the mics with those of `transfer.onset`. The answer
holds `mics` by input with `distance_cm`, `taped_ms`, `measured_ms`, `spread_ms`, `error_ms`, `unclear` and `ok`, then
`offset_ms`, the delay of the first clear mic beyond its distance, and `ok`. A mic is ok up to 0.5 ms (17 cm), and unclear
when a take found no arrival there or the takes spread by more. A set without Out5 or Out6 is refused, since subs alone
give no usable arrival. The sets come from `GET /api/event/venue`.

The card Venue against reference compares the band levels of two take sets, as `tools/event/band_levels.py` does:

| Route | Body | Answer |
|---|---|---|
| `GET /api/event/venue?session=<event>` | | `sets` without the bad ones, of the open event by default, and `calibrations` |
| `POST /api/event/venue` | `{"set", "ref_set", "session", "compare", "compare_ref_set", "pairs": {"1": 1, "2": 3, "3": 2}, "cal": {"2": file name}}` | `bands` with `hz`, `label`, `spots` by input (`venue`, `reference`, `difference`) and `mean`, `sub` by input, `rms`, `pairs`, `warnings` |
| `POST /api/event/venue/target` | `{"session", "compare", "compare_ref_set", "cal", "name", "time"}` | `target`: the file name |

- `App\Event\BandLevels` takes the power mean over the takes of a set and subtracts a calibration only where a take had
  none. Every mic is relative to its mean from 1 to 4 kHz, taken from `ref_set` when given.
- `App\Event\VenueComparison` pairs the spots. `sub` is the mean of 50 to 100 Hz over that of 1 to 4 kHz, `rms` covers the
  differences from 40 Hz to 16 kHz. A set and its `ref_set` played at different gains give a warning.
- The target is the mean of the reference over its mics, smoothed over three bands, as `target-<name>.txt` in the open
  event. A file that exists is not replaced.

The card Take sets takes sets into the event's directory, see [Take sets](#take-sets). A set of three takes of 20 s takes ca.
2 minutes 5 seconds on the board plus the countdown, and the countdown overlay's Cancel ends it.

| Route | Body | Answer |
|---|---|---|
| `GET /api/event/takes` | | `sets` as in `<set>.set.json`, newest first, `devices`, `device`, `calibrations` in `files/calibration/` |
| `POST /api/event/takes` | `{"set", "outputs": "out5,out6", "mics": [1, 2, 3], "reference_input": 6, "reference_output": "out7", "device", "seconds": 20, "trim": -20, "signal": "pink", "repeats": 3, "reason", "cal": {"2": file}, "amp", "note", "time"}`, empty `outputs` plays every output as set | `set`, with `error` when it ended early |
| `POST /api/event/takes/flag` | `{"set", "flag": "bad" or null, "note", "time"}` | `set` |

Single takes named `<name>-r1`, `-r2` and so on count as a set too. The last two routes log what they did. A set records
300 s at most.

### Bench test

Neither the adapter model nor the cable is known. ddev's web container reaches the adapter through
`.ddev/docker-compose.hidraw.yaml`, which allows the USB serial major (`c 188:* rmw`) and sets `SDWA5_DSP_DCX_PORT`
to the host's first `ttyUSB` node, once `udev/70-sdwa5-dsp.rules` is installed on the host. That rule also keeps
ModemManager from probing the adapter. On the VIM3 the user `sdwa5-dsp` needs the group `dialout` (`docs/vim3.md`).

```bash
lsusb                                                  # the adapter's chip: pl2303, ch341, ftdi or cp210x
sudo dmesg | grep -i tty                               # its node, e.g. ttyUSB0; the user needs the dialout group
bin/console sdwa5-dsp:dcx search --port=/dev/ttyUSB0
bin/console sdwa5-dsp:dcx state --save=var/dcx/bench.json
bin/console sdwa5-dsp:dcx set out6.gain=-1             # one write that changes a value on a muted output; prints its undo
bin/console sdwa5-dsp:dcx restore var/dcx/bench.json
bin/console sdwa5-dsp:dcx state                        # sha256 equal to the first readback
```

Open for the bench: whether the DCX minds the DTR and RTS that Linux raises on open, whether a dump right after a
direct command already shows it, the most changes per direct command, whether raising the EQ number activates EQ
slots as DCX Remote's "add EQ" does, and whether answers of a unit with a nonzero id carry that id (a refused
answer names the id it came from).
