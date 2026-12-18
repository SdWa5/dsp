#!/usr/bin/env bash
# Hall takes of one box on the VIM3 board: a probe of the horn way, the takes of each way alone and the full box,
# with the DCX2496 mute writes in between, or one take without DCX writes (--single).
#
#   default        takes the sets <name>-hf (low way muted), <name>-lf (high way muted) and <name> (links state)
#                  at -20; refused until <name>-hf-probe.json exists, and the DCX ends in the links state
#   --probe-only   mutes the low way and takes <name>-hf-probe at -30, once; the DCX stays with the low way muted
#   --single       takes the set <name> at -20 without DCX writes, as the Flexy and SKRAM takes
# <output> is an 8x8 output list for `measure` (out5, out5,out6), or "all" for every output as set (stack takes).
#
# Repeats: every set is --repeats takes in a row (default 3), saved as <set>-r1 … <set>-rN, so each DCX mute
# write happens once per way. --repeats 1 needs --reason, which goes into the log. After each set the takes are
# compared per input (the reference input left out): the largest dB spread of the transfer over the bands where
# every take has coherence (gamma^2) >= 0.9, then "set accepted" (<= 1.0 dB) or "set NOT accepted: repeat". A set
# that is not accepted stays on disk and the run goes on; repeat it under a new name. A take whose lag peak
# (`transfer.peak_ratio`) on an input lies more than LAG_OUTLIER_DB below the best take's is left out for that
# input and named: the board's lag search misses on sub takes now and then (7.4 % of sub mic-takes in the hall,
# 2026-12-18; peak 10 to 27 dB against 33 to 42 dB), which collapses that take's coherence (TODO.md, the wizard's
# transfers item). At least two takes must remain.
# Every take that played a box output beyond the ones asked for (an 8x8 link partner) gets a line
# "NOTE: <take> also played <outputs> (linked)" in the agreement block; the verdict does not change.
#
# Guards before anything plays, each a STOP: no take name exists yet, no tuning session is open, the 8x8 dump
# equals $NAMED_8X8, and the DCX is in the links state or differs from it only by the low way muted (read from
# the difference `dcx restore` shows without writing). Every mute write is first shown without --yes: the paths
# `dcx set` lists must be exactly the ones named, so no linked way moves along unseen. After every take the 8x8
# must still equal $NAMED_8X8. Every 8x8 dump and DCX state is saved beside the takes.
#
# Countdown: the editor's countdown settings (Tuning or Auto EQ page) count down once, right before the first take,
# with `sdwa5-dsp:countdown start`, and every open editor page shows the run named <name> until the end, when
# `sdwa5-dsp:countdown end` plays the end chimes if they are on. The takes themselves run with --lead=0
# --no-end-chime. The overlay's Cancel stops the countdown or the running take, which ends the run as a STOP; the
# 8x8 is put back by the measurement and the DCX stays as the last write left it, which the log shows.
#
# Runs on the board, from the notebook (the whole script is read before anything starts):
#   ssh -i ~/.ssh/id_ed25519_vim3 khadas@10.42.0.69 'bash -s' -- <args> < tools/hall/take-ways.sh
#
# Usage: take-ways.sh <name> <output> [--probe-only|--single] [--repeats=3] [--reason=TEXT] [--channels=1,2,3,6]
#                     [--low=out1] [--high=out2] [-- <further measure options, e.g. --cal=2:files/calibration/match-in2.txt>]
# ssh joins the arguments into one remote command line, so a reason with spaces needs inner quotes:
#   --repeats=1 --reason="'board time for one take only'"
# Env:   BOARD_DIR   checkout on the board (default /srv/sdwa5-dsp)
#        TAKE_DIR    take directory below it (default files/measurements/2026-12-16-egitlweg-6-hall)
#        NAMED_8X8   8x8 dump the board must hold (default $TAKE_DIR/8x8-named.bin)
#        LINKS_DCX   DCX state of the links state (default $TAKE_DIR/dcx-links.json)
# Log:   appended to /tmp/<name>.log; this run's part is printed at the end. Exit 1 on a STOP or a failed take.
set -uo pipefail

usage() {
    echo "Usage: take-ways.sh <name> <output> [--probe-only|--single] [--repeats=N] [--reason=TEXT] [--channels=LIST] [--low=outN] [--high=outN] [-- <measure options>]" >&2
    exit 2
}

if [ "$#" -lt 2 ]; then
    usage
fi

name=$1
output=$2
shift 2

mode=takes
channels=1,2,3,6
low_way=out1
high_way=out2
repeats=3
reason=
measure_options=()
rejected_sets=()
counted_down=

while [ "$#" -gt 0 ]; do
    case "$1" in
        --probe-only) mode=probe ;;
        --single) mode=single ;;
        --repeats=*) repeats=${1#--repeats=} ;;
        --reason=*) reason=${1#--reason=} ;;
        --repeats | --reason)
            if [ "$#" -lt 2 ]; then
                usage
            fi
            if [ "$1" = --repeats ]; then
                repeats=$2
            else
                reason=$2
            fi
            shift
            ;;
        --channels=*) channels=${1#--channels=} ;;
        --low=*) low_way=${1#--low=} ;;
        --high=*) high_way=${1#--high=} ;;
        --)
            shift
            measure_options=("$@")
            break
            ;;
        *) usage ;;
    esac
    shift
done

if ! [[ $name =~ ^[a-z0-9][a-z0-9-]*$ ]]; then
    echo "STOP: name must be lower case letters, digits and dashes: $name" >&2
    exit 1
fi
if ! [[ $output =~ ^out[1-8](,out[1-8])*$ || $output == all ]]; then
    echo "STOP: output must be out1 … out8, a comma list of them or all: $output" >&2
    exit 1
fi
if [ "$output" = all ] && [ "$mode" != single ]; then
    echo "STOP: all outputs only with --single, the way takes need one box" >&2
    exit 1
fi
outputs=("$output")
if [ "$output" = all ]; then
    outputs=()
fi
if ! [[ $low_way =~ ^out[1-6]$ && $high_way =~ ^out[1-6]$ && $low_way != "$high_way" ]]; then
    echo "STOP: --low and --high must be two different DCX outputs out1 … out6" >&2
    exit 1
fi
if ! [[ $repeats =~ ^[1-9][0-9]*$ ]]; then
    echo "STOP: --repeats must be a whole number of at least 1: $repeats" >&2
    exit 1
fi
if [ "$repeats" -eq 1 ] && [ "$mode" != probe ] && [ -z "$reason" ]; then
    echo "STOP: --repeats=1 needs --reason=TEXT, every set takes at least 3 repeats otherwise" >&2
    exit 1
fi
if ! [[ $channels =~ ^[0-9]+(,[0-9]+)*$ ]]; then
    echo "STOP: --channels must be a comma list of input numbers: $channels" >&2
    exit 1
fi

board_dir=${BOARD_DIR:-/srv/sdwa5-dsp}
take_dir=${TAKE_DIR:-files/measurements/2026-12-16-egitlweg-6-hall}
named_8x8=${NAMED_8X8:-$take_dir/8x8-named.bin}
links_dcx=${LINKS_DCX:-$take_dir/dcx-links.json}
log=/tmp/$name.log

probe_trim=-30
take_trim=-20

utc() {
    date -u +%H:%M:%S
}

console() {
    sudo -u sdwa5-dsp php bin/sdwa5-dsp "$@"
}

# sha256 of a file only sdwa5-dsp may read
file_sha() {
    sudo sha256sum "$1" | cut -d ' ' -f 1
}

# the sha256 a `dcx state --save` file records
state_sha() {
    sudo -u sdwa5-dsp php -r '
        echo json_decode(file_get_contents($argv[1]), true)["sha256"] ?? "";
    ' "$1"
}

# "path now write" per row of the table that `dcx set` and `dcx restore` print before they write
table_rows() {
    awk '$1 ~ /^(out[1-6]|in[A-Za-z]+|setup)(\.eq[0-9])?\.[a-z0-9_]+$/ { print $1, $2, $3 }'
}

check_8x8() {
    local label=$1
    local live

    console dump "$take_dir/8x8-$label.bin" > /dev/null
    live=$(file_sha "$take_dir/8x8-$label.bin")
    if [ "$live" != "$expected_8x8" ]; then
        echo "STOP: 8x8 differs from $named_8x8 at $label ($live)"
        exit 1
    fi
    echo "8x8 ok at $label"
}

# The DCX differences from the links state, one "path now write" row each, without writing anything.
diff_from_links() {
    console dcx restore "$links_dcx" --no-interaction > "/tmp/$name-dcx-diff.out" 2>&1
    table_rows < "/tmp/$name-dcx-diff.out"
}

# dcx_write <label> <path=value>...: shows the write first and stops unless it lists exactly the named paths,
# then writes, saves the state and prints the mutes of both ways.
dcx_write() {
    local label=$1
    shift
    local named
    local listed

    named=$(printf '%s\n' "$@" | cut -d '=' -f 1 | sort)
    listed=$(console dcx set "$@" --no-interaction 2>&1 | table_rows | cut -d ' ' -f 1 | sort)
    if [ "$listed" != "$named" ]; then
        echo "STOP: dcx set $* would write more or other paths than named, nothing written:"
        echo "$listed"
        exit 1
    fi

    if ! console dcx set "$@" --yes > "/tmp/$label-dcx-set.out" 2>&1; then
        tail -n 5 "/tmp/$label-dcx-set.out"
        echo "STOP: dcx set $* failed, see /tmp/$label-dcx-set.out"
        exit 1
    fi
    tail -n 1 "/tmp/$label-dcx-set.out"
    console dcx state --save="$take_dir/dcx-$label.json" > /dev/null
    mutes "$take_dir/dcx-$label.json"
}

mutes() {
    sudo -u sdwa5-dsp php -r '
        $outputs = json_decode(file_get_contents($argv[1]), true)["values"]["outputs"];
        foreach (array_slice($argv, 2) as $way) {
            echo $way, " mute=", json_encode($outputs[substr($way, 3)]["mute"]), " ";
        }
        echo "\n";
    ' "$1" "$low_way" "$high_way"
}

# require_mutes <state file> <low mute> <high mute>: the read-back must hold these mutes (true or false)
require_mutes() {
    local actual

    actual=$(sudo -u sdwa5-dsp php -r '
        $outputs = json_decode(file_get_contents($argv[1]), true)["values"]["outputs"];
        echo json_encode($outputs[substr($argv[2], 3)]["mute"]), " ", json_encode($outputs[substr($argv[3], 3)]["mute"]);
    ' "$1" "$low_way" "$high_way")
    if [ "$actual" != "$2 $3" ]; then
        echo "STOP: read-back $low_way/$high_way mute is $actual, expected $2 $3"
        exit 1
    fi
}

# The editor's countdown, once before the first take; a refused or cancelled countdown is a STOP
countdown_start() {
    if [ -n "$counted_down" ]; then
        return
    fi
    echo "=== countdown before the first take, $(utc) UTC ==="
    if ! console countdown start --name="$name" > "/tmp/$name-countdown.out" 2>&1; then
        tail -n 5 "/tmp/$name-countdown.out"
        echo "STOP: countdown failed or was cancelled, nothing played"
        exit 1
    fi
    counted_down=1
}

# After the last take or a STOP once the countdown ran: the end chimes if they are on, and the overlay's end
countdown_end() {
    if [ -z "$counted_down" ]; then
        return
    fi
    counted_down=
    console countdown end > "/tmp/$name-countdown-end.out" 2>&1 || tail -n 3 "/tmp/$name-countdown-end.out"
}

measure() {
    local save=$1
    local trim=$2

    countdown_start
    echo "=== take $save at $trim, $(utc) UTC ==="
    console measure "${outputs[@]}" \
        --device=plughw:CARD=UMC1820,DEV=0 \
        --channels="$channels" \
        --reference=6 \
        --reference-output=out7 \
        --trim="$trim" \
        --dir="$take_dir" \
        --save="$save" \
        --lead=0 \
        --no-end-chime \
        "${measure_options[@]}" \
        > "/tmp/$save-measure.out" 2>&1
    local status=$?
    echo "measure exit $status, $(utc) UTC"
    grep -E '^ +(125Hz|250Hz|500Hz|1kHz|2kHz|4kHz|8kHz|10kHz|16kHz) ' "/tmp/$save-measure.out"
    grep -i -E 'clip|warning|error' "/tmp/$save-measure.out" | head -n 4
    if [ "$status" -ne 0 ]; then
        echo "STOP: measure $save failed, see /tmp/$save-measure.out"
        exit 1
    fi
    check_8x8 "after-$save"
}

# How far a take's lag peak may lie below the best take's on the same input before it is left out (dB); see the
# header. Good sub repeats lay within 3.6 dB of each other in the hall, missed ones 11.7 dB or more below.
LAG_OUTLIER_DB=6

# Reads the takes of one set (slurped) and prints one line per input, then the verdict; see the header.
# shellcheck disable=SC2016 # jq variables, not shell ones
agreement_jq='
    . as $set
    | length as $count
    | ($set[0].reference_input | tostring) as $reference
    | [ $set[0].channels | keys[] | select(. != $reference) ]
    | map(
        . as $input
        | [ $set[] | .channels[$input].transfer.peak_ratio // null ] as $ratios
        | ([ $ratios[] | select(. != null) ] | max) as $best
        | [ range(0; $count) | select($best == null or $ratios[.] == null or $ratios[.] >= $best - $outlier_db) ] as $kept
        | [ range(0; $count) | . as $i | select($kept | index($i) | not) ] as $dropped
        | (if ($dropped | length) == 0 then ""
           else " (left out, lag peak more than \($outlier_db) dB below the best \($best): "
                + ([ $dropped[] | "r\(. + 1) at \($ratios[.])" ] | join(", ")) + ")"
           end) as $note
        | [ $kept[] | $set[.] | .channels[$input].transfer.bands // [] ] as $runs
        | [ $runs[0][].label as $label
            | [ $runs[] | (map(select(.label == $label)) | .[0]) // {} ] as $row
            | select(all($row[]; (.coherence // 0) >= 0.9 and .db != null))
            | { label: $label, spread: (([$row[].db] | max) - ([$row[].db] | min)) } ] as $bands
        | if ($kept | length) < 2 then
            { ok: false, text: "in\($input): fewer than 2 takes with a clear lag peak\($note)" }
          elif ($bands | length) == 0 then
            { ok: false, text: "in\($input): no band with gamma^2 >= 0.9 in all \($kept | length) takes\($note)" }
          else
            ($bands | max_by(.spread)) as $worst
            | ($worst.spread * 100 | round / 100) as $spread
            | { ok: ($spread <= 1.0),
                text: "in\($input): max \($spread) dB at \($worst.label) over \($bands | length) bands with gamma^2 >= 0.9 in \($kept | length) takes\($note)" }
          end
      )
    | if length == 0 then
        "  no input to compare", "set NOT accepted: repeat"
      else
        (.[] | "  " + .text),
        (if all(.[]; .ok) then "set accepted" else "set NOT accepted: repeat" end)
      end
'

json_read() {
    sudo -u sdwa5-dsp jq "$@"
}

# extra_outputs <take>: the box outputs the take played beyond the ones asked for (Out7, the reference, left
# out), comma-separated; empty for "all". The 8x8 plays a linked partner along, as Out6 with Out5 since 2026-12-17.
extra_outputs() {
    local take=$1

    if [ "$output" = all ]; then
        return
    fi
    # shellcheck disable=SC2016 # jq variables, not shell ones
    json_read --raw-output --arg asked "$output" '
        ($asked | split(",") | map("O" + .[1:])) as $wanted
        | [ .played[]? | select(. != "Out7") ] - $wanted
        | join(", ")
    ' "$take_dir/$take.json"
}

# agreement <set> <take>...: compares the takes of one set and remembers a set that is not accepted
agreement() {
    local set=$1
    shift
    local files=()
    local take
    local result
    local extra

    echo "=== agreement of $set: $* ==="
    for take in "$@"; do
        extra=$(extra_outputs "$take")
        if [ -n "$extra" ]; then
            echo "NOTE: $take also played $extra (linked)"
        fi
    done
    if [ "$#" -lt 2 ]; then
        echo "one take, not compared; reason: $reason"
        return
    fi
    for take in "$@"; do
        files+=("$take_dir/$take.json")
    done
    if ! result=$(json_read --slurp --raw-output --argjson outlier_db "$LAG_OUTLIER_DB" "$agreement_jq" "${files[@]}"); then
        result="set NOT accepted: repeat (the takes could not be compared)"
    fi
    echo "$result"
    if [ "$(tail -n 1 <<< "$result")" != "set accepted" ]; then
        rejected_sets+=("$set")
    fi
}

# repeat_names <set>...: <set>-r1 … <set>-rN of each set, one per line
repeat_names() {
    local set
    local index

    for set in "$@"; do
        for ((index = 1; index <= repeats; index++)); do
            echo "$set-r$index"
        done
    done
}

# take_set <set> <trim>: the repeats of one set in a row, then their agreement
take_set() {
    local set=$1
    local trim=$2
    local takes
    local take

    mapfile -t takes < <(repeat_names "$set")
    for take in "${takes[@]}"; do
        measure "$take" "$trim"
    done
    agreement "$set" "${takes[@]}"
}

verdicts() {
    if [ "${#rejected_sets[@]}" -eq 0 ]; then
        echo "all sets accepted"
        return
    fi
    echo "sets NOT accepted, repeat them under a new name: ${rejected_sets[*]}"
}

guards() {
    local save

    echo "=== $name: $mode on $output, channels $channels, $(utc) UTC ==="
    if [ "$mode" != probe ]; then
        echo "repeats per set: $repeats${reason:+; reason: $reason}"
    fi
    for save in "$@"; do
        if sudo test -e "$take_dir/$save.json"; then
            echo "STOP: $take_dir/$save.json exists, nothing played"
            exit 1
        fi
    done
    if console tune status 2>&1 | grep -q '"id"'; then
        echo "STOP: a tuning session is open, nothing played"
        exit 1
    fi
    if ! sudo test -f "$named_8x8"; then
        echo "STOP: no $named_8x8, nothing played"
        exit 1
    fi
    expected_8x8=$(file_sha "$named_8x8")
    check_8x8 "before-$1"
}

# links or low: the DCX state before the writes, stops on anything else
dcx_start() {
    local rows

    if ! sudo test -f "$links_dcx"; then
        echo "STOP: no $links_dcx, nothing played"
        exit 1
    fi
    console dcx state --save="$take_dir/dcx-before-$1.json" > /dev/null
    if [ "$(state_sha "$take_dir/dcx-before-$1.json")" = "$(state_sha "$links_dcx")" ]; then
        echo "DCX ok: links state"
        dcx_from=links
        return
    fi
    rows=$(diff_from_links)
    if [ "$rows" = "$low_way.mute true false" ]; then
        echo "DCX ok: links state with $low_way muted"
        dcx_from=low
        return
    fi
    echo "STOP: DCX is neither the links state nor it with $low_way muted, nothing played. Differences:"
    echo "$rows"
    tail -n 5 "/tmp/$name-dcx-diff.out"
    exit 1
}

run_probe() {
    guards "$name-hf-probe"
    dcx_start "$name-hf-probe"
    if [ "$dcx_from" = links ]; then
        echo "=== DCX: $low_way muted ==="
        dcx_write "$name-hf-probe" "$low_way.mute=on"
    else
        console dcx state --save="$take_dir/dcx-$name-hf-probe.json" > /dev/null
    fi
    require_mutes "$take_dir/dcx-$name-hf-probe.json" true false
    measure "$name-hf-probe" "$probe_trim"
    echo "=== probe done $(utc) UTC; DCX stays with $low_way muted ==="
}

run_takes() {
    if ! sudo test -e "$take_dir/$name-hf-probe.json"; then
        echo "STOP: no $name-hf-probe.json, run --probe-only first"
        exit 1
    fi
    local takes
    mapfile -t takes < <(repeat_names "$name-hf" "$name-lf" "$name")
    guards "${takes[@]}"
    dcx_start "$name-takes"
    if [ "$dcx_from" = links ]; then
        echo "=== DCX: $low_way muted ==="
        dcx_write "$name-hf" "$low_way.mute=on"
    else
        console dcx state --save="$take_dir/dcx-$name-hf.json" > /dev/null
    fi
    require_mutes "$take_dir/dcx-$name-hf.json" true false
    take_set "$name-hf" "$take_trim"

    echo "=== DCX: $low_way open, $high_way muted ==="
    dcx_write "$name-lf" "$low_way.mute=off" "$high_way.mute=on"
    require_mutes "$take_dir/dcx-$name-lf.json" false true
    take_set "$name-lf" "$take_trim"

    echo "=== DCX: $high_way open, back to the links state ==="
    dcx_write "$name-full" "$high_way.mute=off"
    local full_sha
    full_sha=$(state_sha "$take_dir/dcx-$name-full.json")
    if [ "$full_sha" != "$(state_sha "$links_dcx")" ]; then
        echo "STOP: DCX is not back in the links state ($full_sha)"
        exit 1
    fi
    echo "DCX equals the links state ${full_sha:0:8}"
    take_set "$name" "$take_trim"
    echo "=== takes done $(utc) UTC ==="
    verdicts
}

run_single() {
    local takes
    mapfile -t takes < <(repeat_names "$name")
    guards "${takes[@]}"
    console dcx state --save="$take_dir/dcx-before-$name.json" > /dev/null
    echo "DCX sha256 $(state_sha "$take_dir/dcx-before-$name.json"), links $(state_sha "$links_dcx" 2> /dev/null) (not written)"
    take_set "$name" "$take_trim"
    echo "=== single done $(utc) UTC ==="
    verdicts
}

run() {
    trap '' PIPE
    trap countdown_end EXIT
    exec < /dev/null >> "$log" 2>&1
    if ! cd "$board_dir"; then
        echo "STOP: no $board_dir"
        exit 1
    fi
    case "$mode" in
        probe) run_probe ;;
        takes) run_takes ;;
        single) run_single ;;
    esac
}

main() {
    local start
    local status

    start=$(stat -c %s "$log" 2> /dev/null || echo 0)
    ( run )
    status=$?
    tail -c +"$((start + 1))" "$log"
    exit "$status"
}

# Sourced, as by the agreement test of the README: definitions only, nothing runs.
if (return 0 2> /dev/null); then
    return 0
fi

main
