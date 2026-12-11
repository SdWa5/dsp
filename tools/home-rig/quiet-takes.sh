#!/bin/sh
# Root wrapper for quiet takes: stops clevo-fan-guard, runs fan-ctl.py, runs $RUNNER as stefanr, always restores
# the guard.
#
# Usage: SUDO_ASKPASS=/usr/bin/ksshaskpass sudo -A sh -c 'RUNNER=<script> tools/home-rig/quiet-takes.sh'
# Env:   RUNNER   the take script (default run-devices.sh beside this file)
#        FAN_CTL  fan-ctl.py of bestcodename/clevo-fan-control
#        FIFO, FAN_LOG  fan command FIFO and log (default /run/user/1000/home-rig-fan.*)
here=$(dirname "$(readlink -f "$0")")
fan_ctl=${FAN_CTL:-/home/stefanr/PhpstormProjects/private/bestcodename/clevo-fan-control/scripts/fan-ctl/fan-ctl.py}
fifo=${FIFO:-/run/user/1000/home-rig-fan.fifo}
fan_log=${FAN_LOG:-/run/user/1000/home-rig-fan.log}

/usr/bin/systemctl stop clevo-fan-guard
/usr/bin/python3 "$fan_ctl" "$fifo" "$fan_log" &
controller=$!
sleep 2

/usr/sbin/runuser -u stefanr -- env \
    HOME=/home/stefanr \
    XDG_RUNTIME_DIR=/run/user/1000 \
    PATH="$PATH:/usr/local/bin" \
    FIFO="$fifo" \
    FAN_LOG="$fan_log" \
    "${RUNNER:-$here/run-devices.sh}"
status=$?

echo quit > "$fifo"
sleep 2
kill "$controller" 2>/dev/null
/usr/bin/systemctl start clevo-fan-guard
echo "takes exit $status, guard $(/usr/bin/systemctl is-active clevo-fan-guard)"
