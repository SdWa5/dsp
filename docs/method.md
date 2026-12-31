# Our scientific method

How loud the tops play is a matter of taste, and at Krampustek we turned them down by ear. Whether they arrive together
with the subs is not, and we measure it. This page says how a question becomes a setting, which limits a result has to
pass, how we test the method itself, and what we cannot show yet.

- [From a question to a setting](#from-a-question-to-a-setting): seven steps in their order.
- [Rules for every take](#rules-for-every-take): what makes two takes comparable.
- [Limits a result has to pass](#limits-a-result-has-to-pass): the numbers that decide.
- [How we test the method](#how-we-test-the-method): planted faults, predictions and computed signals.
- [An example: the tops at Krampustek](#an-example-the-tops-at-krampustek): a rule we broke, and what the recordings
  still told us.
- [What we cannot show yet](#what-we-cannot-show-yet): where the method ends today.

## From a question to a setting

1. **Question.** It names something that can be measured. "Do the tops arrive together with the subs?" can be answered,
   "does it sound good?" cannot.
2. **Limit.** Before the first take we write down which change is worth making and what counts as a pass. A limit chosen
   afterwards always fits.
3. **Prediction.** From the boxes measured alone, the tuning wizard and our scripts compute what a change will do before
   anybody makes it.
4. **Takes.** At least three under the same settings, by the [rules](#rules-for-every-take) below. A take is one recording
   of a test signal.
5. **Decision.** The numbers are held against the limit. "It stays as it is" is a result too, but only after the check. A
   stored value is right for the boxes and places it was measured with, and for no others.
6. **Confirmation.** After the change the same takes are made again and compared with the prediction. A change that misses
   goes back, or the log says why it stays.
7. **Log.** Numbers, decision and doubts are written down with the time, also when nothing changed.

## Rules for every take

| Rule | Why |
|---|---|
| Three takes of 20 seconds per setting, drawn as mean ± standard deviation | One take does not show how much the next one would differ. Takes of 10 seconds often differed by more than 1 dB at 40 to 50 Hz. |
| The test signal is recorded along with the mics | Compared with it, a mic shows time and phase, and how much of what it hears is the test signal at all (coherence). |
| The mics stand side by side once and are matched before they go to their places | Otherwise two mics that differ look like two places that differ. Two of ours were up to 2.5 dB apart. |
| Three mics at three places | What helps at one place can hurt at another. |
| Every group of boxes alone, then all together | The parts show what the sum should be, and which part is wrong when it is not. |
| One change between two takes | After two changes nobody can say which one did it. |
| Mic places, levels, temperatures, fans and room noise are kept with the take | On 2026-12-11 the fans of the laptop added up to 10 dB above 500 Hz. Their log showed it, and the run did not count. |
| No recording is deleted or overwritten | A bad one is flagged with the reason, and an old one can still answer a new question. |
| What the takes can answer is answered right after them, before anything is tuned | Later the mics are packed, as the [example](#an-example-the-tops-at-krampustek) shows. |

## Limits a result has to pass

| Question | Limit | Details |
|---|---|---|
| Do the takes of a set agree? | Within 1 dB in every third octave from 40 Hz to 16 kHz, at every mic. Bands more than 12 dB below the loudest one do not count. A set that fails is taken again under a new name. | [Take sets](automation.md#take-sets) |
| Did a step of the tuning wizard do what it predicted? | Within 1 dB of the prediction in every third octave of its range | [System tuning](automation.md#system-tuning-sdwa5-dsptune) |
| Do the tops need another delay? | At least 0.2 dB less loss where subs and tops overlap, confirmed by a new take | [Delay check](event-runbook.md#delay-check) |
| Does SKRAM need another delay? | At least 0.2 dB less loss at all three mics | [Delay check](event-runbook.md#delay-check) |
| Does the room need an EQ band? | Only a cut, only from 40 Hz up, and only where the venue differs from the hall by at least 2 dB in the same direction at all three mics | [Event wizard](event-runbook.md#event-wizard) |

A difference that is smaller than the scatter proves nothing. At Krampustek two sets of the same state differed by up to
2.0 dB in one band, so a change of 1 dB there would say nothing about the setting.

## How we test the method

- **Planted faults.** The method has to find a fault that we built in ourselves. At home we inverted one output, and in
  another run we delayed one by 12 samples (0.25 ms). The alignment found each of them within 0.5 samples. With both at
  once it chose a solution half a period away that adds up as well, and missed its limit by 0.03 samples
  ([Session B](measurements.md#session-b-2026-12-09)).
- **Repeats.** Five takes in a row differed by at most 0.20 dB and 0.17 samples. The limits were 0.5 dB and 0.5 samples
  ([Session A](measurements.md#home-laptop-rig-2026-12-08)).
- **Prediction against measurement.** From the two ways of a top measured alone we computed both playing together. The
  measurement differed from it by at most 0.09 dB at the right top and 1.09 dB at the left one
  ([predictor and field data](measurements.md#the-tuning-predictor-against-the-field-data)).
- **Computed signals.** The scripts for arrivals, levels and the tops' delay also run on computed signals whose answer
  is known ([tools/hall](../tools/hall/README.md), [tools/event](../tools/event/README.md)). The one for SKRAM's delay
  does not yet.
- **A control.** A check that asks for a change in one place has to keep a setting that is known to be right in another.
- **Pages that rebuild.** The software draws the pages of the [hall](hall-sessions.html) and [home](home-sessions.html)
  sessions from stored results that lie beside it in the repository, and a test fails when a page no longer fits them.

## An example: the tops at Krampustek

At Krampustek on 2026-12-19 the tops played with the delay from our measurement hall, 8.00 ms. In the hall both tops had
stood side by side in the middle with two Flexy. At Krampustek there were twelve Flexy, and the tops stood at the outer
edges.

- **What went wrong.** The runbook skipped the check for a stack "as in the hall" and did not say which stack that was.
  The takes with the answer existed before the tuning. We analysed them after it, too late for another take.
- **What the recordings still told us.** A week later we computed the answer from the same recordings. The tops should have
  played 1.30 to 1.45 ms earlier, and in both blocks of takes the three repeats alone agree within 0.15 ms.
- **The control.** The same computation keeps the delay of the hall for the takes from the hall.
- **What stays open.** The recordings cannot tell this delay from the one a cycle earlier, which adds up as well. A new
  take with the same stack has to decide, and until then the new delay is a proposal.
- **What we changed.** The [Runbook](event-runbook.md#delay-check) checks the delays at every event before anything is
  tuned, and it names the stack a stored delay belongs to.

Every repeat and the graph are under [Krampustek measurements](krampustek-sessions.html#tops).

## Relative level and sensitivity

The hall measurements compare microphones against the electrical reference from Out7 at IN6. Matching M2 and M3
to M1 puts all three on the same relative scale. The reference leaves the processor before the power amplifier.
The home tests check repeatability, delay and changes in EQ. Their microphone levels also use a relative scale.
The [September meter check](measurements.md#c3-spl-offset) relates an A-weighted maximum to one input gain setting.
It cannot calibrate a frequency response from another session.

Sensitivity needs two references for the same take. The first is sound pressure from a calibrated microphone
and input chain. The second is the RMS voltage across the loudspeaker terminals under load. Record the axis,
distance, frequency band, gate, boundary conditions and filters with each result. A reading at 2.83 V and 1 m
corresponds to 1 W into an 8 Ω resistor or 2 W into 4 Ω. A real driver's impedance varies with frequency.
A catalogue rating for one driver and the response of the complete cabinet answer different questions.

## What we cannot show yet

- **What people hear.** No blind test with music has checked our rules for the EQ. One is planned for the next session.
- **Errors that all takes share.** Three takes show how well a take repeats, not whether it is right. A mic in the wrong
  place is wrong three times, so we compare the arrival of the sound with the distance on the tape measure.
- **Absolute values.** The mics are matched to the first one, which has no calibration file. Its own error is in every
  curve, though not in the difference between two takes.
- **Slow changes.** The takes run in a fixed order, so an amplifier that warms up can look like the effect of a setting.
- **Physics.** There is no simulation of our boxes yet that a measurement could confirm or contradict.
- **Professional tools.** What they do and ours do not is in the table
  [Professional baseline](automation.md#professional-baseline).

The open points are items of our [TODO list](https://github.com/SdWa5/dsp/blob/main/TODO.md).
