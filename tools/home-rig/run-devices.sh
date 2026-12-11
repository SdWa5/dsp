#!/usr/bin/env bash
# Device takes of the home rig through `tune run`: every speaker × mic cell and seed, with fan pacing, room listens
# and retakes on room noise (see docs/automation.md). Chime, 30 s to leave the room, two chimes at the end; then
# the thermal context of the run and any fan alarm. Run through quiet-takes.sh, which provides the fan controller.
#
# Env: PREFIX (dev), LEVEL (-15), POSITION (a3), CELLS (all four), SEEDS (1,2,3), FLOOR ("<mic>:<take> ..."),
#      ARCHIVE (files/measurements/home-rig), CODE_DIR (/var/www/html), FIFO, FAN_LOG
set -u

here=$(dirname "$(readlink -f "$0")")
main=$(git -C "$here" worktree list --porcelain | sed -n '1s/^worktree //p')
archive=${ARCHIVE:-files/measurements/home-rig}
code_dir=${CODE_DIR:-/var/www/html}
level=${LEVEL:--15}
fifo=${FIFO:?run through quiet-takes.sh}
fan_log=${FAN_LOG:?run through quiet-takes.sh}
playback=plughw:CARD=PCH,DEV=0

cd "$main" || exit 2
mkdir -p "$archive"

# A worktree without the bridge socket plays nothing (2026-12-11, three takes lost)
if ! ddev --skip-hooks exec test -S "$code_dir/var/bridge.sock"; then
    echo "No bridge socket at $code_dir/var/bridge.sock. In a worktree: ln -s /var/www/html/var/bridge.sock var/bridge.sock" >&2
    exit 3
fi

floors=()
for floor in ${FLOOR:-}; do
    floors+=("--floor=$floor")
done

# chime [half]: the full chime, or chime-half.wav (-6 dB) with "half"
chime() {
    "$here/mixer.sh" bose headset > /dev/null
    amixer -q -c PCH sset Speaker 87 unmute
    if [ "${1:-}" = half ]; then
        aplay -q -D "$playback" "$here/chime-half.wav"
    else
        aplay -q -D "$playback" "$here/chime.wav"
    fi
}

# 30 s to leave the room, counted down by chimes that come faster towards the start: gaps of 15, 8, 4, 2 and 1 s.
# Every third chime and the last one play at full volume, the others at half.
countdown() {
    local gaps=(15 8 4 2 1)
    local count=1
    chime
    echo "countdown: leave the room, takes start in 30 s"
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

countdown

start=$(date +%s)
ddev --skip-hooks exec \
    --dir "$code_dir" \
    bin/sdwa5-dsp tune run out1 out2 out1,out2 \
    --rig=laptop \
    --playback="$playback" \
    --device="$playback" \
    --mic-channel=1 \
    --level="$level" \
    --periods="${PERIODS:-3}" \
    --cells="${CELLS:-bose:headset,bose:internal,notebook:headset,notebook:internal}" \
    --seeds="${SEEDS:-1,2,3}" \
    "${floors[@]}" \
    --fan-fifo="$code_dir/var/$(basename "$fifo")" \
    --position="${POSITION:-a3}" \
    --dir="/var/www/html/$archive" \
    --save="${PREFIX:-dev}-{speakers}-{mic}-${POSITION:-a3}-m${level#-}-fan40-{seed}" \
    2>&1 | tee -a "$archive/run-devices.log"
status=${PIPESTATUS[0]}
end=$(date +%s)

chime
chime

journalctl -u thermal-log --since "@$start" --until "@$end" -o short-iso --no-pager > "$archive/thermal-$start.log"
ddev --skip-hooks exec \
    --dir "$code_dir" \
    bin/sdwa5-dsp tune context \
    --thermal="/var/www/html/$archive/thermal-$start.log" \
    --dir="/var/www/html/$archive"
awk -v s="$start" -v e="$end" '$1 >= s && $1 <= e && /ALARM/' "$fan_log"
echo "run exit $status"
exit "$status"
