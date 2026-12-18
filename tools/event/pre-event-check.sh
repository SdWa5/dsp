#!/usr/bin/env bash
# Pre-event check of docs/event-runbook.md, lines 1 to 7, run from the notebook. It stops at the first line that
# fails with "STOP: …" and exit 1, and ends with "pre-event check passed".
#
# Read only: it changes nothing on the 8x8, the DCX2496 or the board. A pending measurement restore is reported,
# not replayed; replay it with `measure --restore` on the board, then run the check again. The readbacks go to a
# temporary directory of the sdwa5-dsp user on the board, removed at the end.
#
# Usage: tools/event/pre-event-check.sh <user@board> <version> <8x8 preset> <dcx preset>
#   e.g. tools/event/pre-event-check.sh khadas@192.168.68.11 1.73.1 2026-12-18-hall-tuned 2026-12-18-hall-tuned
#   The presets are file names in files/presets/ without .bin or .dcx.json.
# Env:   BOARD_KEY   SSH key for the board (default ~/.ssh/id_ed25519_vim3)
set -uo pipefail

usage() {
    echo "Usage: pre-event-check.sh <user@board> <version> <8x8 preset> <dcx preset>" >&2
    exit 2
}

if [ "$#" -ne 4 ]; then
    usage
fi

board=$1
version=$2
preset_8x8=$3
preset_dcx=$4
key=${BOARD_KEY:-$HOME/.ssh/id_ed25519_vim3}

for value in "$version" "$preset_8x8" "$preset_dcx"; do
    if [[ ! "$value" =~ ^[A-Za-z0-9._-]+$ ]]; then
        echo "STOP: '$value' is not a plain version or preset name"
        exit 1
    fi
done

# The board part. Everything is a function and main runs last, so bash has read the whole script before anything
# starts, and no command can read the rest of it from stdin.
remote_check() {
    cat <<'REMOTE'
set -uo pipefail

console() {
    sudo -u sdwa5-dsp php bin/sdwa5-dsp "$@" < /dev/null
}

as_app() {
    sudo -u sdwa5-dsp "$@" < /dev/null
}

stop() {
    echo "STOP: $1"
    exit 1
}

check() {
    local version=$1
    local preset_8x8=files/presets/$2.bin
    local preset_dcx=files/presets/$3.dcx.json
    local name
    local preset_sha
    local board_sha

    cd /srv/sdwa5-dsp || stop "no /srv/sdwa5-dsp on the board"

    # 1 version
    if ! as_app grep -qF "\"version\": \"$version\"," composer.json; then
        stop "board runs $(as_app grep '"version"' composer.json | tr -d ' ,'), not $version"
    fi
    echo "1 version $version"

    # 2 no take running
    if pgrep -af 'sdwa5-dsp[: ](measure|tune|autoeq)'; then
        stop "a take is running (above)"
    fi
    echo "2 no take running"

    # 3 no pending restore
    if as_app test -e var/bridge.measure.restore.json; then
        stop "a cut-off take left var/bridge.measure.restore.json: run measure --restore, then check again"
    fi
    echo "3 nothing to restore"

    if ! as_app test -f "$preset_8x8"; then
        stop "no $preset_8x8 on the board"
    fi
    if ! as_app test -f "$preset_dcx"; then
        stop "no $preset_dcx on the board"
    fi

    # global, so the EXIT trap of the subshell still sees it
    work=$(as_app mktemp -d)
    if [ -z "$work" ]; then
        stop "no temporary directory for the readbacks"
    fi
    trap 'as_app rm -r "$work"' EXIT

    # 4 8x8 byte-equal to the preset
    if ! console dump "$work/8x8.bin" > /dev/null; then
        stop "8x8 dump failed"
    fi
    if ! as_app cmp "$work/8x8.bin" "$preset_8x8"; then
        stop "8x8 differs from $preset_8x8"
    fi
    echo "4 8x8 equals $preset_8x8"

    # 5 DCX2496 state hash equal to the preset's
    if ! console dcx state --save="$work/dcx.json" > /dev/null; then
        stop "DCX2496 readback failed"
    fi
    board_sha=$(as_app jq -r .sha256 "$work/dcx.json")
    preset_sha=$(as_app jq -r .sha256 "$preset_dcx")
    if [ -z "$board_sha" ] || [ "$board_sha" != "$preset_sha" ]; then
        stop "DCX2496 sha256 $board_sha differs from $preset_dcx ($preset_sha)"
    fi
    echo "5 DCX2496 equals $preset_dcx"

    # 6 services
    for name in sdwa5-dsp-bridge php8.4-fpm caddy; do
        if ! systemctl is-active --quiet "$name"; then
            stop "$name is $(systemctl is-active "$name")"
        fi
    done
    echo "6 sdwa5-dsp-bridge, php8.4-fpm and caddy active"
}

main() {
    ( check "$@" )
    exit $?
}

main "$@"
REMOTE
}

if ! remote_check | ssh -i "$key" "$board" 'bash -s' -- "$version" "$preset_8x8" "$preset_dcx"; then
    echo "STOP: the board part failed (above)"
    exit 1
fi

# 7 login page over the network the crew uses
host=${board#*@}
status_line=$(curl -skI "https://$host/login" | head -n 1 | tr -d '\r')
if [[ ! "$status_line" =~ ^HTTP/[0-9.]+\ 200 ]]; then
    echo "STOP: https://$host/login answered '$status_line', not 200"
    exit 1
fi
echo "7 https://$host/login 200"

echo "pre-event check passed"
