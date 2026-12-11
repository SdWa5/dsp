#!/usr/bin/env bash
# Device takes of the home rig: every speaker × mic cell, three seeds, fans 60 s at 100 % before and 40 % during
# each take, mixer, thermal and fan context per take, Redmi screenshot mid-take. Chime, 30 s to leave the room,
# two chimes at the end. A take that fails (exit 1: no shot above the room) is logged and the run goes on.
# Run through quiet-takes.sh, which provides the fan controller.
#
# Env: PREFIX (dev), LEVEL (-15), POSITION (a3), SPEAKERS ("bose notebook"), MICS ("headset internal"),
#      SEEDS ("1 2 3"), ARCHIVE (files/measurements/home-rig), CODE_DIR, FIFO, FAN_LOG
set -u

here=$(dirname "$(readlink -f "$0")")
main=$(git -C "$here" worktree list --porcelain | sed -n '1s/^worktree //p')
export ARCHIVE=${ARCHIVE:-files/measurements/home-rig}
archive=$main/$ARCHIVE
context=$archive/context-device-takes.txt
prefix=${PREFIX:-dev}
level=${LEVEL:--15}
position=${POSITION:-a3}
fifo=${FIFO:?run through quiet-takes.sh}
fan_log=${FAN_LOG:?run through quiet-takes.sh}
playback=plughw:CARD=PCH,DEV=0

mkdir -p "$archive"
/usr/sbin/alsactl -f "$archive/mixer-before-$prefix.state" store PCH

chime() {
    "$here/mixer.sh" bose headset > /dev/null
    amixer -q -c PCH sset Speaker 87 unmute
    aplay -q -D "$playback" "$here/chime.wav"
}

chime
echo "chime played, waiting 30 s"
sleep 30

for speakers in ${SPEAKERS:-bose notebook}; do
    for mic in ${MICS:-headset internal}; do
        "$here/mixer.sh" "$speakers" "$mic" > /dev/null
        arecord -q -D "$playback" -c 2 -f S16_LE -r 48000 -d 3 /dev/null
        for seed in ${SEEDS:-1 2 3}; do
            name=$prefix-$speakers-$mic-$position-m${level#-}-fan40-$seed
            if [ -e "$archive/$name.json" ]; then
                echo "$name exists, skipped"
                continue
            fi

            echo 255 > "$fifo"
            sleep 60
            echo 102 > "$fifo"
            sleep 2
            "$here/mixer.sh" "$speakers" "$mic" > /dev/null
            amixer -c PCH contents > "$archive/$name.mixer.txt"
            arecord -q -D "$playback" -c 2 -f S32_LE -r 48000 -d 3 /dev/null

            start=$(date +%s)
            ( sleep 12; "$here/spl-shot.sh" "$archive/$name.redmi.png" ) &
            SEED=$seed "$here/take.sh" "$name" "$playback" "$level" out1 out2 out1,out2
            status=$?
            wait
            end=$(date +%s)
            echo 255 > "$fifo"

            alarm=$(awk -v s="$start" -v e="$end" '$1 >= s && $1 <= e && /ALARM/' "$fan_log")
            [ -n "$alarm" ] && echo "$name: $alarm"
            thermal=$(
                journalctl -u thermal-log --since "@$start" --until "@$end" -o cat --no-pager \
                    | awk '{for (i = 1; i <= NF; i++) if ($i ~ /^(pkg_c|fan1_rpm|fan2_rpm|fan_pct|pkg_w)=/) printf "%s ", $i; print ""}'
            )
            {
                echo "$name $(date -d "@$start" +%FT%T) to $(date -d "@$end" +%T), take exit $status"
                echo "$thermal" | sed 's/^/  /'
                echo "  fans: 60 s at 100 % before, 40 % (raw 102) during; package per second in the fan log"
                awk -v s="$start" -v e="$end" '
                    $1 >= s && $1 <= e && /pkg=/ {
                        sub("pkg=", "", $3)
                        n++
                        sum += $3
                        if ($3 > max) max = $3
                    }
                    END { if (n) printf "  pkg during: mean %.0f max %d C\n", sum / n, max }
                ' "$fan_log"
            } >> "$context"
        done
    done
done

chime
chime
echo "all takes done"
