# Hall scripts

Scripts for the hall takes of 2026-12-16/18 (VIM3 board `khadas@10.42.0.69` with the 8x8, the DCX2496 and the
UMC1820; M1–M3 on IN1–IN3, the reference loopback of OUT7 on IN6). Takes live in the git-ignored
`files/measurements/2026-12-16-egitlweg-6-hall/` of the main checkout and of the board. Each script's header or
docstring holds its full usage, options and environment.

| Script | Does |
|---|---|
| `countdown.sh start\|end` | On the notebook: 30 s of chimes to leave the hall before a take; two chimes after it; `take-ways.sh` counts down on the board itself now |
| `take-ways.sh <name> <output> [--probe-only\|--single] [--repeats=3] [--reason=TEXT] [--channels=1,2,3,6] [--low=out1] [--high=out2] [-- <measure options>]` | On the board: the horn-way probe at −30, the way sets `<name>-hf`, `<name>-lf` and `<name>` at −20 with guarded DCX mute writes, or one set (`--single`); `all` as output plays every output as set; every set is `--repeats` takes `<set>-r1 … -rN`, checked for agreement |
| `test-take-ways.sh` | On the notebook: tests of the repeat names, option guards and set agreement of `take-ways.sh` on synthetic takes |
| `sync-takes.sh <pattern>` | On the notebook: copies the board's missing takes matching a `grep -E` pattern, then compares sha256 on both sides |
| `analyse_take.py <take.wav>` | Level over time, crackle, correlation and coherence per input |
| `band_snr.py <take.wav> <silence.wav>` | Third-octave band SNR per mic against a silence take |
| `compare_takes.py <take-a.wav> <take-b.wav>` | Two takes of one output and spot: band response per mic, level and arrival |
| `raw_vs_show.py <show.wav> <raw.wav> <silence.wav>` | Raw take (low-pass off) against the show take, and the raw take's SNR |
| `box_phase.py <box-a.wav> <box-b.wav>` | Phase of one box against another: delay difference and polarity per mic |
| `sum_check.py <take dir> <whole set> <part set>...` | Whether the group takes add up to the whole-stack take: complex sum per third-octave band and mic, 1.4 s windows, PASS within 1 dB |
| `ceiling_reflection.py` | Ceiling reflection at F1 for the hall rig page, flat against the hall's pitched ceiling |
| `alignment.py` | Not a script: the shared maths of the delay scripts below (set transfers, third octaves, calibration, LR24 and PEQ models, gate, sum loss) |
| `pair_align.py <take dir> <set A> <set B> <set A+B> [from] [to]` | Two sub groups alone and together: per band levels and phase, sum loss as set, best extra delay of A per polarity |
| `pair_candidates.py <take dir>` | Sub pair candidates N, I, H computed from `skram-both-wiz` and `flexy-both-wiz`, per band |
| `pair_verify.py <take dir>` | The measured candidate sets `subs-cand-{i,n,h}` against their prediction from the parts |
| `group_response.py <take dir> <set> <from> <to> [ref from] [ref to]` | Calibrated third-octave response of one set per mic, relative to a reference range |
| `sub_top.py <take dir>` | Tops cut against its model, sub/top levels, best tops delay and polarity at the crossover (full response) |
| `sub_top_gated.py <take dir> [<subs set> <tops set>]` | The same alignment on gated responses (15, 20, 30 ms): the direct sound only. Named sets end with the check of the tops delay they were recorded with: keep or change it, and what a stack take must show then ([Delay check](../../docs/event-runbook.md#delay-check)) |
| `test-sub-top-gated.py` | Self-check of that check on synthetic takes of an LR24 crossover: late tops, tops in time, every repeat alone, the predicted change, a neighbouring cycle that loses less |
| `sub_top_bands.py <take dir> <delay ms>` | Third-octave levels of subs + tops at tops delay 0 and the given delay, full and 15 ms gate |
| `sub_top_robust.py <take dir> <delay ms>...` | Sub/top sum loss at chosen tops delays per mic, gated and full |
| `stack_verify.py <take dir>` | The measured `stack-wiz-aligned` against subs + tops delayed 8.0 ms from the parts |
| `delays.py <take dir> [out.json]` | The JSON of the Delays section of the hall page, default `tests/fixtures/hall-2026-12-16/delays-2026-12-18.json` |
| `param_checks.py <take dir> <check> --json=<out.json>` | The JSON of the Parameter checks of the hall page; its docstring defines every figure |
| `test-param-checks.py` | Synthetic self-check of the parameter check maths |
| `hires.py <take dir> <fixture dir>` | 1/24-octave transfers and a third-octave comparison of the WAVs of the hall or of Krampustek with stored mic levels |
| `test-hires.py` | Synthetic WAV self-check for the hi-res generator, including repeat averaging and comparison findings |
| `plot_sets.py <out.png> --title … --row '<row>\|<M1>\|<M2>\|<M3>' '<label>=<set>[~<set>][@dashed][@gate<ms>]' …` | PNG of sets against each other, one panel per mic and row, calibrated and with the Resolution check's variable smoothing; `a~b` draws set a minus set b, `@gate<ms>` only the direct sound up to <ms> after the peak |
| `test-plot-sets.py` | Synthetic WAV self-check of the set plot: smoothing, colours per label, gain read-back, differences, gate, PNG |
| `arrivals.py <take dir> [--json <out>] [--md <out>]` | Arrival of every set per mic (full, 3–12 kHz, 30–150 Hz) against the box and mic positions: fits c, one latency per day and the stand spots, flags residuals above 0.1 ms and linked sets, names the best-fitting box spot |
| `test-arrivals.py` | Synthetic self-check of the arrival cross-check: arrivals within one sample, dump delays, link and DCX-mute classification (single and way-run state names), fit of latency, c and a moved mic |

The Python scripts run with `python3 -I tools/hall/<script>.py …` and need NumPy and SciPy (not
`ceiling_reflection.py`). The delay scripts read the sets of 2026-12-18 by name (`skram-both-wiz`, `flexy-both-wiz`,
`subs-both-wiz`, `subs-cand-{i,n,h}`, `tops-again`, `tops-eq-wiz`, `stack-wiz-aligned`) and import `alignment.py` from
their own folder; `pair_align.py` and `sub_top_gated.py` take the names of other sets.

Regenerate the resolution comparison and run its self-check:

```bash
python3 -I tools/hall/hires.py \
    files/measurements/2026-12-16-egitlweg-6-hall \
    tests/fixtures/hall-2026-12-16
python3 -I tools/hall/test-hires.py
```

Draw sets against each other, here Tecnare 3 with and without the printed horns, then their difference in the
room and in the direct sound against the spread of two takes (`files/measurements/` is not in git, so the
figures stay beside the takes):

```bash
python3 -I tools/hall/plot_sets.py files/measurements/2026-12-16-egitlweg-6-hall/tecnare-3-horns.png \
    --title 'Tecnare 3 with and without the printed horns' --split 2510 --low 150 \
    --row '18.12. each top alone, Top R muted|M1 · P1 5 m|M2 · P3 10 m|M3 · P2 5 m 30°' \
        'Tecnare 3 with horns=tec-3-horns-solo' 'Tecnare 3 without horns=tec-3-nohorn-solo@dashed' \
    --row '17.12. each box alone on S|M1 · F1 2 m|M2 · F2 4 m|M3 · F3 4 m 30°' \
        'Tecnare 3 without horns=tec-3-nohorn@dashed' 'Tecnare 1=tec-1' 'Tecnare 2=tec-2'
python3 -I tools/hall/plot_sets.py files/measurements/2026-12-16-egitlweg-6-hall/tecnare-3-horn-difference.png \
    --title 'Tecnare 3: horns on minus off' --split 6500 --low 1000 \
    --row 'Horns minus none|M1 · P1 5 m|M2 · P3 10 m|M3 · P2 5 m 30°' \
        'room=tec-3-horns-solo~tec-3-nohorn-solo' 'direct 3 ms=tec-3-horns-solo~tec-3-nohorn-solo@gate3' \
        'take spread=tec-3-nohorn-solo-r1~tec-3-nohorn-solo-r2@gate3@dashed'
python3 -I tools/hall/test-plot-sets.py
```

Cross-check the arrivals of every set against the drawn spots (model, constants and exclusions in the script's
docstring; the output stays beside the takes):

```bash
python3 -I tools/hall/arrivals.py files/measurements/2026-12-16-egitlweg-6-hall \
    --md files/measurements/2026-12-16-egitlweg-6-hall/arrivals-2026-12-18.md \
    --json files/measurements/2026-12-16-egitlweg-6-hall/arrivals-2026-12-18.json
python3 -I tools/hall/test-arrivals.py
```

The generator writes `hires-<day>.json` in the fixture directory, named by the day of the last take, for the hall and
for Krampustek. It computes the complex mean transfer against IN6 across each set's repeats, averages power into 241
bands with FFT-bin overlap weights, and subtracts the M2/M3 match corrections. Welch uses 65,536-sample segments
across the full range. Coherence is the minimum over contributing bins and repeats.

The comparison integrates transfer power over each nominal third octave from 31.5 Hz through 16 kHz.
It averages the original mic levels in dB across repeats. Only bands inside every repeat's stored coherent range
with measured minimum coherence of at least 0.5 enter the offset fit and residual calculation. The fixture records
the maximum residual and its band, the RMS residual, and whether the maximum exceeds 1.5 dB. A mic with no
eligible bands has no residual or offset. The fixture also records skipped takes and their reasons.

[Hall measurements](../../docs/hall-sessions.html) draws what these scripts write, through the `session-report` line of the
[README](../../README.md); run it after new takes or a new JSON:

- Groups alone and the stack: the lines come from the WAV transfers with the M2/M3 match corrections, the dots are the
  original third-octave transfers with the calibration file each take names. `measure --cal` corrects the mic-level
  bands.
- Delays, from `delays.py`: impulse responses of SKRAM and Flexy from 40 to 160 Hz, the sum loss over the SKRAM delay
  with the candidates I, N and H, the envelopes of subs and tops at the crossover, and the sub/top sum loss over the
  tops delay for a 20 ms gate, a 30 ms gate and the full response.
- Parameter checks, from `param_checks.py`: the tops cut, the Flexy high-pass, the sub/top split, SKRAM and Flexy
  overlapping against separated, and the SKRAM vents, each at its show value and one or two variants. The show value
  takes the first categorical colour, the variants the next ones, the computed sweep is thin and grey.
- Resolution check, from `hires.py`: the lines use variable smoothing, 1/24 octave up to 100 Hz, 1/6 at 1 kHz and 1/3
  from 10 kHz, with widths interpolated in log frequency. Box against box uses the same WAV transfer, which needs no
  lag estimate from the original measurement.

A box, then the stack, with the mic calibration files once `sdwa5-dsp:mic-match` has written them on the board (log
in `/tmp/<name>.log` on the board):

```bash
board() {
    ssh -i ~/.ssh/id_ed25519_vim3 khadas@10.42.0.69 'bash -s' -- "$@" < tools/hall/take-ways.sh
}
cal='-- --cal=2:files/calibration/match-in2.txt --cal=3:files/calibration/match-in3.txt'

board tec-4 out5 --probe-only $cal
board tec-4 out5 $cal
board stack-raw all --single $cal
tools/hall/sync-takes.sh '^(tec-4|stack-raw)'
```

`take-ways.sh` counts down once before its first take with the editor's countdown settings (`sdwa5-dsp:countdown
start`, the countdown card of the Tuning or Auto EQ page, or `console countdown set lead=30 end=on` on the board), and
every open editor page shows the run until its end chimes (`docs/automation.md`, "Countdown before takes"). The
overlay's Cancel stops the countdown or the running take, which the script ends as a STOP.

Every set is three takes in a row under the same settings (`--repeats`, default 3; `--repeats=1` only with
`--reason`, which the log keeps, quoted twice through ssh as `--reason="'text'"`). The probe stays one take. After
each set the script prints per input the largest dB spread of the transfer over the bands where every take has
coherence γ² ≥ 0.9, then `set accepted` (≤ 1.0 dB) or `set NOT accepted: repeat`, and at the end the sets to repeat
under a new name. A take whose lag peak on an input lies more than 6 dB (`LAG_OUTLIER_DB`) below the best take's
is left out for that input and named, as long as two takes remain: the board's lag search misses now and then on
sub takes, and that take's coherence then collapses. Nothing is deleted or overwritten; an existing take name
stops the run before anything plays. A take that played a box output beyond the ones asked for, an 8x8 link
partner, gets a line `NOTE: <take> also played <outputs> (linked)` in the agreement block.

Left out on purpose: the clipboard helpers `clip-*.sh` (workstation tooling, not this repository) and the one-off
generators whose output is committed and edited by hand since (the Flexy renames, the Wiring drawings).
