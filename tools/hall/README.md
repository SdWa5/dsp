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

The Python scripts run with `python3 -I tools/hall/<script>.py …` and need NumPy and SciPy (not
`ceiling_reflection.py`).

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
under a new name. Nothing is deleted or overwritten; an existing take name stops the run before anything plays.

Left out on purpose: the clipboard helpers `clip-*.sh` (workstation tooling, not this repository) and the one-off
generators whose output is committed and edited by hand since (the Flexy renames, the Wiring drawings).
