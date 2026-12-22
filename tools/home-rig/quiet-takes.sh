#!/bin/sh
# Root wrapper for quiet takes: stops clevo-fan-guard, runs fan-ctl, runs $RUNNER as the owner of the
# checkout, always restores the guard.
#
# Usage: SUDO_ASKPASS=/usr/bin/ksshaskpass sudo -A sh -c 'FAN_CTL=<fan-ctl> RUNNER=<script> tools/home-rig/quiet-takes.sh'
# Env:   RUNNER   the take script (default run-devices.sh beside this file)
#        FAN_CTL  the fan controller, called as `fan-ctl <fifo> <log>` (required)
#        FIFO     fan command FIFO in the checkout's var/, where the container reaches it
#                 (default var/home-rig-fan.fifo of this checkout)
#        FAN_LOG  fan log (default /run/user/<uid of the owner>/home-rig-fan.log)
here=$(dirname "$(readlink -f "$0")")
if [ -z "${FAN_CTL:-}" ]; then
    echo "usage: FAN_CTL=<fan-ctl> [RUNNER=<script>] $0" >&2
    exit 2
fi
fan_ctl=$FAN_CTL
owner=$(stat -c %U "$here")
home=$(getent passwd "$owner" | cut -d: -f6)
uid=$(id -u "$owner")
fifo=${FIFO:-$(readlink -f "$here/../..")/var/home-rig-fan.fifo}
fan_log=${FAN_LOG:-/run/user/$uid/home-rig-fan.log}

/usr/bin/systemctl stop clevo-fan-guard
# A regular file left at the FIFO path (a failed run's "quit") makes fan-ctl refuse to start
[ -e "$fifo" ] && [ ! -p "$fifo" ] && rm -f "$fifo"
/usr/bin/python3 "$fan_ctl" "$fifo" "$fan_log" &
controller=$!
sleep 2

/usr/sbin/runuser -u "$owner" -- env \
    HOME="$home" \
    XDG_RUNTIME_DIR="/run/user/$uid" \
    PATH="$PATH:/usr/local/bin" \
    FIFO="$fifo" \
    FAN_LOG="$fan_log" \
    "${RUNNER:-$here/run-devices.sh}"
status=$?

[ -p "$fifo" ] && echo quit > "$fifo"
sleep 2
kill "$controller" 2>/dev/null
/usr/bin/systemctl start clevo-fan-guard
echo "takes exit $status, guard $(/usr/bin/systemctl is-active clevo-fan-guard)"
