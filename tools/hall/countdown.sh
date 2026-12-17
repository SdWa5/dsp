#!/usr/bin/env bash
# Chimes on the notebook for hall takes: "start" counts down 30 s to leave the room, as
# tools/home-rig/run-devices.sh does (gaps 15, 8, 4, 2 and 1 s; every third chime and the last at full volume,
# the others at half), "end" plays two full chimes when the takes are done.
#
# Plays straight to ALSA, because PipeWire on stefan-notebook shows only its dummy sink in the hall.
#
# Usage: tools/hall/countdown.sh start|end
# Environment: PLAYBACK (default plughw:CARD=PCH,DEV=0), CHIME_DIR (default tools/home-rig beside this folder)
set -euo pipefail

mode=${1:?usage: countdown.sh start|end}
playback=${PLAYBACK:-plughw:CARD=PCH,DEV=0}
chime_dir=${CHIME_DIR:-$(dirname "$0")/../home-rig}

if [ ! -f "$chime_dir/chime.wav" ] || [ ! -f "$chime_dir/chime-half.wav" ]; then
    echo "STOP: no chime.wav or chime-half.wav in $chime_dir" >&2
    exit 1
fi

# The notebook speakers at the level the home rig uses.
amixer -q -c PCH sset Master 87 unmute
amixer -q -c PCH sset Speaker 87 unmute

# chime [half]: the full chime, or chime-half.wav (-6 dB) with "half"
chime() {
    if [ "${1:-}" = half ]; then
        aplay -q -D "$playback" "$chime_dir/chime-half.wav"
    else
        aplay -q -D "$playback" "$chime_dir/chime.wav"
    fi
}

countdown() {
    local gaps=(15 8 4 2 1)
    local count=1

    chime
    echo "countdown: leave the room, the takes start in 30 s"

    for gap in "${gaps[@]}"; do
        sleep "$gap"
        count=$((count + 1))
        if (( count % 3 == 1 || count == ${#gaps[@]} + 1 )); then
            chime
        else
            chime half
        fi
    done
}

case "$mode" in
    start)
        countdown
        ;;
    end)
        chime
        sleep 1
        chime
        echo "end chimes played"
        ;;
    *)
        echo "STOP: mode must be start or end" >&2
        exit 1
        ;;
esac
