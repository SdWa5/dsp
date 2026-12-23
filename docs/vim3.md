# Khadas VIM3 appliance

The VIM3 runs the bridge and the browser editor next to the rack. The 8x8 hangs on its USB port, and every
laptop or phone on the crew network opens the editor in a browser, over HTTPS and after the crew login. The files in
[deploy/vim3/](../deploy/vim3/) are the configuration the board runs.

| | |
|---|---|
| Board | Khadas VIM3, 2 GB RAM, 16 GB eMMC |
| System | Armbian 26.8 trixie (Debian 13), aarch64, systemd-networkd through netplan |
| Hostname | `sdwa5-dsp`, also `sdwa5-dsp.local` through Avahi |
| Editor | `https://10.42.0.1/` and `https://192.168.68.11/` on the crew wifi `SdWa5`, `https://sdwa5-dsp.local/` on a normal LAN, login `crew` from the Vaultwarden item "SdWa5 DSP editor" |
| SSH | user `khadas`, key only |
| App | `/srv/sdwa5-dsp`, owned by the system user `sdwa5-dsp` (groups `plugdev`, `audio`, `dialout`) |

## Services

| Unit | Job |
|---|---|
| `sdwa5-dsp-bridge.service` | `bin/console sdwa5-dsp:bridge --target=usb --resync-interval=60` as `sdwa5-dsp`, socket `var/bridge.sock`, restarts 3 s after every exit, also while the 8x8 is unplugged |
| `php8.4-fpm.service` | pool `sdwa5-dsp` on `/run/php/sdwa5-dsp.sock`, 16 workers. Every open editor tab holds one worker for its event stream |
| `caddy.service` | HTTPS on port 443, port 80 only redirects, serves `public/`, passes PHP to the pool, leaves `/api/events` uncompressed |
| `nftables.service` | host firewall from `/etc/nftables.conf`, see [Firewall](#firewall) |

All three start at boot without a login. After a reboot the editor answers within about 25 seconds.

## Installation

The packages come from Debian, no third-party repository is needed.

```bash
sudo apt-get install --no-install-recommends caddy php8.4-cli php8.4-fpm php8.4-mbstring php8.4-xml \
    php8.4-intl php8.4-opcache php8.4-zip php8.4-curl composer unzip git libfftw3-double3
```

Copy the app without the development files. On the laptop:

```bash
git archive --format=tar -o sdwa5-dsp.tar main -- . ':!captures' ':!legacy' ':!tools' ':!tests'
scp sdwa5-dsp.tar khadas@sdwa5-dsp.local:/tmp/
```

On the board. The user `sdwa5-dsp` needs the groups `plugdev` (USB), `audio` (auto EQ recordings) and `dialout` (the DCX2496's
USB-to-RS-232 adapter):

```bash
sudo useradd --system --home-dir /var/lib/sdwa5-dsp --create-home --shell /usr/sbin/nologin sdwa5-dsp
sudo usermod -aG plugdev,audio,dialout sdwa5-dsp
sudo install -d -o sdwa5-dsp -g sdwa5-dsp -m 755 /srv/sdwa5-dsp
sudo -u sdwa5-dsp tar -x -C /srv/sdwa5-dsp -f /tmp/sdwa5-dsp.tar
cd /srv/sdwa5-dsp
sudo -u sdwa5-dsp cp deploy/vim3/env.local.dist .env.local   # then set APP_SECRET and SDWA5_DSP_PASSWORD_HASH
sudo -u sdwa5-dsp env HOME=/var/lib/sdwa5-dsp composer install --no-dev --classmap-authoritative --no-interaction
sudo -u sdwa5-dsp env HOME=/var/lib/sdwa5-dsp composer dump-env prod
sudo -u sdwa5-dsp php bin/console asset-map:compile
```

The password hash comes from `sudo -u sdwa5-dsp php bin/console security:hash-password` with the password of the
Vaultwarden item "SdWa5 DSP editor". Without a hash the editor starts but no password matches.

`composer install` runs `importmap:install`, which fetches the browser libraries from the internet.

USB access and the services:

```bash
sudo rm -f /etc/udev/rules.d/99-trackdsp.rules    # older name of the same rule
sudo install -m 644 udev/70-sdwa5-dsp.rules /etc/udev/rules.d/
sudo udevadm control --reload-rules && sudo udevadm trigger
sudo -u sdwa5-dsp php bin/sdwa5-dsp info -t usb

sudo install -m 644 deploy/vim3/sdwa5-dsp-bridge.service /etc/systemd/system/
sudo install -m 644 deploy/vim3/php-fpm-sdwa5-dsp.conf /etc/php/8.4/fpm/pool.d/sdwa5-dsp.conf
sudo install -m 644 deploy/vim3/php-cli-sdwa5-dsp.ini /etc/php/8.4/cli/conf.d/90-sdwa5-dsp.ini   # JIT, see Compute
sudo install -d /etc/systemd/system/php8.4-fpm.service.d
sudo rm -f /etc/systemd/system/php8.4-fpm.service.d/sdwa5-dsp-audio.conf   # older drop-in, ALSA only
sudo install -m 644 deploy/vim3/php8.4-fpm-sdwa5-dsp-devices.conf /etc/systemd/system/php8.4-fpm.service.d/sdwa5-dsp-devices.conf
sudo cp -a /etc/caddy/Caddyfile /etc/caddy/Caddyfile.dist
sudo install -m 644 deploy/vim3/Caddyfile /etc/caddy/Caddyfile
sudo install -m 755 deploy/vim3/16-sdwa5-dsp /etc/update-motd.d/
sudo install -m 755 deploy/vim3/sdwa5-wan-dhcp /usr/local/sbin/
sudo install -m 644 deploy/vim3/sdwa5-wan-dhcp.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now sdwa5-dsp-bridge sdwa5-wan-dhcp
sudo systemctl restart php8.4-fpm caddy
```

Debian's `php8.4-fpm.service` runs with `PrivateDevices=true`: its private `/dev` holds neither the UMC1820 nor
the DCX2496's RS-232 adapter, so the editor listed no capture device and its DCX2496 page failed with
"stty: /dev/ttyUSB0: No such file or directory" (measured 2026-12-17). The drop-in
`deploy/vim3/php8.4-fpm-sdwa5-dsp-devices.conf` keeps the real `/dev`, so a replugged adapter is found again,
and allows only the standard pseudo devices, ALSA and USB serial ports through the device cgroup.

Then the certificate ([Certificates](#certificates)) and the firewall ([Firewall](#firewall)).

The wifi fallback is `/etc/netplan/30-wifi-sdwa5.yaml` (mode 600, see [Network](#network)) with the key of
`SdWa5` under `access-points."SdWa5".auth.password` and `key-management: psk`. Apply it with
`sudo netplan generate && sudo netplan apply`.

## Update

`tools/deploy-vim3.sh` on the laptop deploys a clean `main` that equals `origin/main`. It builds the release with
`vendor/` and `assets/vendor/`, so the board needs no internet, and refuses while a measurement, tune, Auto EQ or
pop capture runs. It backs up the board's code to `/var/backups/sdwa5-dsp-<old version>-<time>.tgz` (without
`var/`, `files/measurements/` and the `.env.local` files, which stay), extracts the release over `/srv/sdwa5-dsp`,
clears the cache and compiles the assets. It installs `deploy/vim3/php-fpm-sdwa5-dsp.conf` and
`deploy/vim3/php-fpm-sdwa5-dsp-jit.ini` when they differ from the installed files, keeps the former ones as
`/var/backups/sdwa5-dsp-<old version>-<time>-<file>`, and puts them back when `php-fpm8.4 -t` refuses the new ones. Then
it restarts `sdwa5-dsp-bridge` and `php8.4-fpm`. Afterwards the 8x8 and the DCX2496 must hold the settings they held
before, and the login page must answer. A device the board does not see before the deploy (no USB id `0168:0821`, no
serial port at `$SDWA5_DSP_DCX_PORT` or `/dev/ttyUSB0`) is named in a `NOTE` and not checked. A device it sees but
cannot read stops the deploy before any change.

Without a network path the deploy runs over the USB-C cable, through a tunnel to the board's SSH port:

```bash
adb forward tcp:2222 tcp:22
BOARD=khadas@127.0.0.1 BOARD_PORT=2222 BOARD_HOST_KEY_ALIAS=10.42.0.69 tools/deploy-vim3.sh
adb forward --remove tcp:2222
```

Rollback: extract the backup over `/srv/sdwa5-dsp` as `sdwa5-dsp`, copy
`/var/backups/sdwa5-dsp-<old version>-<time>-sdwa5-dsp.conf` back to `/etc/php/8.4/fpm/pool.d/sdwa5-dsp.conf`, delete
`/etc/php/8.4/fpm/conf.d/90-sdwa5-dsp-jit.ini` when the update installed it first, then clear the cache, compile the
assets and restart the two services as the tool does.

## Migrating from trackdsp

Until 1.0.0 the project was called trackdsp, and a board installed before that runs it under the old names. It
keeps working after an update over `/srv/trackdsp` as long as nothing is renamed. The old `TRACKDSP_*` variables
still apply and take precedence over the new `SDWA5_DSP_*` defaults, the old console names (`trackdsp:bridge` and
the rest) are aliases, `bin/trackdsp` calls `bin/sdwa5-dsp`, and the editor carries over its per-browser settings
and the language cookie. The migration to the new names runs in one session on the board:

```bash
sudo systemctl disable --now trackdsp-bridge
sudo systemctl stop php8.4-fpm caddy
sudo usermod -l sdwa5-dsp -d /var/lib/sdwa5-dsp -m trackdsp && sudo groupmod -n sdwa5-dsp trackdsp
sudo mv /srv/trackdsp /srv/sdwa5-dsp
sudo -u sdwa5-dsp sed -i 's/^TRACKDSP_/SDWA5_DSP_/' /srv/sdwa5-dsp/.env.local
sudo rm /etc/systemd/system/trackdsp-bridge.service /etc/php/8.4/fpm/pool.d/trackdsp.conf \
    /etc/update-motd.d/16-trackdsp /etc/udev/rules.d/70-trackdsp.rules
sudo mv /var/backups/*-trackdsp-port-2026-09-27.tar.gz /var/backups/gitiglitzer-trackdsp-port-2026-09-27.tar.gz
```

Then copy the new archive and run the installation from "USB access and the services" onward, followed by
`composer dump-env prod`, so that `.env.local.php` carries the new names. `grep TRACKDSP_ /srv/sdwa5-dsp/.env.local.php`
must come back empty. The `bin/trackdsp` file and the aliases are removed in a later release.

## Checks

The API needs the login, so status and meters are checked in the editor itself.

```bash
curl -sI http://sdwa5-dsp.local/                                         # 308 to https://
curl --cacert sdwa5-root.crt -s https://sdwa5-dsp.local/api/status        # 401, "Login required."
ssh khadas@sdwa5-dsp.local 'sudo -u sdwa5-dsp php /srv/sdwa5-dsp/bin/sdwa5-dsp info -t usb'
ssh khadas@sdwa5-dsp.local 'systemctl status sdwa5-dsp-bridge caddy php8.4-fpm nftables --no-pager'
ssh khadas@sdwa5-dsp.local 'journalctl -u sdwa5-dsp-bridge -f'
```

The login banner shows the state of the bridge and the web server and every editor address.

### Realtime analyzer load

The analyzer is built so that full quality needs no trade-off on the board. `arecord` runs at normal priority. One
worker (`sdwa5-dsp:analyzer-worker`, `nice 10`, pinned to the CPUs of `SDWA5_DSP_WORKER_CPUS`) computes one frame per
update interval, whatever the number of browsers; a poll only reads `var/analyzer/frame.json`, so PHP-FPM does no
FFT. A frame carries banded sums only, and the browser averages and draws on canvas. Each further mic adds one FFT
of the frame size, and once Find delay gave the mics different delays one more for its own reference window. The
delay search (three FFTs of 32768) runs on every fourth frame, one mic at a time.

Share of one Cortex-A73 core at the default interval of 0.5 s, from the measured times in [Compute](#compute), the
delay search spread over its four frames:

| FFT size, mics | Without JIT | With JIT |
|---|---|---|
| 8192, 1 mic + reference | ca. 30 % (72 ms per frame measured live on 2026-12-17) | ca. 15 % |
| 32768, 1 mic + reference | ca. 61 % | ca. 30 % |
| 65536, 1 mic + reference | more than one core, a frame every ca. 0.6 s | ca. 60 % |
| 65536, 3 mics + reference | a frame every ca. 1.1 s | one core, a frame every ca. 0.56 s |

The worker never uses more than one core; when a frame takes longer than the interval, frames come less often and
the status line of the Analyzer tab shows the measured `compute_ms` of every frame. A frame with three mics is
ca. 13 to 16 kB of JSON at 1/12 octave against ca. 5 to 6 kB for one, so at 2 polls/s a client takes ca. 32 kB/s
of the crew wifi.

There is no Fast or Quality setting. It is added only if the test below shows lag, xruns or a busy bridge at full
quality.

Measure on the board with the analyzer at FFT 65536, interval 0.5 s, mic and reference on, two browsers open:

```bash
ssh khadas@sdwa5-dsp.local 'top -b -d 1 -n 10 | grep -E "php|arecord|sdwa5"'
ssh khadas@sdwa5-dsp.local 'ps -o pid,ni,psr,rss,pcpu,args -C php,arecord'
ssh khadas@sdwa5-dsp.local 'cat /proc/asound/card*/pcm0c/sub0/status; journalctl -u sdwa5-dsp-bridge --since "-5 min" | grep -ci -E "timeout|xrun"'
ssh khadas@sdwa5-dsp.local 'cat /sys/class/thermal/thermal_zone0/temp; dmesg | grep -ci -E "xrun|overrun"'
```

Pass: worker at most one core (60 % at 65536 with one mic and the JIT), `ni` 10, `psr` 2 to 4 with
`SDWA5_DSP_WORKER_CPUS=2-4`, RSS below 100 MB, no xrun or overrun from arecord and no new one in `dmesg`, no bridge
timeouts, the SoC below 60 °C (in millidegrees), meters in the editor still about three per second, and the
frames' `seq` in the Analyzer tab advancing about once per interval.

## Compute

The A311D has four Cortex-A73 cores at 2.2 GHz (CPUs 2 to 5) and two Cortex-A53 at 1.8 GHz (CPUs 0 and 1), governor
`performance`. The CLI computes its FFTs with FFTW through FFI (`App\Measurement\Fftw`, `libfftw3-double3`,
Debian's `ffi.enable=preload` allows it there), PHP-FPM with the PHP FFT; the Mali GPU and the NPU stay unused.
`SDWA5_DSP_FFTW=0` in `.env.local` keeps every FFT in PHP. Two settings make the board use its big cores fully
while CPU 5 and the A53s stay free for the bridge, `arecord`, PHP-FPM and Caddy:

```bash
cd /srv/sdwa5-dsp
# The JIT for the CLI: the analyzer worker, measure, autoeq and bench switch it on (App\Measurement\Jit)
sudo install -m 644 deploy/vim3/php-cli-sdwa5-dsp.ini /etc/php/8.4/cli/conf.d/90-sdwa5-dsp.ini
# The worker on CPUs 2 to 4: add SDWA5_DSP_WORKER_CPUS=2-4 to .env.local, then
sudo -u sdwa5-dsp composer dump-env prod
```

Both take effect with the next start of the analyzer; nothing needs a restart. To go back, delete
`/etc/php/8.4/cli/conf.d/90-sdwa5-dsp.ini` or empty `SDWA5_DSP_WORKER_CPUS` and dump the environment again.

The tuning wizard, the Auto EQ page and the takes of the Event page analyse their recordings inside PHP-FPM, which keeps
the JIT off without `deploy/vim3/php-fpm-sdwa5-dsp-jit.ini`. `tools/deploy-vim3.sh` installs it, by hand it is:

```bash
sudo install -m 644 deploy/vim3/php-fpm-sdwa5-dsp-jit.ini /etc/php/8.4/fpm/conf.d/90-sdwa5-dsp-jit.ini
sudo systemctl restart php8.4-fpm   # open editor tabs reconnect; delete the file and restart to go back
```

Measured on 2026-12-18 with `tools/bench-compute.php` on synthetic signals (WAV parse on a copy of a tuning shot), in
ms, mean ± SD of 3 runs after one warm-up, the board idle, each run pinned to one CPU under `nice 19`. The notebook is
an i9-13900HX in ddev, 8 to 9 times as fast as the board.

| Workload | A73, no JIT | A73, JIT | A53, JIT | Notebook, JIT |
|---|---|---|---|---|
| FFT power, 65536 points | 225.8 ± 1.6 | 105.8 ± 0.6 | 377.3 ± 0.2 | 11.3 ± 0.1 |
| Analyzer frame, 32768, 1 mic + reference | 227.2 ± 1.3 | 112.7 ± 0.4 | 395.5 ± 1.6 | 13.3 ± 0.8 |
| Analyzer frame, 65536, 1 mic + reference | 513.9 ± 1.9 | 262.8 ± 0.5 | 874.3 ± 2.5 | 29.6 ± 0.3 |
| Analyzer frame, 65536, 3 mics + reference | 1019.6 ± 0.4 | 515.6 ± 0.3 | 1749.7 ± 2.0 | 59.9 ± 0.3 |
| Delay search | 319.1 ± 1.8 | 158.2 ± 1.4 | 551.9 ± 0.3 | 17.1 ± 0.2 |
| Transfer function of a 6 s shot | 2666.6 ± 12.0 | 1353.0 ± 10.1 | | 157.8 ± 0.2 |
| WAV parse, one channel of a 6 s, 6-channel shot | | 157.6 ± 0.1 | | 21.9 ± 0.5 |

Measured on 2026-12-22 on version 1.73.1, the whole `measure --wav` run on a stored 20 s take with three mics and the
reference, three runs per variant, one variant at a time on one A73 each, the board idle, the SoC at 23 to 33 °C. The
output is the same in every variant:

| Variant | Mean | Runs |
|---|---|---|
| CLI, FFTW and JIT | 8.0 s | 7.97, 7.91, 8.01 s |
| PHP-FPM with `php-fpm-sdwa5-dsp-jit.ini` | 19.8 s | 20.32, 19.65, 19.56 s |
| PHP-FPM without it | 38.4 s | 38.16, 38.25, 38.91 s |

- **JIT on ARM64.** PHP 8.4.28 halves every workload, and its results equal the interpreter's: a checksum of each
  result, every float rounded to 9 digits, is the same with and without the JIT, switched on at runtime or from the
  start, and on the notebook.
- **Cost.** The CLI opcache makes every CLI start ca. 0.1 s slower (`bin/sdwa5-dsp dump --help` 180 → 287 ms,
  5 runs each) and adds 4.5 MB of RSS per process.
- **Cores.** On an idle board the scheduler puts a niced worker on an A73 by itself (CPU 5 observed), but the A53s
  are 3.3 times slower with the JIT, slower than an A73 without it, so the worker is pinned.
- **Load.** Three frame workloads in parallel on CPUs 2 to 4 for 55 s took 284 ms each instead of 263 (shared L2
  cache); the SoC rose from 34 to 49 °C (first trip point 60 °C) at a steady 2.208 GHz, and PHP-FPM answered
  `/api/measuring` without login in 29.8 ± 3.7 ms instead of 13.8 ± 1.4 ms.
- **FFTW through FFI** (prototype on the board, before 1.71.0): the power spectrum of 65536 points in 16 ms instead
  of 104 ms with the JIT, of which 2.1 ms for FFTW itself and the rest for copying between PHP arrays and C
  memory. On the notebook with the JIT, 1.71.0 took the analyzer frame of 65536 points with 3 mics from 62.2 to
  25.0 ms and the transfer function of a 6 s shot from 167.2 to 94.6 ms; every field of the transfer function
  differs by at most 4e-14 from the PHP FFT's, delay and lag not at all.
- **Notebook.** Analysing a 6 s shot (transfer function plus two parsed channels) takes the board ca. 1.7 s with the
  JIT and the notebook ca. 0.2 s, plus 0.43 s to copy its 6.9 MB WAV over the 1 Gbit/s cable, so offloading saves
  ca. 1 s of a shot's 8 s with settle. That does not justify a second analysis path with a fallback; the board
  analyses alone, and offline work such as re-analysing an archive already runs on the notebook.

## Login

Every page, the API, the event stream and the uploads need the crew login (Symfony security,
`config/packages/security.yaml`). The user is `crew`, the password is in the Vaultwarden item "SdWa5 DSP editor"
and its bcrypt hash in `SDWA5_DSP_PASSWORD_HASH`. A login lasts 30 days per browser (remember-me cookie). Five
wrong passwords within a minute block that address for a minute. File > Log out ends it.

API requests release the PHP session once the login is read (`SessionReleaseListener`), so a take that runs for a
minute holds back neither Mute in the same browser nor the PHP-FPM workers.

The API answers `401` without a login, the editor then opens the login form. Writes still need the header
`X-Sdwa5-Dsp` (`App\EventListener\ApiGuardListener`), which keeps other websites in the same browser from using
the login.

To change the password, edit it in Vaultwarden, hash it on the board and run `composer dump-env prod` again.

## Certificates

The editor speaks HTTPS only. The root CA "SdWa5 DSP Root CA" signs the server certificate directly, with no
intermediate, because Debian's Caddy 2.6 can run its own CA only with the root key on the board. The root key
stays in Vaultwarden, the board holds only the server certificate.

| | |
|---|---|
| Root | EC P-256, 10 years, name constraints `10.42.0.0/24`, `192.168.68.0/22`, `127.0.0.0/8`, `sdwa5-dsp`, `.local`, `localhost`, `sdwa5.org`. A leaked root key cannot vouch for any other website |
| Server certificate | 825 days (Apple's limit), `10.42.0.1`, `192.168.68.11`, `127.0.0.1`, `sdwa5-dsp`, `sdwa5-dsp.local`, `localhost` |
| Vaultwarden | "SdWa5 DSP CA" (owner only): `root.crt`, `root.key`, `server.crt`, `server.key`. "SdWa5 DSP editor" (crew): login, URLs, `sdwa5-root.crt`, install steps |
| Board | `/etc/caddy/sdwa5-dsp.crt` (644) and `/etc/caddy/sdwa5-dsp.key` (640, group `caddy`) |

[deploy/vim3/sdwa5-cert.sh](../deploy/vim3/sdwa5-cert.sh) does all of it on a laptop, offline from the local
vault as well:

```bash
export BW_SESSION="$(bw unlock --raw)"
deploy/vim3/sdwa5-cert.sh init "<organization>" "<crew collection>"   # once
deploy/vim3/sdwa5-cert.sh install khadas@sdwa5-dsp.local
```

The login banner counts the days left and says RENEW below 60. Then:

```bash
deploy/vim3/sdwa5-cert.sh renew
deploy/vim3/sdwa5-cert.sh install khadas@sdwa5-dsp.local
```

A reinstalled board gets the same certificate with `install`, crew devices notice nothing. A new root is needed
only after 10 years or for an address outside the constraints, and then every crew device installs it again.

Check from a laptop with the root: `curl --cacert sdwa5-root.crt -sI https://192.168.68.11/login`.

## Crew devices

Each device installs `sdwa5-root.crt` from the Vaultwarden item "SdWa5 DSP editor" once, then the browser
shows no warning. A device without it still works after accepting the warning, until the next certificate.

| Device | Steps |
|---|---|
| Android | Settings > Security > Encryption & credentials > Install a certificate > CA certificate > Install anyway. Needs a screen lock. Chrome trusts it, Firefox needs Settings > About Firefox, tap the logo 5 times, then "Use third party CA certificates" in the secret settings. Menu names differ by maker |
| Windows | Double-click the file > Install Certificate > Current User > Place all certificates in the following store > Trusted Root Certification Authorities > confirm the warning. Chrome, Edge and Firefox use it |
| Linux | Chrome: Settings > Privacy and security > Security > Manage certificates > Authorities > Import, tick "Trust this certificate for identifying websites". Firefox, once per profile: Settings > Privacy & Security > View Certificates > Authorities > Import, the same tick. For curl and other tools: `sudo cp sdwa5-root.crt /usr/local/share/ca-certificates/ && sudo update-ca-certificates` |
| iOS | Open the file > Settings > Profile Downloaded > Install, then General > About > Certificate Trust Settings > turn on "SdWa5 DSP Root CA" |

## Firewall

[deploy/vim3/nftables.conf](../deploy/vim3/nftables.conf) denies every inbound connection except SSH, HTTP
(redirect only), HTTPS, mDNS (Avahi), ICMP and DHCP (server on `end0` for path B, client everywhere). The board
forwards nothing. List the listeners first, every one outside that list stays unreachable:

```bash
sudo ss -tulpn
```

Apply it with a rollback, so a mistake cannot lock SSH out. The timer empties the ruleset after 2 minutes unless
it is stopped:

```bash
sudo install -m 755 deploy/vim3/nftables.conf /etc/nftables.conf
sudo /usr/sbin/nft -c -f /etc/nftables.conf
sudo systemd-run --unit=nft-rollback --on-active=120 /usr/sbin/nft flush ruleset
sudo /usr/sbin/nft -f /etc/nftables.conf
# in a second SSH session, check that it still connects, then:
sudo systemctl stop nft-rollback.timer
sudo systemctl enable --now nftables
```

## Network

Off grid the Deco X50 has no uplink. Its wifi works without one, but it bridges its wired LAN port only after
its WAN port holds a DHCP lease. The board covers both, so the editor needs neither an uplink nor a DHCP box.

```
t.racks 8x8 ──USB──► VIM3 ──Ethernet──► Deco WAN port   (B: the VIM3 serves the Deco a lease)
                      ))) wifi SdWa5 ))) Deco           (A: fixed address, works without the cable)
```

The 8x8 needs no Ethernet cable. The bridge talks to it over USB only (`--target=usb`), and the Deco LAN port
comes up only after path B has run, so a cable there adds no path that works without the board. It would only
serve the vendor editor, which writes past the bridge, so the editor shows stale values until the next resync.
Plug it in for a vendor editor session only (the 8x8 answers on `192.168.68.10`).

The ports are planned like this. Only the first 8x8 works today, see "Several devices" in [TODO.md](../TODO.md).

| Port | Device |
|---|---|
| VIM3 USB, first port | 8x8 number 1 |
| VIM3 USB, second port | 8x8 number 2 |
| VIM3 Ethernet | Deco WAN port (path B) |
| Deco LAN port | reserved for a third device over the network |

The board has two USB-A sockets behind an onboard hub, one USB 3.0 (900 mA) and one USB 2.0 (500 mA). The
USB-C socket is the power input and stays a USB device, since the boot arguments set `otg_device=1`, so a USB-C
hub there shows nothing. The header's USB pins (3 and 4) are out of reach in the case. A third USB device, such as
the DCX2496's RS-232 adapter next to the 8x8 and the UMC1820, needs a USB-A hub in one of the two sockets.

| Path | Board address | Editor from the crew wifi |
|---|---|---|
| B, Ethernet to the Deco WAN port | `10.42.0.1/24`, DHCP server, the Deco gets `10.42.0.10`–`.49` | `https://10.42.0.1/` through the Deco's NAT |
| A, wifi `SdWa5` (`/etc/netplan/30-wifi-sdwa5.yaml`, WPA2, country DE) | `192.168.68.11/22`, gateway and DNS `192.168.68.1`, route metric 600 | `https://192.168.68.11/` |

`sdwa5-wan-dhcp.service` ([deploy/vim3/sdwa5-wan-dhcp](../deploy/vim3/sdwa5-wan-dhcp)) decides the role of
Ethernet. `end0` starts as a DHCP client. With a link but no lease after 10 s it serves DHCP itself, and when
the link drops it returns to client mode. On a LAN with a router (at a venue, for example) the board therefore stays a
client and never serves DHCP there. Plug it into the Deco's WAN port only. On the LAN port it would find no
router while the Deco waits for a lease and serve DHCP inside `SdWa5`.

The Deco sits in a closed case that has to be unscrewed before any cable can be changed, so the board cannot
end up on the LAN port by mistake.

A laptop that also has another uplink needs a route for B, for example
`nmcli dev modify wlp0s20f3 +ipv4.routes "10.42.0.0/24 192.168.68.1"`. Phones need none.

A laptop that stands in for the board on the Deco WAN port needs a NetworkManager profile with
`ipv4.method shared` on its Ethernet port. Delete that profile after the test. While it exists, NetworkManager
creates no automatic DHCP profile for the port, and the laptop gets no address on a normal LAN.

Power cuts with the Deco offline, until the editor answers again. Each cut was measured once.

| Cut | Ethernet in, both paths (2026-09-27) | Wifi only, path A (2026-09-28) |
|---|---|---|
| VIM3 only | about 70 s | about 50 s |
| Deco only | about 95 s | about 100 s |
| Deco and VIM3 on one power strip | about 100 s | – |
| VIM3, Deco and 8x8 together | – | about 80 s |

With the Ethernet in, the editor on `192.168.68.11` comes first and path B follows about 10 s later. Without it
the board does not wait for a lease on `end0`, so a VIM3 cut is over sooner. The Deco's boot sets the pace, the
board is ready after about 25 s. After every cut the board rejoins `SdWa5` by itself, and the bridge finds the
8x8 on USB again and has finished its resync by the time the editor answers.

A laptop or phone that knows other wifi networks may join one of them while the Deco boots and stay there.
Switch it back to `SdWa5` by hand, or turn off autoconnect for the other networks on devices used at the rack.

The board takes its power over USB-C only and has no battery. A worn or loose cable switches it off without a
trace, which happened on 2026-09-28. Use a cable known to be good and seat it firmly. A charger shared with a
phone is fine; plugging the phone in did not reset the board.

The board has an RTC (`rtc-hym8563`) without a backup battery. Off grid its clock resumes from the last saved
time (fake-hwclock) and runs late, which shows in log times and auto EQ file names. A 3 V cell on the RTC
connector fixes that.

Settings of an earlier port on this board are kept disabled and archived:

- `/etc/systemd/network/05-trackdsp-ap.network.disabled` (access point `10.77.0.1` on `wlan0`)
- `/etc/systemd/network/10-netplan-all-eth-interfaces.network.d/20-fritz-dhcp.conf.disabled` (leases from
  `192.168.188.1` only)
- `/var/backups/gitiglitzer-trackdsp-port-2026-09-27.tar.gz`
