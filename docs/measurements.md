# Measurements

The first measurements with a Behringer UMC1820, two measurement mics and the 8x8's own test tone, taken on
2026-09-28 and 2026-09-29 with `sdwa5-dsp:measure` ([automation.md](automation.md#measurements-sdwa5-dspmeasure)).
This page lists the setup, the commands and the results. The facts about the 8x8 are also summarised in
[protocol.md](protocol.md#signal-chain). The recordings and their JSON files stay in `var/measure/` on the
measuring machine and are not part of the repository.

## Setup

- The UMC1820 records at 48 kHz in `S32_LE` inside ddev, with `SDWA5_DSP_CAPTURE_DEVICE=plughw:CARD=UMC1820,DEV=0`.
  Mic 1 is on IN1 and mic 2 on IN2, with +48V on for inputs 1 to 4.
- The loopbacks go to the rear line inputs as XLR, with +48V off for inputs 5 to 8, PAD pressed and the gain
  knobs at minimum. 8x8 OUT7 goes to IN5. 8x8 OUT6 goes to IN6 as the reference loopback, because the rack's
  output panel had a broken connection on output 8 until 2026-12-16 (see B1).
- The amplifiers were off for the bench tests B1 to B6 and the meter calibration. The speaker tests at the end
  of the page ran with the amplifiers on and used Out7 as the reference.
- The bridge in ddev holds the 8x8 on USB. Every session starts from a saved state and ends with a byte
  comparison of the configuration against it.
- The test tone enters before the input gain (B2). The preset in use keeps every input at gain raw 0, which the
  editor shows as -60 dB and which mutes the input (see Meters). The input that feeds a played output was set to
  0 dB for the tests and back to raw 0 afterwards.
- For the meter calibration the bridge's event stream (`/api/events`) was recorded next to every run.

The runs below played Out7 against the reference. The compressor and gain settings of B3 to B6 were written
through `/api/write` before each run and put back afterwards.

```bash
ddev exec bin/sdwa5-dsp measure out7 -c 5,6 --relative=6 --reference-output=out6 --save=b1-out7-vs-out6
ddev exec bin/sdwa5-dsp measure out7 -c 5,6 --relative=6 --reference-output=out6 --signal=sine:100 --save=b3-limit-40
ddev exec bin/sdwa5-dsp measure out7 -c 5,6 --relative=6 --reference-output=out6 --trim=-6 --signal=sine:5k --save=img-5k-trim-6
```

## Measurement chain

- The line inputs with PAD and minimum gain have a floor of -109 dBFS RMS.
- The mics have a floor of about -71 dBFS in a quiet room, -71.2 dBFS on IN1 and -70.3 dBFS on IN2. The same
  room sounds read 2 to 3 dB louder on IN2. Whether the gain knobs or the capsules differ is left to the mic
  matching test, which needs a speaker playing.
- The UMC1820 sometimes starts a capture with a click shorter than 5 ms, up to -16 dBFS on a line input that
  is silent afterwards. It never showed on the mic inputs. With the click in the analysis, a muted input read
  -75.5 instead of -108.7 dBFS, and the peak and the crest factor of quiet signals were wrong. Since 0.13.1
  `sdwa5-dsp:measure` leaves the first 100 ms of every recording out of the analysis.

## B1: loopbacks

- OUT7 on IN5 reads 0.2 to 0.3 dB above OUT6 on IN6 in every third octave from 20 Hz to 20 kHz. The two
  inputs are matched well enough for a reference loopback.
- OUT8 on IN6 read 10.7 dB below OUT7 up to 1 kHz and only 8.1 dB below it at 20 kHz, which looks like a
  resistor with a capacitor across it in series with the signal. With the two cables swapped at the UMC, the
  fault moved to IN5. It followed the OUT8 path, and a broken connection turned up in the rack's output panel
  on output 8.
- On 2026-12-16, after OUT8 and further joints of the 8x8 had been resoldered, every output was looped into
  IN5 against OUT7 on IN6, recorded on the VIM3 with the UMC1820 on its USB. For the takes every output took in1
  alone, with phase normal, delay 0, EQ bypassed and HPF, LPF and compressor off, so that each output and OUT7
  carried the same signal. Every output reads -0.1 to +0.2 dB against OUT7 in every third octave from 20 Hz to
  20 kHz, and none clips. OUT8 reads like the others, so the repair holds. The recordings, their JSON files and
  the 8x8 configuration from before the takes stay in `files/measurements/2026-12-16-egitlweg-6-hall/` on the
  VIM3 and the notebook and are not part of the repository.

| Output | IN5 RMS | Against OUT7 on IN6 |
|---|---|---|
| OUT1 | -42.8 dBFS | +0.1 dB up to 6.3 kHz, -0.1 dB at 20 kHz |
| OUT2 | -42.7 dBFS | +0.1 dB up to 3.15 kHz, +0.0 dB above |
| OUT3 | -42.6 dBFS | +0.2 dB up to 40 Hz, +0.1 dB above |
| OUT4 | -42.7 dBFS | +0.2 dB up to 31.5 Hz, +0.1 dB above |
| OUT5 | -42.6 dBFS | +0.2 dB up to 5 kHz, +0.1 dB up to 16 kHz, +0.0 dB at 20 kHz |
| OUT6 | -42.6 dBFS | +0.1 dB up to 8 kHz, +0.0 dB above |
| OUT8 | -42.7 dBFS | +0.1 dB up to 10 kHz, +0.0 dB above |

```bash
cd /srv/sdwa5-dsp

sudo -u sdwa5-dsp php bin/sdwa5-dsp measure out8 \
    --device=plughw:CARD=UMC1820,DEV=0 \
    --channels=5,6 \
    --relative=6 \
    --reference-output=out7 \
    --dir=files/measurements/2026-12-16-egitlweg-6-hall \
    --save=b1-out8-vs-out7
```

## B2: where the test tone enters

Pink noise on Out7, which takes In7 only unless the table says otherwise.

| In7 | IN5 RMS |
|---|---|
| 0 dB | -42.6 dBFS |
| muted | -108.7 dBFS, the floor |
| -10, -20, -30 dB | -52.5, -62.6, -72.6 dBFS |
| In7 and In8 routed, both at 0 dB | -36.7 dBFS |
| In8 alone routed | -42.5 dBFS |

- The generator feeds every input before its gain and its mute. An output plays the tone only through the
  inputs it takes, and so does the Aux.
- The input gain is exact within 0.1 dB.
- Two routed inputs add 5.9 dB. The generator is one coherent source for every input rather than one
  independent source per input, which would add 3 dB.
- Pink noise plays 15 dB louder than the sine, -42.4 against -57.3 dBFS RMS with the same gains.
- The sine frequency index lives at footer byte +50 of the configuration. Writes of 17, 5 and 0 each showed
  up there after a fresh read. Before 0.13.1 the model did not read it, so the editor showed 1 kHz whatever the
  device held, and every restore of `sdwa5-dsp:measure` and the auto EQ wrote 1 kHz back.

## Output gain at compressor ratio 1:1.0

The output gain is exact at every compressor ratio except 1:1.0, which is the factory setting. At 1:1.0 every
output gain other than 0 dB acts more strongly than set. The steps below start from 0 dB with pink noise on
Out7. At 1:1.1 and at Limit the threshold was +20 dB, so the compressor did not work.

| Set | At 1:1.0 | Model | At 1:1.1 or Limit |
|---|---|---|---|
| +12 dB | +19.7 dB | +21.3 dB | +12.0 dB |
| +9 dB | +15.0 dB | +15.5 dB | |
| +6 dB | +9.7 dB | +10.0 dB | +6.0 dB |
| +3 dB | +4.7 dB | +4.8 dB | |
| -1 dB | -1.5 dB | -1.5 dB | |
| -3 dB | -4.2 dB | -4.2 dB | |
| -6 dB | -8.2 dB | -8.0 dB | -6.0 dB |
| -12 dB | -15.1 dB | -14.7 dB | -12.0 dB |
| -20 dB | -23.4 dB | -23.0 dB | -20.0 dB |
| -30 dB | -33.4 dB | -33.0 dB | |
| -40 dB | -43.3 dB | -43.0 dB | |

The table gives the change of the RMS level, which includes the mirror image described below. Out8 followed
the same law within 0.7 dB. The law held at two signal levels 15 dB apart, since the pink noise and a 100 Hz
sine 15 dB quieter both lost 8.2 to 8.3 dB of RMS level at -6 dB.

The numbers follow one law. Every second sample gets the output gain twice, so with the gain A as a factor the
samples alternate between A and A², and the level becomes 10 · log10((A² + A⁴) / 2). That is the model column,
which fits every row within 0.5 dB up to +9 dB. At +12 dB the samples that get the gain twice probably reach
the output ceiling of B5, and the level stays 1.6 dB below the model. A 5 kHz sine follows the same law within
0.2 dB (B6).

A gain that alternates between two values from one sample to the next also mirrors the signal at 24 kHz minus
each frequency. The image lies at (1 − A) / (1 + A) of the signal, which is 9.6 dB below it at -6 dB.

| Sine at -6 dB | Image | Image below the tone |
|---|---|---|
| 100 Hz | 23.9 kHz | 13 dB |
| 1 kHz | 23 kHz | 10 dB |
| 5 kHz | 19 kHz | 10 dB |
| 10 kHz | 14 kHz | 10 dB |

The image of the 100 Hz sine probably reads lower because the UMC1820's input filter already cuts near
24 kHz. At 0 dB the image is more than 75 dB below the tone. With pink noise at -20 dB the image lifts the top of the
spectrum, so that the band from 16 to 20 kHz reads 4.7 dB higher than the band from 1 to 2 kHz, and the band
from 23.5 to 24 kHz 19 dB higher. Every compressor adds the same image while it works, whatever its ratio
(B6).

At ratio 1:1.1 with the threshold at +20 dB, which is above the output ceiling of B5, the gain is exact and
the spectrum stays flat within 0.2 dB up to 24 kHz at -20 dB. Limit at +20 dB keeps the gain exact without an
image as well (B6). Since 0.13.1 `sdwa5-dsp:measure` runs a trimmed output at 1:1.0 that way for the recording
and puts its compressor back afterwards. It warns about a played output at 1:1.0 whose own gain is not 0 dB.

## B3: limiter and threshold

A 100 Hz sine on Out7, which reads -54.2 dBFS peak on IN5 without limiting.

| Out7 compressor | IN5 peak | IN5 RMS |
|---|---|---|
| 1:1.0 | -54.2 dBFS | -57.3 dBFS |
| Limit at +20, +10, 0, -10 and -20 dB | -54.2 dBFS | -57.3 dBFS |
| Limit at -30 dB | -55.6 dBFS | -59.1 dBFS |
| Limit at -40 dB | -64.1 dBFS | -69.4 dBFS |
| Limit at -10 dB, gain +12 dB | -34.3 dBFS | -38.4 dBFS |

- The limiter works on the peak. Once it limits, the peak on IN5 sits at the threshold minus 24.2 dB, which
  held at -40 dB and at -10 dB within 0.1 dB. The offset belongs to this UMC setting, PAD and minimum gain.
- At -30 dB the unlimited peak sits right at the threshold minus 24.2 dB and still lost 1.4 dB.
- Limiting distorts the sine with an attack of 50 ms and a release of 200 ms. The second harmonic is 45 dB
  below the tone with 1.4 dB of limiting, 39 dB below it with 4 dB and 38 dB below it with 10 dB.
- The threshold scale is confirmed as relative, one decibel of threshold per decibel of output. Whether it
  means dBu at the output connector needs a voltmeter on a 100 Hz sine.
- The relation depends on the frequency. By the peak relation above, the 100 Hz sine at unity sits at
  -30.0 dB. The sines of 100 Hz, 1 kHz, 5 kHz and 10 kHz read the same on IN5 within 0.1 dB, and the first
  three read the same on the meters. A limiter holds the 1 kHz and the 5 kHz sine at -27.8 dB (limiter onset
  under Meters). A threshold therefore holds a 100 Hz signal about 2.2 dB higher than a 1 kHz signal.

## B4: gain before the compressor

- With Limit at -40 dB and the gain lowered from 0 to -6 dB, the peak on IN5 stayed at -64.1 and -64.2 dBFS.
  The output gain comes before the compressor, so the threshold stays the real output limit whatever the gain.
- With Limit at -30 dB the same step put the peak at -60.1 dBFS, 6 dB below the unlimited level, because the
  signal then stays below the threshold.

## B5: output ceiling

Pink noise on Out7 at 1:1.1 from +20 dB, so every gain is exact.

| In7 | Out7 | IN5 RMS | IN5 peak | Crest factor |
|---|---|---|---|---|
| 0 dB | 0 dB | -42.5 dBFS | -29.8 dBFS | 12.7 dB |
| 0 dB | +12 dB | -30.5 dBFS | -18.2 dBFS | 12.3 dB |
| +12 dB | 0 dB | -30.4 dBFS | -18.5 dBFS | 11.9 dB |
| +12 dB | +6 dB | -24.4 dBFS | -12.3 dBFS | 12.1 dB |
| +6 dB | +12 dB | -24.6 dBFS | -12.3 dBFS | 12.4 dB |
| +9 dB | +12 dB | -21.7 dBFS | -10.8 dBFS | 10.9 dB |
| +12 dB | +12 dB | -19.6 dBFS | -9.4 dBFS | 10.2 dB |

- The crest factor holds at 12 dB up to -12.3 dBFS peak and falls above it, while IN5 records no clipped sample.
  The 8x8 clips at about -11 dBFS peak on IN5. By the relation of B3 that is a threshold of about +12.5 dB.
  If the threshold scale is dBu, the ceiling lies 5.5 dB below the 18 dBu that the rig's limiter sheet assumes
  as the 8x8's maximum output. B3's relation holds for 100 Hz. By the 1 kHz relation the ceiling is about
  +14.8 dB, 3.2 dB below the sheet's value.
- Whether the ceiling is analog or digital is open. The sine cannot reach it, since its peak stays near
  -18 dBFS even with +12 dB on In7 and on Out7.

## B6: the image of a working compressor

A 5 kHz sine on Out7 at the rig's bus settings, which are Limit with an attack of 1 ms and a release of
3000 ms. One run used B3's times instead. The others kept the rig's times and changed the frequency, the ratio
or the signal. The depth is the drop of the RMS level on IN5 against the same signal with the threshold at
+20 dB. The image sits at 24 kHz minus the tone frequency and is given below the tone.

| Run | Signal | Compressor | Depth | Image | Model |
|---|---|---|---|---|---|
| `b6-a1` | 5 kHz | Limit at -31 dB | 4.89 dB | -14.4 dB | -14.1 dB |
| `b6-a2` | 5 kHz | Limit at -34 dB | 8.57 dB | -9.4 dB | -9.0 dB |
| `b6-a3` | 5 kHz | Limit at -40 dB | 15.27 dB | -4.6 dB | -4.2 dB |
| `b6-b2` | 5 kHz | Limit at -34 dB, 50 ms and 200 ms | 8.56 dB | -9.4 dB | -9.0 dB |
| `b6-c2` | 10 kHz | Limit at -34 dB | 8.53 dB | -9.2 dB | -9.0 dB |
| `b6-r1` | 5 kHz | 1:1.1 at -40 dB | 1.27 dB | -26.4 dB | -26.1 dB |
| `b6-r5` | 5 kHz | 1:2 at -40 dB | 8.32 dB | -9.7 dB | -9.3 dB |
| `b6-r9` | 5 kHz | 1:4 at -40 dB | 11.43 dB | -6.9 dB | -6.5 dB |
| `b6-r13` | 5 kHz | 1:10 at -40 dB | 13.78 dB | -5.4 dB | -5.0 dB |

- Without compression the image lies 79 dB below the tone (`b6-a0` and `b6-c0`), at the noise floor.
- The image follows the depth alone. Attack and release, the frequency and the ratio leave it where the depth
  puts it, as the four runs at about 8.5 dB of depth show.
- The law is the one of the output gain at 1:1.0. While the compressor lowers the gain by a factor g, every
  second sample gets the factor twice. The samples alternate between g and g², the RMS level drops by
  10 · log10((g² + g⁴) / 2), and the image lies at (1 − g) / (1 + g) of the tone. The model column computes
  the image from the measured depth that way. The measured image lies 0.2 to 0.4 dB below it at every depth,
  which fits a slight drop of the UMC1820 towards 19 kHz.
- By the law the depths mean gain reductions of 3.5, 6.5 and 12.5 dB at Limit, and of 0.9, 6.2, 8.9 and
  11.1 dB at 1:1.1, 1:2, 1:4 and 1:10. With the 5 kHz sine at -27.75 dB on the threshold scale (Meters), the
  static curves give 3.3, 6.3, 12.3, 1.1, 6.1, 9.2 and 11.0 dB, so the ratios work as labelled.
- The harmonics stay low. The second and the third harmonic lie at least 62 dB below the tone, even at 15 dB
  of depth.

| Gain reduction | RMS drop | Image below the tone |
|---|---|---|
| 1 dB | 1.5 dB | 24.8 dB |
| 3 dB | 4.3 dB | 15.3 dB |
| 6 dB | 8.0 dB | 9.6 dB |
| 10 dB | 12.6 dB | 5.7 dB |

Pink noise at the rig's bus settings, IN5 against IN6 per band, lifted against the band from 1 to 2 kHz:

| Band | Limit at -10 dB, 7.5 dB depth | Limit at -16 dB, 14.1 dB depth |
|---|---|---|
| 4 to 8 kHz | +0.1 dB | +0.4 dB |
| 8 to 12 kHz | +0.2 dB | +0.8 dB |
| 12 to 16 kHz | +0.4 dB | +1.5 dB |
| 16 to 20 kHz | +1.0 dB | +2.9 dB |
| 20 to 22 kHz | +1.9 dB | +5.0 dB |
| 22 to 23.5 kHz | +3.9 dB | +8.2 dB |
| 23.5 to 24 kHz | +10.2 dB | +15.2 dB |

The crest factor stays at 12.6 dB in both runs, so the limiter does not clip the peaks. It lowers the gain as
a whole, and its image lifts the top of the spectrum down to 12 kHz.

The output gain at 1:1.0, set directly on Out7 with a 5 kHz sine:

| Out7 at 1:1.0 | Level | Model | Image | Model |
|---|---|---|---|---|
| +6 dB | +9.9 dB | +10.0 dB | -9.9 dB | -9.6 dB |
| -6 dB | -8.1 dB | -8.0 dB | -9.9 dB | -9.6 dB |
| -12 dB | -14.8 dB | -14.7 dB | -4.8 dB | -4.5 dB |
| -20 dB | -23.1 dB | -23.0 dB | -2.1 dB | -1.7 dB |

With Limit at +20 dB instead, gains of -6, +6 and -10 dB gave -6.00, +6.00 and -10.00 dB, and the image
stayed at the noise floor, 70 dB or more below the tone. Limit or 1:1.1 at +20 dB is the way to switch the
compressor off.

## Meters

The meter reply of `40` carries 17 triplets for In1 to In8, Out1 to Out8 and the Aux, followed by
`00 ff ff 00`. Each triplet holds a 16-bit value, low byte first, and a third byte with 1/256 steps of it. The
value is logarithmic, with 128 steps per doubling of the amplitude or 21.26 steps per decibel.

```
dB = (value - 15906) · 20 · log10(2) / 128
```

The zero point puts the meters on the scale of the compressor threshold (limiter onset below). sdwa5-dsp shows
everything below -90 dB as -90 dB. Before 0.14.0 it used another formula. Under it an idle input at 0 dB gain
read -6.0 dB, the tone read -0.2 dB and a real step of 8.1 dB showed as 0.7 dB.

A 1 kHz sine on Out7 at 1:1.1 from +20 dB, with the Out7 gain stepped. IN5 is the level in the band of the
tone, against 0 dB.

| Out7 gain | IN5 | Out7 meter | Steps per dB |
|---|---|---|---|
| +12 dB | +12.00 dB | 15569.8 | 21.27 |
| +6 dB | +6.00 dB | 15442.2 | 21.28 |
| 0 dB | 0.00 dB | 15314.6, which is -27.8 dB | |
| -6 dB | -6.00 dB | 15186.9 | 21.27 |
| -12 dB | -12.00 dB | 15059.2 | 21.28 |
| -20 dB | -20.00 dB | 14888.2 | 21.32 |
| -30 dB | -29.99 dB | 14676.9 | 21.26 |
| -40 dB | -39.97 dB | 14470.6 | 21.10 |
| -50 dB | -49.90 dB | 14250.3 | 21.28 |
| -60 dB, raw 0 | -79.1 dB, noise only | 1453.7 | |

- The steps per dB stay at 21.3 over 62 dB, so the scale is logarithmic with 128 steps per doubling.
- Gain raw 0 mutes. The band of the tone on IN5 holds only noise, and the meter reads 0x05AD (1453.7), which
  is what digital silence reads. A channel fed only by muted inputs or by inputs at raw 0 reads the same. The
  editor shows raw 0 as -60 dB.
- The meters tap after the gain and before the mute. In7 steps of +12, -12 and -30 dB moved the In7 and the
  Out7 meter to 15569.2, 15059.2 and 14676.5, the values of the same Out7 steps, and left Out6 alone. With In7
  muted, the In7 meter kept reading 15314.4 while the Out7 meter fell to 0x05AD. With Out7 muted, the Out7
  meter kept reading 15314.3.
- The output meters also tap after the compressor, since they follow a limiter (below).
- The meters read like an RMS meter. Pink noise at unity reads 14.35 dB above the sine on the meter, 14.5 dB
  above it in RMS on IN5 and 24.0 dB above it in peak. With pink noise the steps scatter between 20.3 and 21.7
  per set dB, because the noise level itself varies from run to run.
- With the generator on Analog Input and no signal, In7 reads 13827.6 at 0 dB gain, which is -97.8 dB. The
  Out7 meter follows the Out7 gain with it at 21.5 steps per dB.

### Limiter onset

A sine on Out7 at unity, with Limit, an attack of 50 ms, a release of 200 ms and a hard knee, and the threshold
walked down from +20 dB. The table gives the drop of the Out7 meter against the unlimited reading, which was
-27.8 dB for all three frequencies.

| Threshold | 100 Hz | 1 kHz | 5 kHz |
|---|---|---|---|
| -22 dB | -0.06 dB | -0.10 dB | -0.11 dB |
| -24 dB | -0.07 dB | -0.53 dB | -0.55 dB |
| -25 dB | -0.12 dB | -0.88 dB | -0.89 dB |
| -26 dB | -0.37 dB | -1.30 dB | -1.31 dB |
| -27 dB | -0.62 dB | -1.80 dB | -1.79 dB |
| -28 dB | -0.95 dB | -2.36 dB | -2.34 dB |
| -29 dB | -1.42 dB | -2.96 dB | -2.95 dB |
| -30 dB | -1.96 dB | -3.62 dB | -3.60 dB |
| -31 dB | -2.45 dB | -4.74 dB | -4.73 dB |
| -32 dB | -3.04 dB | -6.20 dB | -6.19 dB |
| -34 dB | -5.07 dB | -8.82 dB | -8.82 dB |
| -38 dB | -9.75 dB | -13.65 dB | -13.65 dB |

- 1 kHz and 5 kHz behave the same. Each drop, taken as the drop of the tone, (g + g²) / 2 by the law of B6,
  gives the gain reduction, and the threshold plus the gain reduction gives the level at which the limiter
  holds the sine. From -31 dB down that level settles at -27.7 to -28.0 dB. The zero point of the meter law
  puts the sine at unity at -27.8 dB, so a limiter holds a 1 kHz signal at its threshold as read on the output
  meter. Taken as drops of the RMS level instead, the level would drift from -27.6 to -27.0 dB, so the zero
  point holds within about 0.5 dB.
- The onset is soft. The limiter already works about 4 dB before the sine reaches the threshold and holds it
  only from about 3 dB past it.
- At 100 Hz the drop starts later and does not settle. The limiter holds the peak of the 100 Hz sine at the
  threshold (B3), and by that relation the sine at unity sits at -30.0 dB, 2.2 dB below its meter reading. A
  limiter therefore holds a 100 Hz signal about 2.2 dB above its threshold as read on the meter.

## What it means for presets

- An output that needs a gain other than 0 dB needs its compressor switched off another way than with ratio
  1:1.0. Limit or 1:1.1 with the threshold at +20 dB never compresses, keeps the gain exact and adds no image.
  At 1:1.0 the gain acts more strongly than set, and the output carries the mirror image, which lands in the
  audible range for every signal above 4 kHz.
- Every compressor adds the same image while it works, whatever its ratio and its times. It lies 15 dB below
  the signal at 3 dB of gain reduction and 10 dB below it at 6 dB. A limiter set as protection costs nothing
  while it stays idle, but a threshold that the programme reaches all the time colours the top end all the
  time.
- The output gain comes before the limiter, so changing the gain does not move the limit.
- The output ceiling is about +12.5 dB on the threshold scale at 100 Hz and about +14.8 dB at 1 kHz, so a
  threshold above that never limits.
- Gain raw 0, which the editor shows as -60 dB, mutes the channel.
- A limiter holds a 1 kHz signal at its threshold as read on the output meter, and a 100 Hz signal about
  2.2 dB above it. The meters show the level before the mute, so a muted channel keeps its reading.

## Speakers and amplifiers

One cabinet of every type, measured indoors on 2026-09-29 with the amplifiers on.

### Setup

- The DCX2496 was left out. The 8x8 split Tecnare L itself. Out1 took In5 for the woofer with a high-pass at
  185 Hz and a low-pass at 2520 Hz, both LK-24, and Limit at -10 dB. Out2 took In5 for the horn with a
  high-pass at 2520 Hz LK-24 and Limit at -20 dB.
- TIP10000q channel 1 drove the woofer and channel 2 the horn. MM14K #1 channel A drove a Flexy from Out3 and
  MM14K #4 a SKRAM from Out4. An Achenbach 18 was fed from Out6. Every amplifier knob stood at half. The DIP
  switch gains were not noted.
- The subs played full range, without a high-pass or a low-pass. Their compressors stood at 1:1.0 from +20 dB,
  which `sdwa5-dsp:measure` switches to 1:1.1 for the recording.
- In3 to In7 stood at 0 dB. In1 and In2 stayed at raw 0, since the preset loops Out1 and Out2 back into them.
- Out7 on IN5 was the reference loopback.
- Mic 1 and mic 2 stood side by side on axis, about 1 m in front of the cabinet. For the later runs they stood
  somewhat higher and farther away, since the room left no other place. With one position per cabinet in a
  room, every curve holds room modes and floor reflections, which can move a band below about 300 Hz by
  several dB.
- Every run played pink noise at `--trim=-20` for 10 s, unless the text says otherwise.

```bash
ddev exec bin/sdwa5-dsp measure out3 -c 1,2,5 --reference-output=out7 --trim=-20 --save=s4-flexy
ddev exec bin/sdwa5-dsp measure out1,out2 -c 1,2,5 --reference-output=out7 --trim=-20 --relative=1 --save=s4-c2c3-tecL-full
ddev exec bin/sdwa5-dsp measure -c 1,2,5 --signal=none --save=s4-s1-floor-mm14k1-on
```

### S1: noise floor and hum

The generator was on Analog Input with no signal, and mic 1 stood 1 m from the subs.

| Amplifiers | Mic 1 RMS | Third-octave bands |
|---|---|---|
| Off | -75.8 dBFS | -88 to -93 dBFS from 20 Hz to 5 kHz |
| MM14K #1 on | -71.5 dBFS | -81 to -82 dBFS at 200 Hz and from 315 to 500 Hz, the rest unchanged |

- There is no mains hum. The 50 Hz and the 100 Hz band stayed at the floor with every amplifier on.
- The fans of the MM14K add about 10 dB between 200 and 500 Hz. That stays more than 20 dB below the subs at
  -20 dB.
- The TIP10000q whines between 800 Hz and 1.25 kHz. While the horn played, whose high-pass keeps it out of that
  range, mic 1 read a steady -78 dBFS at 800 Hz and -76 dBFS at 1 kHz.
- `s4-s1-floor-amps-on` was recorded before the amplifiers were actually on and holds the floor with them off.
  `s4-s1-floor-amps-off` holds room noise and is not used.

### S2: subs

Mic 1 per band in dB, against each sub's own power mean from 40 to 125 Hz.

| Band | SKRAM | Flexy | Achenbach 18 |
|---|---|---|---|
| 20 Hz | -20 | -24 | -26 |
| 25 Hz | -8 | -24 | -18 |
| 31.5 Hz | -3 | -19 | -10 |
| 40 Hz | 0 | -3 | -1 |
| 63 Hz | -2 | -4 | -3 |
| 100 Hz | +1 | +1 | +2 |
| 160 Hz | -8 | -2 | -4 |
| 200 Hz | 0 | 0 | -9 |
| 250 Hz | 0 | -6 | -8 |
| 315 Hz | -1 | -12 | -6 |
| 400 Hz | -17 | -13 | -5 |
| 630 Hz | -17 | -9 | -6 |
| 1 kHz | -24 | -13 | -10 |
| 1.6 kHz | -20 | -17 | -15 |
| 2.5 kHz | -27 | -25 | -11 |

- The SKRAM reaches deepest and is 3 dB down at 31.5 Hz. The Achenbach 18 is 10 dB down at 31.5 Hz and about
  6 dB down at 35 Hz, which fits the 35 Hz in its sdwa5-3d spec. The Flexy falls below 40 Hz and is 19 dB down
  at 31.5 Hz.
- From 40 to 125 Hz all three stay within about 4 dB of flat. The dip at 63 Hz shows in all three and is
  probably the room.
- Above 125 Hz the SKRAM holds up to 315 Hz and then falls by 17 dB, while the Flexy falls from 250 Hz. The
  Achenbach 18 dips by 8 to 9 dB at 200 and 250 Hz and still plays 5 to 11 dB below its passband up to
  2.5 kHz, so the upper limit of 1500 Hz in its spec is too low. Whether the dip comes from the horn or from
  this position needs a second position.
- Mic 1 read -58.7, -57.7 and -56.7 dBFS from 40 to 125 Hz for the SKRAM, the Flexy and the Achenbach 18. The
  amplifiers differ and their gains were not noted, so this compares no sensitivities.
- Every sub sounded clean at -20 dB, without a rattle or a buzz.
- The runs `s4-s2-out3` to `s4-s2-out3-d` had the mics several metres from the Flexy. `s4-flexy` repeats them
  at about 1 m, and `s4-achenbach-spl` repeats `s4-achenbach` within 0.3 dB.

### S2: Tecnare L

Mic 1 in dBFS, with each way at -20 dB. The last column plays both ways together. The horn is left out below
2 kHz, where only the whine of the TIP10000q and the floor reach the mic.

| Band | Woofer, Out1 | Horn, Out2 | Both |
|---|---|---|---|
| 125 Hz | -74.1 | | -73.8 |
| 160 Hz | -61.7 | | -61.9 |
| 200 Hz | -52.2 | | -52.8 |
| 315 Hz | -49.1 | | -48.8 |
| 500 Hz | -45.7 | | -45.9 |
| 800 Hz | -52.6 | | -52.4 |
| 1.25 kHz | -60.2 | | -61.0 |
| 2 kHz | -59.7 | -64.0 | -58.9 |
| 2.5 kHz | -66.6 | -60.6 | -58.6 |
| 3.15 kHz | -75.7 | -55.9 | -57.2 |
| 5 kHz | -93.0 | -51.8 | -52.9 |
| 8 kHz | | -52.7 | -52.8 |
| 12.5 kHz | | -50.8 | -52.6 |
| 16 kHz | | -53.4 | -54.5 |
| 20 kHz | | -63.5 | -64.5 |

- The woofer plays from about 200 Hz and is 10 dB down at 160 Hz, where the 185 Hz high-pass and the cabinet
  add up. It peaks at 500 Hz and falls from 800 Hz on, 14 dB below the peak at 1.25 kHz.
- The horn stays within 3 dB from 5 to 16 kHz at about -52 dBFS and rolls off above 16 kHz.
- Played together, the two ways leave a hollow from 1.25 to 2.5 kHz, about 7 dB below the horn's plateau and
  13 dB below the woofer's peak. The split in the 8x8 stood in for the DCX2496 and is not the rig's crossover,
  but the woofer's fall above 800 Hz belongs to the cabinet.
- Out1 at -30 dB instead of -20 dB lowered every band from 160 Hz to 2.5 kHz by 10 dB within 1.1 dB, so the
  woofer is linear at these levels.
- Tecnare R was not measured.

### S3: pinout and high-pass check

- Before the horn was connected, the high-pass was checked on the loopback. Out2, Out5 and Out6 with a
  high-pass at 2520 Hz LK-24 read 6.0 dB down at 2.5 kHz and 24.3 dB down at 1.25 kHz against their level from
  8 to 16 kHz. That is the corner of a Linkwitz-Riley filter and one octave at 24 dB per octave. Out2 was
  recorded on IN8 in `s4-hf-check-out2-in8`.
- The Tecnare takes both ways over one Speakon cable. In the TIP10000q's other output socket the horn signal
  reached the woofer and the woofer signal reached nothing. In the right socket channel 1 drives the woofer and
  channel 2 the horn.

### C2: mic matching

- Mic 2 reads 1 to 2.5 dB above mic 1 from 25 Hz to 6.3 kHz in every run with the capsules side by side, most
  bands at 1.5 to 2 dB. Above 8 kHz the difference falls to between +0.9 and -1.0 dB.
- The same curve in every run points to the capsules or the preamps rather than to the positions. Single bands
  of the Tecnare and the Achenbach 18 stray by up to 1 dB more, where a few centimetres between the capsules
  matter.
- A first run with one mic hanging towards the floor read 4 dB apart. The capsules have to stand side by side.
- `s4-c2-out4-parallel` and `s4-c2c3-tecL-full` keep the curve for the auto EQ with two mics.
- `sdwa5-dsp:mic-match` now turns such a take into calibration files for the further mics, see
  [docs/automation.md](automation.md#mic-matching-sdwa5-dspmic-match).

### C3: SPL offset

The meter at hand is a cheap one with A weighting only and a min, max and hold function. It was held at the
mics and read on max. Mic 1's level was A-weighted from its third-octave bands.

| Run | Mic 1 | Meter max | Offset |
|---|---|---|---|
| Tecnare L, both ways at -20 dB | -41.8 dBFS(A) | 81.3 dB(A) | 123.1 dB |
| Flexy at -14 dB | -60.1 dBFS(A) | 64.0 dB(A) | 124.1 dB |
| Achenbach 18 at -20 dB | -56.0 dBFS(A) | 69.4 dB(A) | 125.4 dB |

- With the gain knob of UMC1820 IN1 as set on 2026-09-29, 0 dBFS on mic 1 means about 123 dB SPL(A). The
  offset holds within about 2.5 dB.
- The max function catches the loudest moment of the noise, and the room noise weighs more in the quieter
  runs. Both lift the offset of the sub runs by 1 to 2.5 dB.
- The first Flexy reading at -20 dB, 66.1 dB(A), was disturbed by room noise and is left out.

### Open

- Tecnare R and the DIP switch gains of the amplifiers.
- The DCX2496's latency and the rig's crossover, which need the DCX2496 in the chain.
- A meter with C or Z weighting and a slow RMS reading would pin the SPL offset more tightly.

## Field measurement 2026-11-27 and 28

Sepp measured two partially active SdWa5 Tecnare tops and six of Vite's bass-reflex subs at Fortnox.
The subs were already arranged in two end-fire rows of three. Their dbx processor settings stayed
unchanged. The tops started from the preset stored on the Behringer DCX2496. The readback shows
100 Hz high-pass and 2510 Hz low-pass on OUT1/3, and 2510 Hz high-pass on OUT2/4, all Butterworth 24 dB/octave.
The setup photo suggests the left cabinet is the newly built clone and lacks horn flares.
The identity and equivalence of the left and right MF/HF compression drivers remain unverified.

### Measurement conditions and results

- Sepp used free REW 5.31.3, a Behringer UMC204HD and a Superlux ECM999. The comparison sweeps used
  48 kHz, 256k, −30 dBFS and an electrical timing loopback. Codex guided the REW UI. The session did
  not commission automated REW API sweeps.
- The room measured 15 × 4 × 2.5 m. The microphone was about 5 m in front of the tops at a height of
  1.25 m. P30 and M30 mark positions 30 cm right and left of centre when facing the speakers.
  Use SPL for relative comparisons.
- With 6.5 ms applied to top outputs OUT1–4, the energetic band average of the combined system from
  70 to 115 Hz increased by 2.1 dB left, 2.2 dB at centre and 1.8 dB right versus 0 ms. Each A/B pair
  kept its EQ fixed. The centre pair preceded the two final EQ filters and both side pairs used final EQ.
  The delay corresponds to about 2.23 m of propagation at 343 m/s. Cabinet response, filters and geometry
  contribute to the acoustic alignment.
- The final state kept OUT2 PEQ slot 2 at 12 kHz, −2 dB, Q 1, and OUT4 PEQ slot 1 at 3850 Hz, −3 dB, Q 1.
  The session returned to 6.5 ms, restored the input routing A/A/B/B/A/A and left all six outputs muted.
  Measurement 46 is the final centre response.
- Octave-band medians from the unweighted REW exports show that the left and right isolated woofers
  (measurements 04 and 02) differed by at most about 2 dB across 125 Hz–4 kHz. The left isolated
  mid/high (05) measured about 4.7 dB higher from 1–2 kHz, 2.9 dB higher from 2–4 kHz and 8.5 dB lower
  from 8–16 kHz than the right (03). The final EQ top measurements (45 and 44) still show the left
  about 3.8 dB lower from 8–16 kHz. These in-room comparisons establish an asymmetry. Identifying its
  cause requires checking the cabinet hardware, gain, placement and response under matched conditions.

### Top delay at three mic positions

The 6.5 ms delay raised the 70–115 Hz band average at all three positions. At each position the level
fell at 17–19% of the sampled frequencies. The pairs below isolate the delay. Comparing 42 with 46 instead
includes the two extra EQ filters and gives +2.03 dB at centre.

| Mic | Take at 0 ms | Take at 6.5 ms | Band change | 10th percentile | Points with a loss |
|---|---|---|---|---|---|
| Left (M30) | 50 | 49 | +2.11 dB | −1.69 dB | 26 of 138 |
| Centre | 42 | 43 | +2.17 dB | −0.35 dB | 25 of 138 |
| Right (P30) | 48 | 47 | +1.76 dB | −0.79 dB | 24 of 138 |

Use the unsmoothed REW exports in `Frequenzgang_und_Phase/`. Interpolate the level `L` in dB linearly
over log frequency at `70 × 2^(i/192)` Hz for `i = 0…137`. For each take, compute `10 × log10(mean(10^(L/10)))`.
Subtract the 0 ms result from the 6.5 ms result. For the 10th percentile, sort the 138 pointwise dB
differences in ascending order and take the 14th. This reproduces the three-position analysis in
`Auswertungen/spatial-delay-check/results-three-positions.json`. The separate centre analysis in
`Auswertungen/fine-tuning-check/results.json` uses 96 points per octave for the percentile and gives −0.57 dB.

### The tuning predictor against the field data

`tests/Tuning/RewValidationTest.php` checks the prediction of `sdwa5-dsp:tune`, the complex sum of solo
measurements, against the measurements of the ways playing together (2026-12-07). It reads the frequency
exports from the local dataset and runs only on demand:

```bash
ddev exec env SDWA5_DSP_REW_DIR=files/measurements/2026-11-27-tecnare-rew/Measurements vendor/bin/phpunit --group local-data
```

The phase of a frequency export already holds the delay to the loopback. It matches the transform of the
impulse response, whose time zero is the loopback, within 1° at 200 Hz, 1 kHz, 3 kHz and 8 kHz. So the exports
of one session share one time base and add up directly. The way exports cover 20 Hz–5 kHz (LF) and
500 Hz–20 kHz (HF), so the ways are compared between 500 Hz and 5 kHz, 1/6-octave smoothed, at points
within 30 dB of the peak.

| Case | Prediction | Measured | Largest deviation |
|---|---|---|---|
| Right top | 02 + 03 | 06 | 0.09 dB |
| Left top | 04 + 05 | 07 | 0.53 dB |
| Left top | 04 + 05 | 11 | 1.09 dB |
| Left top, HF inverted | 04 − 05 | 12 | 0.93 dB |
| Normal against HF inverted | 11 | 12 | 6.34 dB, so the inversion shows clearly |

For the subs against the tops, the solo sum 34 + 35 + 36 lies about 4.7 dB below the system measurement 42 over
40 Hz–10 kHz, so the solos and the system were measured at another level or EQ state. Only changes compare.
Delaying the tops by 6.5 ms raises the 70–115 Hz band by 1.5 dB in the prediction and by 2.2 dB between 42 and
43. Step 5 (`Align`) on the measured ways proposes +17.8 samples for the right HF (sum loss 1.86 dB to 1.21 dB
from 1.3 to 5.1 kHz), and an inverted left HF at −18.3 samples (2.80 dB to 1.16 dB). That repeats the
left/right asymmetry above at one mic position, which is no basis for a change.

### DCX2496 serial control

- Windows used a USB-to-RS-232 adapter on `COM3`, at 38,400 baud, 8N1, without flow control, DTR or RTS.
  The adapter model is unknown. DCX device ID 0 was verified. The port initially returned access
  denied while multiple DCX Remote instances were running. Direct access worked after those instances
  closed.
- The session used PowerShell with .NET `System.IO.Ports.SerialPort`. The `dcx-readonly.ps1` snapshot
  read two SysEx frames of 1015 and 911 bytes, checked repeated reads for byte equality, and wrote
  `part0.syx`, `part1.syx` and `snapshot.json` with SHA-256 hashes. The decoder checked those hashes.
- Separate scripts used narrowly scoped writes for mutes, polarity, input routing, delay and EQ. They
  checked expected state before changes and verified readback afterwards. The OUT2 HF EQ trial was
  confirmed live and the restore for that trial was tested offline. The session later read back both
  added EQ filters and the final delay. It left OUT5/6 protected during top-only testing.
- The final snapshot of 2026-11-28 at 04:36:58 shows short delay at 2230 mm (raw 1115) and long delay
  at zero on OUT1–4. `DcxState` reports 6.494 ms for each. The DCX inverted OUT1–3 and kept OUT4 normal.
  Only OUT2 and OUT4 had EQ enabled. For this snapshot `DcxState::hash()` (SHA-256 of `part0.syx` followed
  by `part1.syx`) returns
  `c13d29a2f462477dc73be5d69a35fee6c2d97d2c103a746d12cbbfa6b728291c`.
- For the editor, start with connection and read-only state snapshots. Use the share's script diffs
  and [DuinoDCX protocol definitions](https://github.com/lasselukkari/DuinoDCX/blob/master/DuinoDCX/Ultradrive.cpp)
  as implementation references. Verify parameter writes, readback and restoration on the bench before
  use at the event. The field evidence does not establish support for arbitrary gain, crossover and
  preset operations. The original scripts, SysEx files and write journals were absent from the REW ZIP.
  The [shared Codex transcript](https://chatgpt.com/s/cx_6b0dc78d3c3881918465284124ecdde0) records
  script diffs and the session's results.

### Data and provenance

The local project dataset lives at `files/measurements/2026-11-27-tecnare-rew/`, under the project's
Git-ignored `files/` directory. It contains the original ZIP, setup photo, and the complete extracted
package. The 53 REW files comprise 50 numbered measurements and three earlier baseline files.
The package also contains `00_LESEN.txt`, frequency and phase exports, impulse response exports, and
the original analyses. The local `metadata.json` records source links, archive and photo hashes, and
the locations of the final centre measurement and three-position delay analysis.

## Auto EQ and gain rider on the device

Taken on 2026-09-29 after the speaker tests, with Tecnare L on Out1 and Out2 at -20 dB and every other speaker
output muted.

### Auto EQ

Mic 1 stood about 1 m in front of Tecnare L. The fit ran from 200 Hz to 16 kHz against the flat target with
the default limits.

```bash
ddev exec bin/console sdwa5-dsp:autoeq out1,out2 -n --low=200 --high=16000
```

| | Deviation RMS | Deviation peak |
|---|---|---|
| Without the bands | 2.7 dB | 8.6 dB |
| Predicted with the bands | 1.8 dB | 6.5 dB |
| Measured with the bands | 1.8 dB | 5.5 dB |

- The seven bands were written to both outputs through `/api/write`, recorded with `sdwa5-dsp:measure --trim=0`
  and analysed with `sdwa5-dsp:autoeq --wav`. Measured and predicted deviation agree within 1.4 dB per third
  octave and 1.0 dB RMS. Above 1.25 kHz every band reads about 1 dB below the prediction, which is the level
  alignment of the fit rather than a band error. The largest difference lies at 400 and 500 Hz, where five bands
  overlap.
- The largest deviation is the hollow at 2.5 kHz between the two ways, 8.5 dB deep. The boost limit of 3 dB
  leaves most of it, and the crossover rather than the EQ has to close it.
- The fitter spent three of its seven bands at 388 to 397 Hz on boosts that lift the flank of its own 9 dB cut
  at 477 Hz, so the dips at 5 and 8 kHz stayed uncorrected (fixed in 1.3.3, which exchanges and drops such
  bands).
- The Auto EQ page gave the same result through its own API, 2.7 against 1.78 dB RMS, and showed the session,
  the plot and the band table correctly.
- `--revert` put the backup back, and the bands of both outputs read flat afterwards.

### Gain rider

A UMC1820 line output fed In5 with pink noise in level steps. The rider ran with its defaults except for a gain
window up to +6 dB.

```bash
ddev exec bin/console sdwa5-dsp:ride in5 --max=6 --allow-boost
```

| Time | Step | Rider gain | Average | Status |
|---|---|---|---|---|
| 0 to 60 s | start level | -6.2 dB | -17.3 dB | steady after 18 s |
| 60 to 120 s | 10 dB quieter | +2.2 dB | -18.7 dB | steady after 17 s |
| 120 to 180 s | 16 dB louder | -12.2 dB | -17.3 dB | steady after 30 s |
| 180 to 210 s | silence | -12.2 dB | | silent |
| 210 to 260 s | 10 dB quieter | +2.0 dB | -18.9 dB | steady after 29 s |

- The rider holds the target within its deadband of 1 dB and stops at its edge, 0.7 dB off the target.
- The gain never changed faster than 0.5 dB per second, so the step of 14.4 dB took 29 s.
- The gain stayed frozen through the silence.
- The UMC1820 passes its own inputs to its MAIN outputs. Fed from MAIN OUT, the mics went to In5 as well, which
  raised the floor to -63 dB and closed a feedback loop over the Tecnare once the MAIN knob was turned up. The
  line outputs carry only the playback.
- In the rig the rider belongs on the console inputs IN3 and IN4, before the bus compressor on Out1 and Out2.
  It works on the gain and the meter of the input it rides, so the loop back into IN1 and IN2 does not reach
  it. On IN1 and IN2 it would undo the bus compression. With IN3 and IN4 linked, one rider rides both as a
  stereo pair (since 0.40.0, [automation.md](automation.md#gain-rider)).

## Transfer function

`sdwa5-dsp:measure --reference` ([automation.md](automation.md#transfer-function)) analysed recordings from
the bench and from the speaker tests again on 2026-09-29, with no new measurements. The bench recording has Out6
as the reference on IN6. The speaker recordings have Out7 as the reference on IN5. The mics stood about 1 m in
front of each cabinet, somewhat farther for the later runs, and 1 m of air accounts for about 2.9 ms.

```bash
ddev exec bin/sdwa5-dsp measure -c 5,6 --reference=6 --wav=var/measure/b1-out7-vs-out6.wav
ddev exec bin/sdwa5-dsp measure -c 1,2,5 --reference=5 --wav=var/measure/s4-s2-tecL-hf.wav
```

| Recording | Mic 1 delay | Mic 2 delay | Polarity | Coherent range |
|---|---|---|---|---|
| Out7 against Out6 on the bench | 0.00 samples | | normal | 20 Hz to 20 kHz |
| Tecnare L woofer, Out1 | 4.33 ms | 4.33 ms | unclear | 100 Hz to 4 kHz |
| Tecnare L horn, Out2 | 3.92 ms | 3.92 ms | inverted | 1 to 16 kHz |
| Flexy, Out3 | 12.22 ms | 12.29 ms | inverted | 31.5 Hz to 2.5 kHz |
| SKRAM, Out4 | 7.73 ms | 6.72 ms | inverted and unclear | 20 Hz to 2.5 kHz |
| Achenbach 18, Out6 | 3.28 ms | 3.31 ms | normal | 31.5 Hz to 4 kHz |

- The bench loopback reads 0 samples and 0° in every band, with γ² 1.00 from 20 Hz to 20 kHz. Its magnitude is
  +0.2 to +0.3 dB, the preamp difference that B1 found as well. That is the flat case of T1.
- The two mics agree within 0.07 ms on every cabinet except the SKRAM, where they differ by 1.0 ms. A sub's
  impulse response has a broad peak, so its delay is weaker than that of a top.
- The horn arrives 0.41 ms before the woofer. Both ways carry an LK-24 filter at 2520 Hz, and the filter's group
  delay is part of each reading.
- The horn reads inverted and the woofer unclear. The high-pass at 2520 Hz alone turns the horn's phase by 180°
  at its corner, so the peak phase does not tell whether the horn is wired inverted. The phase of both ways in
  the crossover region decides that (T4).
- The subs played full range, so their delays include the group delay of the cabinet, which is long for a
  horn-loaded sub. The Flexy arrives 9 ms after the Achenbach 18. The system tuning aligns
  subs by their phase at the crossover rather than by the peak.
- The table is not an alignment yet. Every delay includes any delay set on the output, and the rig's crossover
  in the DCX2496 was not in the chain.

## Home rig devices

Published specs, gathered 2026-12-10. No manufacturer sheet was found for either model, so each value names its
source; frequency response, S/N, input impedance, gain and sensitivity were not published in the sources found.

Rotel RA-820AX, stereo integrated amplifier ([Radiomuseum](https://radiomuseum.org/r/rotel_stereo_integrated_amplifier_ra_820ax.html)):

| Attribute | Value |
|---|---|
| Output, 8 Ω, 20 Hz–20 kHz | ca. 30 W RMS per channel, THD < 0.08 % |
| Output, 4 Ω, 1 kHz | ca. 50 W RMS per channel, THD < 1 % |
| Music power, 4 Ω | 55 W |
| Total rating | 100 W, 110 W max |
| Year | 1986, unconfirmed by the source |

Bose 301 Series II, Direct/Reflecting speaker ([Hi-Fi Database](https://www.hifidatabase.com/Bose_301%20Series%20II_2501.php)):

| Attribute | Value |
|---|---|
| Design | 2-way bass reflex |
| Nominal impedance | 8 Ω |
| Power handling | 75 W RMS |
| Crossover | 1.5 kHz and 2.5 kHz |
| Recommended amplifier | 10–120 W per channel; the Series V manual states 10–150 W |

Headset mic, most likely a JBL Quantum 200 (owner's identification, 2026-12-10;
[JBL](https://global.jbl.com/QUANTUM200.html)):

| Attribute | Value |
|---|---|
| Mic pattern | directional, cardioid per one retailer |
| Mic frequency response | 100 Hz–10 kHz |
| Mic sensitivity | −40 dBV at 1 kHz/Pa |
| Drivers | 50 mm dynamic, 20 Hz–20 kHz, 32 Ω, 100 dB at 1 kHz/1 mW, 30 mW max |
| Cable | 1.2 m headset cable plus 1.5 m PC splitter |

The owner's guides may hold the missing values: [Bose 301 Series II](https://manualsnet.com/bose/301-series-ii-loudspeaker-system).

### Mics compared

Four mics are at hand: the Behringer ECM8000 on the UMC1820, the headset mic, a phone (Redmi Note 11) through
`scrcpy --audio-source=mic`, and the notebook's built-in mic. The notebook's webcam has no mic (`arecord -l`
lists only the ALC256, 2026-12-10). A Bluetooth headset was left out, since HFP carries at most 8 kHz.

Markers: 🟢 no limit for the purpose, 🟡 a real limit, 🔴 not possible or poor, ⚪ not measured yet. In the
spec table **bold** is measured here, plain is a spec sheet, *italic* is an estimate.

What each mic can do:

| Capability | ECM8000 (UMC1820) | Headset (PCH; UMC) | Phone (USB; Wi-Fi) | Notebook mic |
|---|---|---|---|---|
| Wizard steps usable (check, eq, level, align, phase, system) | 🟢 all | 🟡 all, above 100 Hz | 🟡 USB: check, eq, level, system; Wi-Fi: eq, level | 🔴 none at night levels |
| Transfer function (magnitude, phase, coherence; RTA on every mic) | 🟢 full with a loopback reference | 🟢 same clock as the playback | 🟡 USB: within one run; 🔴 Wi-Fi: jitter | 🟡 low SNR |
| Delay between shots and speakers (align) | 🟢 absolute with the loopback | 🟢 the start offset cancels | 🔴 latency varies per start | 🟡 if the SNR allows |
| Impulse response, RT60 | 🟢 | 🟡 band-limited | 🟡 USB within one run; 🔴 Wi-Fi | 🔴 |
| Subwoofers and room modes (below 100 Hz) | 🟢 | 🔴 | 🔴 | ⚪ |
| Absolute dB SPL | 🟡 needs a calibrator or a known sensitivity | 🔴 ±6 dB from the datasheet sensitivity | 🟡 ±3 dB through a sound level app | 🔴 |
| Repeatability, 3 takes within 1 dB | ⚪ | 🟢 **yes, at A2** | ⚪ | 🔴 noise-limited |
| Two mics at once | 🟢 8 inputs | 🔴 on PCH: one input selector with the notebook mic; 🟢 on UMC | 🟡 own stream, needs multi-mic code | 🔴 shares the selector |
| Other rooms | 🔴 | 🔴 | 🟡 USB: no; 🟢 Wi-Fi: yes | 🔴 |
| At the event | 🟢 | 🟡 spare | 🟡 extra spot | 🔴 |

Specs:

| Spec | ECM8000 (UMC1820) | Headset (PCH; UMC) | Phone (USB; Wi-Fi) | Notebook mic |
|---|---|---|---|---|
| Type and power | 🟢 electret, phantom 15 to 48 V | 🟡 electret; PCH gives plug-in power, 🔴 the UMC does not | 🟡 *MEMS, 2 mics, one usable channel* | 🟡 *MEMS or electret* |
| Pattern | 🟢 omni | 🟡 directional, cardioid per one retailer | 🟡 *omni with body shading* | ⚪ |
| Frequency response (kHz) | 🟢 0.015–20 (sheet 2000), 0.02–20 (later sheet), deviation below 2 dB | 🟡 0.1–10 | 🟡 *ca. 0.1–8* | ⚪ |
| Sensitivity (as given) | 🟡 −60 dB (sheet 2000, likely re 1 V/µbar, i.e. −40 dBV/Pa), 70 dB (later sheet, reference not given) | 🟡 −40 dBV/Pa | 🟡 *ca. −38 dBFS/Pa* | ⚪ |
| Impedance (Ω) | 600 (sheet 2000), 200 (later sheet) | ⚪ | — | — |
| Self-noise (dB(A)) | 🟡 *ca. 25–30* | ⚪ | 🟡 *ca. 30–35* | 🔴 **the fans dominate** |
| Max SPL (dB SPL) | 🟢 *ca. 120 or more* | 🟡 *ca. 110* | 🟡 *ca. 120, AGC earlier* | ⚪ |
| Calibration | 🟡 no cal file, units spread *1 to 2 dB* | 🔴 none | 🔴 none | 🔴 none |
| Inputs (count) | 🟢 8 on the UMC1820 | 🔴 PCH: 1, selector; 🟢 UMC: 8 | 🟡 1 stream | 🔴 1, selector |
| Preamp gain as set here (dB) | 🟢 *ca. 0–56 available* | 🟡 **PCH: Front Mic Boost 30, Capture 0** | 🟡 *fixed or AGC* | 🟡 **Internal Mic Boost 0, Capture +30** |
| Sample rate and depth (kHz, bit) | 🟢 up to 96, 24 | 🟢 **PCH: 48, 16 used** | 🟢 *48, 16 (scrcpy raw)* | 🟢 **48, 16 used** |
| Latency (ms) | 🟢 *a few, constant* | 🟢 **PCH: constant within a take, the aplay offset 117–123 varies per take** | 🟡 *USB: tens, stable*; 🔴 *Wi-Fi: tens to hundreds, jitter* | 🟢 as the headset on PCH |
| Clock drift against the playback (ppm) | 🟢 0 with UMC playback | 🟢 0 on PCH | 🔴 *own clock, ca. 10–50* | 🟢 0 |
| Reach (m) | 🟡 XLR, *10 or more* | 🟡 1.2 plus 1.5 splitter | 🟡 USB *1–2*; 🟢 Wi-Fi: the apartment | 🔴 fixed |

Measured at night with the Bose at −20 dBFS RMS (takes `dev-bose-a2-*` of 2026-12-10, headset mic 10 cm in
front of the left Bose): headset SNR at 1 kHz 10 to 16 dB, mic RMS −48.2 dBFS; notebook mic at the notebook 0
to 6 dB.

ECM8000 sources: [Behringer sheet 2000](https://static.rapidonline.com/pdf/35-4212.pdf),
[later sheet](https://manualmachine.com/behringer/ecm8000/1943058-specification-sheet),
[Thomann](https://www.thomann.de/be/behringer_ecm_8000.htm). No source found for the number of mics of the
Redmi Note 11.

## Home rig geometry

The home rig of the tuning plan (two Bose 301 Series II on a table, the mic about 100 cm in front) is
measured by tape. Every reading lives in [`tests/fixtures/home-bose/geometry.json`](../tests/fixtures/home-bose/geometry.json)
with one standard deviation and its basis: `stated` by the owner, `assumed` from the tape, or `planned` and not
yet measured. A missing reading has the value `null`. The file also lists the assumptions behind the derived
values, such as boxes flush with the table edges.

```bash
bin/console sdwa5-dsp:rig-geometry                              # measured, derived with uncertainty, checks
bin/console sdwa5-dsp:rig-geometry --json                       # the same for scripts
bin/console sdwa5-dsp:rig-geometry --page=docs/home-rig.html    # the Values table of home-rig.html
```

`App\Tuning\RigGeometry` derives woofer spacing and height, mic distances and angle, the reflection delays of
floor, ceiling and the four walls, and the first room modes. Uncertainty propagates to first order with
independent readings. Checks compare two ways to the same length, such as table gap plus table depth against the
box front, and fail beyond twice their combined uncertainty; the command then exits 1. The check caught a table
depth read 30 cm off on 2026-12-08. Any reading that changes, such as a moved box or the mic readings after
setup, is updated in the file first, and the derived values are taken from the command, not computed by hand.

[Home rig](home-rig.html) draws the rig to scale as a top view and a side view, with the couch, the carpet,
the mic zone and the readings still missing. It is drawn by hand from the fixture, so it is updated together with
the fixture, and the command's values take precedence when the two disagree. The mic zone comes from a sweep of
the first reflection over mic positions on the centre line. Between 70 and 110 cm in front of the box fronts and
80 to 130 cm above the floor, the first reflection arrives 2.5 to 2.8 ms after the direct sound, because the bare
wall behind the speakers sets the limit at every position. The planned point, 100 cm in front at woofer height,
gives 2.76 ms. Further back, over the couch, the floor reflection arrives earlier unless the mic is raised to
about 110 cm. Sideways the zone reaches as far as the direct sound of Out1 and Out2 differs by at most 1 dB,
from distance alone at woofer height, so it widens from 16 cm at the front to 29 cm at the back. Session B
compares every case with the gate at the same position, so the mic does not need the centre line, only to
stay still; within the zone, closer to the boxes gives the weak headset mic more level.

## Hall rig

[Hall rig](hall-rig.html) draws the hall measurement at Egitlweg 6 from 2026-12-16: every box alone on one
taped floor spot with three mics lying on the floor, the stack on a spot of its own with the mics on stands,
the setup order, the outputs of the MARK cabling and the readings still to take. It shows the targets; the
readings go into the session log beside the takes.

[Krampustek rig](krampustek-rig.html) gives the mic spots for Krampustek at Gasthof Gut Staudham relative to the stack,
since the venue room is not recorded: take 0 and P1 to P3 as at the hall stack, the rules for a room that is
too short or blocked on one side, and the readings to tape on site.

[Krampustek sessions](krampustek-sessions.html) holds the Krampustek session of 2026-12-19 at Gasthof Gut Staudham: the band levels
of the takes against the hall's `stack-final` by spot, the applied filters and the measured phase of every speaker
group, the settings the session ended with against the hall preset and why, and what was suggested but not
applied. `tools/event/krampustek_page.py` writes it from the takes, the band levels come from
`tools/event/band_levels.py` ([tools/event/README.md](../tools/event/README.md)).

[Overview](overview.html) follows the event wizard in the order of the
[event runbook](event-runbook.md#event-wizard): per step what it does, when it is skipped, and the one chart of
its result in the hall, each linked to its full section. Its charts are the stack filters of the show base and
four panels of Hall sessions: the groups alone and the stack, the two sum-loss charts of Delays, and the stack
before and after the wizard.

[Hall sessions](hall-sessions.html) folds every section into a closed line with its number, title and one-line
description; Open all opens them, and a link to a section or a chart in it opens that section.
[Groups alone and the stack](hall-sessions.html#stack-parts) draws, per mic of 2026-12-18, SKRAM, Flexy and the
tops each alone and the stack together, and the stack before and after the wizard, each the mean of a measured
set. For the original third-octave transfers, dots use the calibration file each take names.
`measure --cal` corrects the mic-level bands. The WAV lines use the M2/M3 match corrections from the hall analysis.

[Resolution check](hall-sessions.html#resolution-check) compares measured WAV transfer power with the stored
mic-level bands. `tools/hall/hires.py` uses 65,536-sample Welch segments and writes 241 points per set and mic
at 1/24 octave. The plots use variable fractional-octave smoothing: 1/24 octave up to 100 Hz, 1/6 at 1 kHz
and 1/3 at 10 kHz and above, with widths interpolated in log frequency. The dots show the original third-octave
transfer bands. The table fits an offset and reports residuals over bands covered by every repeat's stored
coherent range and with WAV coherence γ² ≥ 0.5. The Box against box F2 curves use this WAV transfer, which does
not require a lag estimate from the original measurement. Regenerate the fixture and both pages with the
README commands.

[Parameter checks](hall-sessions.html#param-checks) draws five parameters of the show base, each measured at its
show value and one or two variants, with the computed sweep thin and grey behind: the tops cut, the Flexy
high-pass, the sub/top split, SKRAM and Flexy overlapping against separated, and the SKRAM vents. Per parameter
it has one chart per mic, a table of the figures and the owner's decision of 2026-12-18. The show value takes the
first categorical colour, the variants the next ones; the lines get the variable smoothing of the Resolution check.
`tools/hall/param_checks.py` writes `param-checks-<date>.json` beside the takes, and its docstring defines every
figure.

[Hall sessions](hall-sessions.html#delays) shows under Delays what was set on 2026-12-18 and why: the 8x8 delays
and polarities before and after, the sub arrivals per mic before and after (40–160 Hz impulse responses of SKRAM and
Flexy), the sub pair's sum loss over the SKRAM delay with the candidates I, N and H, their measured levels, the
envelopes of subs and tops at the crossover before and after the 8.0 ms tops delay, the sub/top sum loss over the
tops delay (20 ms gate, 30 ms gate, full response) and the stack levels before and after. Each chart says which
curves are measured sets and which are computed from them. `tools/hall/delays.py` computes it from the takes into
`tests/fixtures/hall-2026-12-16/delays-2026-12-18.json`; after new takes run it and the `session-report` line of the
README (`tools/hall/README.md` lists the scripts behind each number).

[Stack filters](stack.html), the Stack tab, shows the electrical magnitude with gains and the phase with pure
delay removed for each speaker way on shared charts, committed for the show base `2026-12-18-hall-tuned`. The settings table lists the delays. The delays and the Flexy polarity align
the boxes acoustically, so an electrical sum would show notches the room does not hear. On the board, save the
venue states with `bin/console sdwa5-dsp:dump venue.bin` and
`bin/console sdwa5-dsp:dcx state --save=venue.dcx.json`.
Copy the two files to the report checkout and run `bin/console sdwa5-dsp:stack-report venue.bin venue.dcx.json`.
A `<dump>.review.json` beside the dump adds the table Parameter certainty: per parameter its value, who or what set
it, the measurement it rests on, and its certainty as high, medium or low (`files/presets/README.md`).

## Take context

Every `tune take` stores `<take>.context.json` beside the take: a snapshot before and after it (CPU package
temperature from `coretemp`, 1-minute load), the ALSA mixer as `alsactl store` writes it, and what the flags give
(`--amp="rotel=-10dB tv=25"`, `--position=<geometry key>`, `--note="two people in the room"`). The background level
is the take's silent lead (`noise`). Fans and temperatures over the take come from the notebook's `thermal-log`
journal, which the ddev container cannot read, so export it and merge it into every take of a directory, `measure`
takes included:

```bash
journalctl -u thermal-log -o short-iso --no-pager > var/thermal-log.txt
ddev exec bin/sdwa5-dsp tune context --dir=var/tuning --thermal=var/thermal-log.txt
```

A take's span ends at its JSON time stamp and lasts as long as its recording, or 60 s for a fixture without it;
the samples 10 s around it count. All takes from the first home take of 2026-12-08 on, fixtures included, carry
it. [Home sessions](home-sessions.html#context) list each take's fans, peak temperature, load and settings and
mark a take whose fans ran more than 10 % off the median of that day's takes or that throttled. Takes of the tuning wizard
get only the thermal part, through `tune context`.

## Home laptop rig 2026-12-08

Home session A of the tuning plan proved the laptop rig on the simulated device (bridge on Demo) driving the two
Bose 301 Series II through the Rotel. The measurement mic needs 48 V phantom power, so the headset mic stood in
on the Front Mic jack (Boost 30 dB, Capture 0 dB). It hears ca. 1 to 8 kHz with 12 to 17 dB over the room
noise and nothing usable below 200 Hz, so every check covers 1 to 8 kHz, and the planted filters sit at index 210
(2520 Hz) instead of 1000 Hz. The mic stood 127 cm from the Out1 woofer and 142 cm from Out2, 105 cm high.
Every take played periodic pink noise from `Excitation::pinkPeriod` (65536-sample period, 1.37 s, seed 1) at
−20 dBFS RMS, `a1-level26` at −26 dBFS, and three periods were analysed per shot.

For the align tests the session turns the two boxes into one 2-way. Out1, the left box, gets a low-pass and Out2,
the right box, a high-pass, both LK-24 at frequency index 210 (2520 Hz). Only around the crossover do both boxes
play, so only there do their delay and polarity decide whether the sum stays flat. The crossover lies inside the
1 to 8 kHz the headset mic hears.

The [Fake 2-way chart](home-sessions.html#two-way) on Home sessions shows both filters and their flat sum, and
each filter and the sum as measured: the mean c1-xo take minus the mean a2-full take, with a ±1 SD band. The
measured sum compares the c1-xo shot with both outputs to the complex mean of the a2-full solo shots; at 2520 Hz
it reads +0.1 dB against 0.0 in theory. A zoom chart shows the evaluated range 1 to 8 kHz.

```bash
ddev exec bin/sdwa5-dsp tune set outputs.0.peq.0.type=0 outputs.0.peq.0.freq=210 outputs.0.peq.0.q=10 \
    outputs.0.peq.0.gain=60 outputs.0.peq.0.bypass=false
ddev exec bin/sdwa5-dsp tune take out1 --rig=laptop --playback=plughw:CARD=PCH,DEV=0 \
    --device=plughw:CARD=PCH,DEV=0 --mic-channel=1 --save=a3-cut
ddev exec vendor/bin/phpunit tests/Tuning/HomeBoseTest.php
tools/take-fixture.sh tests/fixtures/home-bose var/tuning/a3-cut.json
```

The derived JSON of all 17 takes is in `tests/fixtures/home-bose/`, and `HomeBoseTest` checks it.
[Home sessions](home-sessions.html) shows repeatability, the planted cut, arrivals, the fake 2-way filter
responses, align solutions, verification by case, microphone coherence and the SNR per octave of every take
that stores its lead noise (laptop rig from 1.30.0). Align uses the solution computed
from all FFT bins when the take was recorded or re-analysed. Groups of three or more takes get a 95 % prediction
band. Verification compares the measured sum after applying the correction with the prediction from the full
bins of both solo shots. Its verdict uses third-octave bands in the evaluated range. Each case draws them as
dots against the acceptance band, the prediction ± 1 dB after the band level offset, with a zoom chart.

The repeatability and cut charts smooth magnitude to 1/12 octave from the 1/48-octave points and fade the range
outside the evaluation. The zoom charts show the evaluated range. Each chart has a result, a reading guide and
a folded method, and a toolbar that downloads it as SVG or PNG, or copies it as PNG, in the light or dark
theme. A `geometry-<prefix>.json` beside the takes provides the tape-measure prediction for that
position, such as `geometry-p2.json` for `p2-*`. Arrivals subtracts that prediction from the measurements.

Regenerate both pages after changing the fixtures or Markdown:

```bash
ddev exec bin/console sdwa5-dsp:session-report tests/fixtures/home-bose tests/fixtures/home-bose-b tests/fixtures/home-laptop-speakers tests/fixtures/home-bose-c tests/fixtures/home-matrix tests/fixtures/home-crossover --out=docs/home-sessions.html
ddev exec bin/console sdwa5-dsp:render-docs
```

The onsets of a2-full-1 to 5 and c1-xo-1 to 2 were added to the fixtures afterwards, from the recordings
re-analysed with 1.6.0, whose delays matched the fixtures exactly. c1-xo-3 and c3-xo-d12 were re-analysed with
1.17.3; c1-xo-1, re-analysed alongside as a control, matched its fixture within 0.01 samples. A take is
re-analysed from its recording into a new JSON, which then becomes the fixture:

```bash
ddev exec php tools/reanalyse-take.php var/reanalysed files/measurements/2026-12-08-home-bose/c1-xo-3.json
tools/take-fixture.sh tests/fixtures/home-bose var/reanalysed/c1-xo-3.json
```

| Check | Target | Measured |
|---|---|---|
| A1a drift, delay of shot 5 − shot 1 | ±0.05 samples | 0.02 samples |
| A1b linearity, \|H\| at −26 against −20 dBFS | ±0.3 dB | 0.15 dB |
| A1c noise floor, muted Out1 below a full take | ≥ 12 dB | 20.3 to 25.3 dB |
| A2 repeatability over five takes | ≤ 0.5 dB, ≤ 0.5 samples | 0.20 dB, 0.17 samples |
| A3 −6 dB peak at 2520 Hz, Q 0.71, against `Chain::output()` | ≤ 1.0 dB | 0.22 dB |

- Four cases missed at the first try and passed when repeated: a room click, a level step of 1.3 dB and a
  drift of 0.09 samples. The first takes are kept in the local fixture library.
- The broadband RMS of a headset take is room noise, because a muted take reads −48.9 dBFS against −50 dBFS
  with noise. A1b therefore compares |H| only.
- γ² stays below 0.89 with the headset mic, so A3 compares third-octave bands instead of points with γ² ≥ 0.9.
- The headset has one capsule on both capture channels. Take a2-full-2 reads −50.9 dBFS on each, correlation
  0.999, and γ² between them is 0.996 to 0.999 from 1 to 4 kHz.
- The impulse response of each Bose box shows up to six arrivals within 2 to 5 dB over 10 ms (direct and
  reflecting drivers, the room). The tool's delay takes the strongest one, which for Out1 is a reflection
  7 ms after the direct sound: Out2 − Out1 reads −323 samples, while the onsets show Out1 13 samples early and
  the geometry 21 ± 2 samples. Since 1.6.0 each transfer also gives the onset, and `align` searches around the
  difference of the onsets, which reads +19 samples on takes a2-full-1 to 3.
- Shots of an output behind a 2520 Hz low-pass (c1-xo-3, c3-xo-d12) lost their arrival up to 1.17.2, because
  the first pass of `TransferFunction` counted the noise above the band fully. Since 1.17.3 it weights with SCOT
  and finds onsets 5191 and 5107, next to the other shots of their takes; both fixtures hold the re-analysis.
  The crossover cases repeat with the measurement mic.

### Session B (2026-12-09)

Session B tested `tune align` on the fake 2-way, with planted polarity and delay errors at one mic spot and a
second spot for the geometry (A4 to A7 of the plan). The takes, the notes and `metadata.json` of both runs are in
`files/measurements/2026-12-09-home-bose-b/`, the gate takes of run 2 as fixtures in `tests/fixtures/home-bose-b/`
(`p1-align-*` at R1, `p2-align-*` at R2, each with its `geometry-<prefix>.json`). [Home rig](home-rig.html)
draws the spots.

Run 1 (align 1.19.1, P1 88/90/85 cm to Out1/Out2/height) split the gate into two clusters, +8.6 inverted and 0
normal, and refused the second spot twice. The cause was measured in the takes: the crossing ignored coherence and
picked noise at 19.6 kHz, and the search window around the onset hint excluded no delay. 1.19.2 to 1.19.4 fixed
both, and the onset hint turned out ca. 25 samples above the answer, more than one period at 2.5 kHz, so the
window now spans two periods. Re-solved, run 1's gate takes agree within 0.3 samples.

Run 2 (align 1.19.4, mode Q) at R1 (92/86/85) and R2 (88/92/84), night level:

| Gate | S, mean | Invert | h | Delays | fx |
|---|---|---|---|---|---|
| R1, first | +0.48 | split | 10.49 | 0.44, −7.22 inverted, 0.53, 0.28, 0.68 | 2468 Hz |
| R1 | +0.57 | normal | 0.56 | 0.39, 0.43, 0.72, 0.50, 0.81 | 2484 Hz |
| R2 | −2.14 | normal | 0.52 | −2.05, −2.00, −2.33, −2.32, −2.00 | 2521 Hz |

| Case | Plant | S | Invert | Loss before → after | Verify max | Mark |
|---|---|---|---|---|---|---|
| A4 | Out2 inverted | +1.01 | yes | 6.51 → 1.57 dB | 1.35 dB | pass, 0.44 from s0 |
| A5 | Out2 delay 12 | −11.30 | no | 4.97 → 1.78 dB | 1.33 dB | pass, 0.13 from s0 − 12 |
| A4+A5 | both | −20.05 | no | 3.01 → 1.91 dB | 0.79 dB | fail by 0.03, the half-period equivalent |
| A6 | settings changed after align | — | — | — | — | pass, apply refused with a history conflict |
| A7 | R1 → R2 | 2.71 change | same | — | — | fail against the tape: 14 predicted, U 5.7 |

- A normal and an inverted minimum half a period apart sum within 0.05 dB of each other, so one gate run in ten
  and A4+A5 picked the other one. Both sum well; the gate catches the flip.
- A7: align moved by 2.7 samples, which fits the owner's 3 cm move, while the taped difference to the woofer
  centres changed by 10 cm. The tape limits the absolute prediction, not align.
- The silent 0.5 s lead of each take gives the background noise of the same take: 7 to 14 dB per octave at the
  crossing, 5 to 7 dB less at the night level. A bumped boom muted the headset twice, which `check` showed as dead.
- The plotted gate delays match the full-bin solutions above. On the 1 dB verification criterion, A4 passed
  (0.91 dB at 4 kHz), A5 failed (1.34 dB at 1.6 kHz), and A4+A5 passed (0.85 dB at 2 kHz). The Mark column
  judges whether each case met its own test objective.

### Notebook speakers (2026-12-10)

The notebook's built-in speakers played alone (Speaker 0 dB, Headphone muted, Master 0 dB, PipeWire profile off),
first one take per mic, then three repeats per mic, with the Rotel and Bose silent. The left Bose box now stands right next to the right one, touching
it, and the headset mic is 83 cm high and 66 cm from either woofer. At Master −18 dB the speakers stood only 1.5 to
5 dB over the noise, so every kept take runs at Master 0 dB. The first takes are in
`files/measurements/2026-12-10-home-laptop-speakers/`, the repeats `notebook-headset-1` to `3` and
`notebook-internal-1` to `3` in `files/measurements/2026-12-10-home-notebook-band/` and as fixtures in
`tests/fixtures/home-laptop-speakers/`; [home sessions](home-sessions.html) plots their mean and ±1 SD band per mic.
The three repeats of a mic agree within 0.7 dB in every shot at 1 to 4 kHz and lie within 1 dB of the first takes.

| Take | Mic | Out1 coherent | Out2 coherent | Both | Out1 RMS |
|---|---|---|---|---|---|
| `front-2-master0` | headset, Front Mic jack, Boost 30 dB, 83 cm high, 66 cm from either Bose woofer | 1 to 12.5 kHz | 630 Hz to 5 kHz | 800 Hz to 16 kHz | −43.9 dBFS |

- Below 1 kHz neither mic hears the small drivers; the |H| there is the room floor.
- The headset take peaks at 1.25 to 1.6 kHz (−16 to −21 dB) and falls ca. 7 dB to 2 to 5 kHz, then from 6.3 kHz.
- Out2 reads 5.8 dB quieter RMS than Out1 at this spot and its polarity reads "unclear". The delays pick 33.1 ms
  for Out1 and 24.1 ms for Out2, while the onsets lie 49 samples (1 ms) apart, so the strongest peak of Out1 is
  likely a reflection, as with the Bose boxes in session A.
- The first headset take recorded −72 dBFS with the boom muted; with the boom on and the plug seated it worked.

### Bose pair side by side (2026-12-10)

Out1 moved beside Out2, touching it, with Out2 still in the right front corner; Out1's front is assumed flush
with Out2's. The headset mic stood 66 cm from Out1 and 67 cm from Out2, 83 cm high. `geometry-d1.json` in
`tests/fixtures/home-bose-c/` holds the layout, with the woofer spacing of 29.3 cm from the box width as
`woofer.spacing`, and predicts Out1 1.4 ± 2 samples earlier than Out2. The takes are in
`files/measurements/2026-12-10-home-bose-moved/`, `d1-full-1` to `3` as fixtures.

| Take | Out1 \|H\| 1–4 kHz | Out2 \|H\| 1–4 kHz | Out1 mean γ² | Out2 mean γ² | Onset Out2 − Out1 |
|---|---|---|---|---|---|
| d1-full-1 | −33.6 dB | −35.9 dB | 0.74 | 0.68 | 1 sample |
| d1-full-2 | −32.8 dB | −35.5 dB | 0.64 | 0.58 | 1 sample |
| d1-full-3 | −33.0 dB | −35.3 dB | 0.60 | 0.52 | 1 sample |

- Notebook Master ran at 0 dB. The first two takes at Master −18 dB stayed incoherent and are kept as
  `d1-quiet-*` in the archive only.
- The three takes agree within 0.8 dB in 1 to 4 kHz, and their mean γ² there beats session B's (0.57 and
  0.45). The shot summaries "coherent from/to" read as narrow as 315 to 630 Hz on single shots, because they
  report the widest unbroken stretch above the threshold; the band means above are the better reading.
- A noise burst of −41 to −44 dBFS lies in the Out2 shot of d1-full-2 and raises its broadband RMS above
  Out1's. The start offset of capture against playback differs by ca. 4000 samples between takes; within a take
  all shots share it.
- Out1's polarity reads "unclear" in every take, Out2's "normal".

### Speaker comparison

Compares speakers of one model and ranks them by how true each is to the model. Record one take per mic (and
optionally per reference signal), one shot per speaker, named `cmp-<mic>-<n>` or `cmp-<mic>-<signal>-<n>`:

```bash
ddev exec bin/console sdwa5-dsp:tune take out1 out2 --save=cmp-headset-1
```

`App\Tuning\ComparisonRun` plans such a series (mic, then signal, then repeat; numbers continue after existing
takes); an unattended `tune compare` on top of the tune runner is open in `TODO.md`. On the home notebook the
headset jack is the capture source Front Mic (`amixer -c PCH cget name='Capture Source'`); set the mic gains with
`tools/home-rig/mixer.sh <speakers> <mic>`.

The session report's "Speaker comparison" section lists each take's speaker levels at 1 to 4 kHz against the
take mean. With two speakers in two conditions it ranks them by the RMS deviation from the reference, 1 to 8 kHz
(`App\Tuning\SpeakerComparison`). The reference is the speaker average per condition, which cancels the mic's
own response. A `speaker-spec.txt` in the take directory ("frequency dB" lines, such as a datasheet curve)
replaces it, shifted per condition to the speakers' mean level; it keeps the mic's own shape, so it is only true
with a flat or calibrated mic.

### Speaker and mic matrix (2026-12-10)

Same layout as the Bose pair side by side, Master 0 dB, `--mic-channel=1`, archive
`files/measurements/2026-12-10-home-matrix-noise/` (notebook rows: `2026-12-10-home-notebook-band/`). Values are
means over 1–4 kHz and over the takes; "all" plays Bose and notebook speakers on the same channel at once. |H|
compares within one mic only, because the mic gains differ. Spread is the widest range over the takes of one
shot; SNR is the Out1+Out2 shot at 1 kHz.

| Mic | Speakers | Takes | Out1 dB | Out2 dB | Both dB | γ² | Spread dB | SNR 1 kHz dB |
|---|---|---|---|---|---|---|---|---|
| Headset | Bose | `bose-headset-1..3` | −33.0 | −35.7 | −30.3 | 0.74 | 0.9 | 8.1 |
| Headset | Notebook | `notebook-headset-1..3` | −25.9 | −31.0 | −24.1 | 0.69 | 0.7 | 18.2 |
| Headset | All | `all-headset-1..3` | −25.4 | −28.3 | −23.1 | 0.80 | 0.8 | 21.0 |
| Built-in | Bose | `bose-internal-1..3` | −15.9 | −17.0 | −14.6 | 0.26 | 1.4 | 37.2 |
| Built-in | Notebook | `notebook-internal-1..3` | 5.7 | 0.6 | 7.4 | 0.85 | 0.4 | 22.9 (2 takes) |
| Built-in | All | `all-internal-1..3` | 5.4 | 0.7 | 7.8 | 0.90 | 0.9 | 22.3 |

- At the headset, all speakers read 7.7 dB above the Bose alone (smoothed, as the report plots it), so the
  notebook speakers dominate the together takes.
- The built-in mic hears the Bose with 37 dB SNR but γ² 0.26: the incoherence is not background noise but the
  room, so the built-in mic is no reference for the Bose. Its takes spread 1.4 dB, also in a second set of three.
- The Bose at the headset has the lowest SNR, 8 dB at 1 kHz.
- One mic per take and shared playback channels keep single speakers inseparable in the together takes.

The twelve takes are fixtures in `tests/fixtures/home-matrix/`; [home sessions](home-sessions.html) plots the
matrix with a ±1 SD band and a zoom per mic.

### Crossover and alignment (2026-12-10)

Bose pair at the headset mic, mixer as Bose × headset, archive `files/measurements/2026-12-10-home-matrix-noise/`,
3 takes per set, fixtures in `tests/fixtures/home-crossover/`. The boxes stand 1 m apart, so this tests the filters
and the tuning steps, not a two-way speaker. Session groups `low:out1`, `high:out2`. Values in `tune set` are raw
state indices: freq 200 is 2 kHz (`Scale::hzToIndex`), slope 10 is LK −24 (`Labels::SLOPES`), delay is samples at
48 kHz.

| Set | Change | Sum 1–4 kHz dB | Step result |
|---|---|---|---|
| `xo` | lpf on Out1, hpf on Out2, LK −24 at 2 kHz | −35.7 | Out1 −18 dB at 4–8 kHz, Out2 −16 dB at 0.5–1 kHz against no filter; `check --expect` fails (SNR 1.7 dB, Out1 "dead") |
| `xo-flip` | Out2 inverted | −37.8 | `phase`: Allpass2 2.3 kHz Q 0.75 on low, sum loss 11.0 → 0.5 dB predicted |
| `xo-fixed-flip` | phase proposal applied | −35.3 | `verify phase` pass, worst band 0.93 dB |
| `xo-delay` | Out2 48 samples (1.0 ms) late | −35.7 | `align --runs=3`: Out2 −58.6 samples and inverted, sum loss 3.1 → 1.5 dB predicted; repeatability gate missed (± 31 samples, gate ± 3) |
| `xo-fixed-delay` | align proposal applied | −35.6 | `verify align` pass, worst band 0.83 dB |

- Report (smoothed) against `xo`: flip −1.8 dB, fixed +0.2 dB; delay −0.2 dB, fixed 0.0 dB. A 1 ms delay averages
  out over 1–4 kHz, so only the plot shows its comb.
- `tune revert` undid the applied steps but not the values written with `tune set`; the filters were set back by
  hand and the state compared equal to the session backup. Since 1.43.0 revert restores them too.
- A crossover over 4 channels with 3 bands needs more than the ALC256's one stereo pair (TODO).

[Home sessions](home-sessions.html) plots crossover, polarity and delay with a ±1 SD band and a zoom.

### Room level for the neighbours (2026-12-11)

The room level was measured with two phones before more sound was played at night. Both ran the same app, KTW Sound
Meter (dB-A, AVG over each reading). The Redmi Note 11 was on USB as the reference at A2, and the Poco F7 was on
Wi-Fi adb, paired by QR code with `adb-phone pair`. The headset mic recorded each reading at the same time. Each AVG
covers ca. 3 s of silence and 10 s of pink, so the pink alone is ca. 1 dB higher. Fan speed and package temperature
come from `thermal-log` for each run. Neighbours live behind the wall behind the couch, above and below the wooden
floor.

| Reading | Pink | Redmi AVG | Poco AVG | Headset RMS dBFS | Fans RPM |
|---|---|---|---|---|---|
| A2, Redmi left, Poco right, background | — | 45.2 | 40.7 | — | — |
| same, 3 runs | −20.5 dBFS | 56.3 / 56.5 / 57.2 | 52.6 / 52.8 / 53.8 | −30.1 / −29.0 / −28.6 | 4792 to 5404 |
| A2 swapped, background | — | 41.4 | 33.3 | — | — |
| same, 3 runs | −20.5 dBFS | 59.2 / 58.2 / 57.8 | 49.4 / 49.8 / 49.9 | −30.8 / −31.3 / −31.1 | 4770 to 4792 |
| Poco on the floor, background | — | 41.0 | 31.2 | — | ca. 4800 |
| same, 3 runs | −30.5 dBFS | 50.0 / 50.0 / 49.9 | 38.3 / 38.4 / 38.5 | −33.6 / −34.4 / −33.7 | 4781 to 4835 |

- The Redmi reads ca. 6 dB higher than the Poco, from the mean of both orders (3.6 and 8.7 dB). The spot right of
  the headset gets ca. 2.5 dB more than the spot left of it, 10 cm from the box. Neither phone is calibrated
  (±3–5 dB), so the absolute level is open and ca. 3 dB below the Redmi is the working midpoint.
- On the Redmi's scale the floor at the couch got ca. 44 dB(A) at −30.5 dBFS pink. The earlier −20.5 dBFS level thus
  gave ca. 54 dB(A) there, above the cap of ca. 50 dB(A) estimated for the neighbour below (25 dB(A) at night
  through an old wooden joist ceiling of ca. 35 dB effective insulation, with 10 dB margin). Night takes use
  −30.5 dBFS from now on.
- A first floor run was void. The CPU reached 89 °C and the fans ramped up from ca. 4800 to 6614 and 7024 RPM. That
  raised the headset by up to 10 dB above 500 Hz and both phones with it. Even at a steady ca. 4800 RPM the fans
  carry much of the headset's 8–20 kHz band (64 dB at −30.5 dBFS pink against 69.5 dB at −20.5 dBFS, where pink
  alone would give 74 dB).
- The raw data (screenshots, recordings, `context-thermal.txt`) is in
  `files/measurements/2026-12-11-home-all-devices/room-level/` of the main checkout, which git does not track.

#### Rotel turned down 10 dB (2026-12-11)

Instead of playing 10 dB less digitally, the owner turned the Rotel down by 10 dB, guided by a live meter
(`level-meter.py` in the room-level folder). It loops the −20.5 dBFS pink and reads the headset every 0.5 s in
100–200 Hz, the only band with enough SNR (14.5 dB at the old setting; above 500 Hz the headset hears only fan
noise). It subtracts the noise power measured with the Rotel at zero, and its target is the A2 swap runs at the old
setting minus 10 dB. A first attempt ended 15.8 dB low, because another session's PHPStan run had the fans at ca.
7000 RPM and raised the noise while the owner turned the knob. Before every run a gate (`fan-gate.sh`) now waits
for both fans below 5200 RPM and the package below 80 °C.

| Check, −20.5 dBFS pink | Headset 100–200 Hz | Redmi at A2, AVG | Poco on the floor, AVG | Fans RPM |
|---|---|---|---|---|
| Target, old setting −10 dB | 30.1 | — | — | — |
| New setting, 3 runs | 30.4 / 31.1 / 30.8 | 50.1 / 50.0 / 49.7 | 38.8 / 38.3 / 38.5 | 4770–4900 / 4980–5183 |
| Old setting at −30.5 dBFS pink | — | 50.0 / 50.0 / 49.9 | 38.3 / 38.4 / 38.5 | ca. 4800 / 5000 |

The new setting is 9.3 dB below the old one by the headset, and both phones match the old setting's −10 dB digital
runs within 0.5 dB. Takes use the plan's digital levels again.

#### Notebook fan noise at the headset (2026-12-11)

With clevo-fan-guard stopped, both fans were held at fixed duties (`AcpiFan.set_raw` of
`bestcodename/clevo-fan-control`) while the headset at A2 recorded without any test signal. Octave levels are dB
re full scale of the FFT band sum, the same scale for every row.

| Duty | RPM fan 1 / 2 | 125 Hz | 500 Hz | 1 kHz | 2 kHz | 4 kHz | 8 kHz | 16 kHz |
|---|---|---|---|---|---|---|---|---|
| 100 % | 7211 / 7619 | 24.0 | 30.6 | 35.0 | 38.0 | 40.0 | 46.3 | 41.3 |
| 80 % | 5973 / 6305 | 22.0 | 26.8 | 31.9 | 34.3 | 35.9 | 39.5 | 34.5 |
| guard curve, 67 % | 5146 / 5364 | 20.9 | 23.8 | 28.0 | 29.9 | 30.1 | 31.7 | 28.0 |
| 60 % | 4718 / 4912 | 18.3 | 24.0 | 27.3 | 29.0 | 28.7 | 27.8 | 23.1 |
| 40 % | 3277 / 3433 | 19.4 | 20.1 | 21.0 | 18.9 | 15.7 | 16.5 | 18.6 |

- The fans set the headset's noise floor from ca. 500 Hz up. From the guard's usual ca. 60 to 67 % down to 40 %
  the floor drops by 7 to 15 dB at 1 to 8 kHz; at 100 % it rises by 7 to 15 dB, with tonal peaks at 10.9 to
  11.5 kHz.
- This explains why the headset heard only noise above 500 Hz in the room level runs, and why takes at night have
  low SNR above 1 kHz. A quiet mode at 40 % during takes (TODO in clevo-fan-control) is the cheapest SNR gain.
- The 40 % step lasted 11 s, and the CPU reached 92 to 97 °C in short spikes during the 60 and 100 % steps.
- Raw data: `fan-sweep.wav`, `fan-sweep.times`, `fan-sweep-thermal.txt` in the room-level folder above.

### Flagged takes (2026-12-11)

Archive `files/measurements/2026-12-11-home-all-devices/`. Flagged takes stay in the archive and are left out of
comparisons; the causes are logged in its `context-device-takes.txt`.

| Takes | Flag | Cause |
|---|---|---|
| `dev-bose-headset-rotel10-{1,2,3}` and all mic takes 04:55–08:12 | invalid | Mic arm muted the measurement mic, flat −72 dBFS (codec floor), best octave SNR 0.4–2.0 dB |
| `dev-bose-headset-rotel10-fan40-1` (05:19) | doubtful | Inside the muted window, yet best octave SNR 20 dB; not explained |
| `rotel-check-day/day-pink40-a3-{1,2,3}.INVALID-signal-ended` | invalid | `pink-40.wav` ended after 2 s, mostly silence |
| `gate-bose-headset-a3-m20-fan40-{1,2,3}.INVALID-no-bridge` | invalid | Worktree without `var/bridge.sock`, nothing played |
| all `gate-*` | disturbed | Bluetooth speaker of another person in the flat, in the room behind the door, and typing during the run; valid only as a test of the low-SNR gate |
