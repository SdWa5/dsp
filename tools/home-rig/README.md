# Home rig scripts

Shell helpers for laptop-rig takes on the home rig (ALC256 `PCH`, Bose pair through the Rotel, JBL headset mic on
Front Mic, notebook speakers and internal mic). Takes go into the git-ignored archive below `files/measurements/`.

| Script | Does |
|---|---|
| `mixer.sh <bose\|notebook\|all> <internal\|headset>` | Sets the PCH mixer for one speaker × mic cell and reads it back |
| `take.sh <name> <playback> <level> <shot>...` | One `tune take` into `$ARCHIVE`; stops with exit 3 when `$CODE_DIR/var/bridge.sock` is missing |
| `run-devices.sh` | `tune run` over every cell × seed (fan pacing, room listens, retakes on room noise), then the thermal context and fan alarms |
| `quiet-takes.sh` | Root wrapper: stops `clevo-fan-guard`, runs the fan controller in `$FAN_CTL`, runs `$RUNNER` as the owner of the checkout, restores the guard |
| `spl-shot.sh <file.png>` | Screenshot of the dB app on the Redmi (`REDMI_SERIAL`) |
| `level-meter.py` | Loops a signal and shows the band level against a target from reference recordings, for setting the amp |
| `chime.wav`, `chime-half.wav` | Countdown before a run: six chimes in 30 s, faster towards the start (gaps 15, 8, 4, 2, 1 s), the 1st, 4th and last at full volume and the others at half (-6 dB); two full chimes after the run |

Run, by day (7–22), room quiet:

```bash
SUDO_ASKPASS=/usr/bin/ksshaskpass sudo -A sh -c 'FAN_CTL=<fan-ctl> PREFIX=dev LEVEL=-15 ARCHIVE=files/measurements/<day>-home tools/home-rig/quiet-takes.sh'
```

`run-devices.sh` takes `PREFIX`, `LEVEL`, `POSITION`, `CELLS` (`bose:headset,…`), `SEEDS` (`1,2,3`), `FLOOR`
(`headset:<quiet take> internal:<quiet take>`), `ARCHIVE` and `CODE_DIR` from the environment. The code runs in the main checkout (`CODE_DIR=/var/www/html`); a worktree sets `CODE_DIR` to its
container path and needs `ln -s /var/www/html/var/bridge.sock var/bridge.sock`.
