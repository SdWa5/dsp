#!/usr/bin/env bash
# Deploys main to the VIM3 board. Builds the release here with vendor/ and assets/vendor/, so the board needs no
# internet; backs up the board's current code to /var/backups (root, mode 600; without var/, files/measurements/
# and the .env.local files); extracts the release over the checkout on the board, clears the cache, compiles the
# assets, installs PHP-FPM's pool file and JIT ini when they differ, and restarts the bridge and PHP-FPM.
# Afterwards the 8x8 and the DCX2496 must hold the settings they held before and the login page must answer;
# anything else is a STOP. A device the board does not see before the deploy is named in a NOTE and not checked.
# Rollback: docs/vim3.md, section Update.
#
# Usage: tools/deploy-vim3.sh
# Env:   BOARD                 ssh target (default khadas@10.42.0.69)
#        BOARD_PORT            ssh port (default 22), such as the local end of an adb forward
#        BOARD_HOST_KEY_ALIAS  name of the board in known_hosts when BOARD is a tunnel (default: BOARD's host)
#        SSH_KEY               key for the board (default ~/.ssh/id_ed25519_vim3)
#        BOARD_DIR             checkout on the board (default /srv/sdwa5-dsp)
# Stops before any change when the checkout is not a clean main equal to origin/main, the release already exists
# in var/release/, or a measurement, tune, Auto EQ or pop capture runs on the board, started on the console or in a
# browser. A configuration file that php-fpm refuses is put back before anything restarts.
set -uo pipefail

board=${BOARD:-khadas@10.42.0.69}
ssh_key=${SSH_KEY:-$HOME/.ssh/id_ed25519_vim3}
board_dir=${BOARD_DIR:-/srv/sdwa5-dsp}
ssh_options=(-o BatchMode=yes -o ConnectTimeout=15 -o "Port=${BOARD_PORT:-22}" -i "$ssh_key")
if [ -n "${BOARD_HOST_KEY_ALIAS:-}" ]; then
    ssh_options+=(-o "HostKeyAlias=$BOARD_HOST_KEY_ALIAS")
fi

checkout=$(git -C "$(dirname "$0")" rev-parse --show-toplevel) || exit 1
cd "$checkout" || exit 1
if [ -n "$(git status --porcelain)" ]; then
    echo 'STOP: checkout not clean'
    exit 1
fi
if [ "$(git branch --show-current)" != main ]; then
    echo 'STOP: checkout not on main'
    exit 1
fi
if ! git fetch --quiet origin; then
    echo 'STOP: git fetch failed'
    exit 1
fi
if [ "$(git rev-parse main)" != "$(git rev-parse origin/main)" ]; then
    echo 'STOP: main differs from origin/main'
    exit 1
fi

version=$(jq -r .version composer.json)
release=var/release/sdwa5-dsp-$version
archive=$release-full.tgz
if [ -e "$release" ] || [ -e "$archive" ]; then
    echo "STOP: $release or $archive exists"
    exit 1
fi

echo "build $version from main $(git rev-parse --short main)"
mkdir -p "$release"
if ! git archive --format=tar main -- . ':!captures' ':!legacy' ':!tools' ':!tests' | tar -x -C "$release"; then
    echo 'STOP: git archive failed'
    exit 1
fi
if ! ddev exec composer install \
    --working-dir="$release" \
    --no-dev \
    --classmap-authoritative \
    --no-interaction \
    --no-scripts \
    --no-progress > "$release.composer.log" 2>&1; then
    echo "STOP: composer install failed, see $release.composer.log"
    exit 1
fi
if [ ! -d assets/vendor ] || ! cp -a assets/vendor "$release/assets/"; then
    echo "STOP: assets/vendor missing or not copied; run importmap:install in the checkout first"
    exit 1
fi
if ! tar -C "$release" -czf "$archive" .; then
    echo "STOP: archive failed"
    exit 1
fi
sha=$(sha256sum "$archive" | cut -d' ' -f1)
echo "archive $archive ${sha:0:8}"

if ! scp -q "${ssh_options[@]}" "$archive" "$board:/tmp/sdwa5-dsp-$version-full.tgz"; then
    echo 'STOP: copy to the board failed'
    exit 1
fi

ssh -T "${ssh_options[@]}" "$board" "bash -s -- $version $sha $board_dir" <<'REMOTE'
version=$1
sha=$2
board_dir=$3
archive=/tmp/sdwa5-dsp-$version-full.tgz
console="sudo -u sdwa5-dsp php bin/sdwa5-dsp"
cd "$board_dir" || exit 1

if [ "$(sha256sum "$archive" | cut -d' ' -f1)" != "$sha" ]; then
    echo 'STOP: archive on the board differs from the built one'
    exit 1
fi
if pgrep -af 'bin/sdwa5-dsp (measure|tune|auto-eq)|pop-capture'; then
    echo 'STOP: a measurement, tune, Auto EQ or pop capture runs'
    exit 1
fi
# A take of the browser runs in a PHP-FPM worker, which the restart below would cut off
lock=var/bridge.measure.lock
if [ -e "$lock" ] && ! sudo -u sdwa5-dsp flock --nonblock "$lock" true; then
    echo 'STOP: a take holds the measurement lock'
    exit 1
fi

# Which devices the board sees, decided once: the 8x8 by its USB id, the DCX2496 by the port the console opens
# (TtyPort::configured())
if ! lsusb > /dev/null; then
    echo 'STOP: lsusb failed'
    exit 1
fi
has_8x8=0
if lsusb -d 0168:0821 > /dev/null; then
    has_8x8=1
    echo '8x8 present'
else
    echo 'NOTE: the board sees no 8x8; its before and after check is skipped'
fi
dcx_port=$(sudo -u sdwa5-dsp printenv SDWA5_DSP_DCX_PORT)
dcx_port=${dcx_port:-/dev/ttyUSB0}
has_dcx=0
if [ -c "$dcx_port" ]; then
    has_dcx=1
    echo "DCX2496 adapter present at $dcx_port"
else
    echo "NOTE: the board sees no DCX2496 adapter at $dcx_port; its before and after check is skipped"
fi

old=$(jq -r .version composer.json)
if [ "$has_8x8" = 1 ] && ! $console dump /tmp/deploy-before-8x8.bin > /dev/null; then
    echo 'STOP: 8x8 dump failed'
    exit 1
fi
if [ "$has_dcx" = 1 ] && ! $console dcx state --save=/tmp/deploy-before-dcx.json > /dev/null; then
    echo 'STOP: DCX state failed'
    exit 1
fi

backup=/var/backups/sdwa5-dsp-$old-$(date +%Y%m%d-%H%M%S).tgz
if ! sudo tar -C "$board_dir" -czf "$backup" \
    --exclude=./var \
    --exclude=./files/measurements \
    --exclude=./.env.local \
    --exclude=./.env.local.php \
    .; then
    echo 'STOP: backup failed'
    exit 1
fi
sudo chmod 600 "$backup"
echo "backup $backup $(sudo du -h "$backup" | cut -f1)"

if ! sudo -u sdwa5-dsp env HOME=/var/lib/sdwa5-dsp tar -xzf "$archive" -C "$board_dir"; then
    echo 'STOP: extract failed; roll back from the backup'
    exit 1
fi
echo "version $old -> $(jq -r .version composer.json)"
if ! $console cache:clear > /dev/null 2>&1; then
    echo 'STOP: cache:clear failed'
    exit 1
fi
if ! $console asset-map:compile > /dev/null 2>&1; then
    echo 'STOP: asset-map:compile failed'
    exit 1
fi
install_fpm_config() {
    local source=$1
    local target=$2
    local former=${backup%.tgz}-${target##*/}

    if [ -e "$target" ] && cmp -s "$source" "$target"; then
        return 0
    fi
    if [ -e "$target" ] && ! sudo cp -a "$target" "$former"; then
        echo "STOP: backup of $target failed"
        return 1
    fi
    if ! sudo install -m 644 "$source" "$target"; then
        echo "STOP: install of $target failed"
        return 1
    fi
    if ! sudo /usr/sbin/php-fpm8.4 -t; then
        if [ -e "$former" ]; then
            sudo cp -a "$former" "$target"
        else
            sudo rm "$target"
        fi
        echo "STOP: php-fpm refuses $target; the former state is back"
        return 1
    fi
    echo "installed $target"
}

install_fpm_config deploy/vim3/php-fpm-sdwa5-dsp.conf /etc/php/8.4/fpm/pool.d/sdwa5-dsp.conf || exit 1
install_fpm_config deploy/vim3/php-fpm-sdwa5-dsp-jit.ini /etc/php/8.4/fpm/conf.d/90-sdwa5-dsp-jit.ini || exit 1
sudo systemctl restart sdwa5-dsp-bridge php8.4-fpm
sleep 3
echo "services $(systemctl is-active sdwa5-dsp-bridge php8.4-fpm caddy | paste -s -d' ' -)"
login=$(curl -sk -o /dev/null -w '%{http_code}' https://localhost/login)
echo "login page HTTP $login"

failed=0
if [ "$has_8x8" = 1 ]; then
    if ! $console dump /tmp/deploy-after-8x8.bin > /dev/null; then
        echo 'STOP: 8x8 dump failed after the deploy'
        failed=1
    elif cmp -s /tmp/deploy-before-8x8.bin /tmp/deploy-after-8x8.bin; then
        echo '8x8 unchanged'
    else
        echo 'STOP: 8x8 differs after the deploy'
        failed=1
    fi
fi
if [ "$has_dcx" = 1 ]; then
    if ! $console dcx state --save=/tmp/deploy-after-dcx.json > /dev/null; then
        echo 'STOP: DCX state failed after the deploy'
        failed=1
    elif [ "$(jq -r .sha256 /tmp/deploy-before-dcx.json)" = "$(jq -r .sha256 /tmp/deploy-after-dcx.json)" ]; then
        echo 'DCX unchanged'
    else
        echo 'STOP: DCX differs after the deploy'
        failed=1
    fi
fi
if [ "$login" != 200 ]; then
    echo 'STOP: login page does not answer 200'
    failed=1
fi
sudo rm -f "$archive" /tmp/deploy-before-8x8.bin /tmp/deploy-after-8x8.bin /tmp/deploy-before-dcx.json /tmp/deploy-after-dcx.json
exit "$failed"
REMOTE
status=$?
if [ "$status" -ne 0 ]; then
    echo "STOP: deploy on the board ended with $status"
    exit "$status"
fi
echo "deployed $version"
