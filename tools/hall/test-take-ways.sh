#!/usr/bin/env bash
# Tests of take-ways.sh that need no board: the repeat names, the option guards and the agreement of a set,
# on synthetic takes in a temporary directory. Needs jq. Run from the repository root:
#   tools/hall/test-take-ways.sh
set -uo pipefail

script=tools/hall/take-ways.sh
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
failures=0

# expect <label> <expected substring> <actual output>
expect() {
    if [[ $3 == *"$2"* ]]; then
        echo "ok   $1"
        return
    fi
    echo "FAIL $1: expected '$2' in:"
    echo "$3"
    failures=$((failures + 1))
}

# take <file> <in2 db at 1kHz> <in2 db at 2.5kHz>: input 2 holds two bands, 1 kHz coherent, 2.5 kHz not
take() {
    jq -n --argjson coherent "$2" --argjson noisy "$3" '{
        reference_input: 6,
        channels: {
            "2": { transfer: { bands: [
                { label: "1kHz", db: $coherent, coherence: 0.97 },
                { label: "2.5kHz", db: $noisy, coherence: 0.78 }
            ] } },
            "6": { transfer: null }
        }
    }' > "$1"
}

# lag_take <file> <in2 db at 1kHz> <coherence> <lag peak ratio>: input 2 with one band and the peak of its lag search
lag_take() {
    jq -n --argjson db "$2" --argjson coherence "$3" --argjson ratio "$4" '{
        reference_input: 6,
        channels: {
            "2": { transfer: { peak_ratio: $ratio, bands: [
                { label: "1kHz", db: $db, coherence: $coherence }
            ] } },
            "6": { transfer: null }
        }
    }' > "$1"
}

# agreement_of <set>: the agreement output of <set>-r1 … -r3 in $work
agreement_of() {
    bash -c '
        source "$1" test out5 --single
        json_read() {
            jq "$@"
        }
        take_dir=$2
        agreement "$3" "$3-r1" "$3-r2" "$3-r3"
        verdicts
    ' test-shell "$script" "$work" "$1"
}

# parse <args>...: what the option parser makes of the arguments, or its STOP
parse() {
    bash -c '
        source "$1" "${@:2}"
        echo "repeats=$repeats reason=[$reason]"
        repeat_names "$name"
    ' test-shell "$script" "$@" 2>&1
}

# countdown_calls: the console calls of two takes and two end calls, with console and check_8x8 stubbed; the
# script's own outputs under /tmp/ttest-countdown-* are removed afterwards
countdown_calls() {
    bash -c '
        source "$1" ttest-countdown out5 --single
        calls_file=$2/calls
        console() {
            echo "console $*" >> "$calls_file"
        }
        check_8x8() {
            :
        }
        measure ttest-countdown-r1 -20 > /dev/null
        measure ttest-countdown-r2 -20 > /dev/null
        countdown_end
        countdown_end
    ' test-shell "$script" "$work" > /dev/null 2>&1
    rm -f /tmp/ttest-countdown-*
    cat "$work/calls"
}

take "$work/same-r1.json" 0.5 3
take "$work/same-r2.json" 0.9 3
take "$work/same-r3.json" 1.4 3
expect "spread of 0.9 dB is accepted" "in2: max 0.9 dB at 1kHz over 1 bands" "$(agreement_of same)"
expect "accepted set is reported" "all sets accepted" "$(agreement_of same)"

take "$work/loud-r1.json" 0 0
take "$work/loud-r2.json" 2 0
take "$work/loud-r3.json" 0 0
expect "2 dB in a coherent band is not accepted" "set NOT accepted: repeat" "$(agreement_of loud)"
expect "rejected set is listed" "repeat them under a new name: loud" "$(agreement_of loud)"

take "$work/noisy-r1.json" 0 0
take "$work/noisy-r2.json" 0 2
take "$work/noisy-r3.json" 0 0
expect "2 dB in a band below gamma^2 0.9 is left out" "set accepted" "$(agreement_of noisy)"

lag_take "$work/missed-r1.json" 5 0.1 12.4
lag_take "$work/missed-r2.json" 0 0.97 41.9
lag_take "$work/missed-r3.json" 0.2 0.97 38.3
expect "a take with a weak lag peak is left out" "set accepted" "$(agreement_of missed)"
expect "the left-out take is named" "r1 at 12.4" "$(agreement_of missed)"
expect "the rest is compared" "in 2 takes" "$(agreement_of missed)"

lag_take "$work/twice-r1.json" 0 0.97 12
lag_take "$work/twice-r2.json" 0 0.97 15
lag_take "$work/twice-r3.json" 0 0.97 40
expect "two weak lag peaks leave too few takes" "fewer than 2 takes with a clear lag peak" "$(agreement_of twice)"
expect "too few takes are not accepted" "set NOT accepted: repeat" "$(agreement_of twice)"

lag_take "$work/close-r1.json" 0 0.97 40
lag_take "$work/close-r2.json" 2 0.97 35
lag_take "$work/close-r3.json" 0 0.97 38
expect "peaks within 6 dB keep every take" "in 3 takes" "$(agreement_of close)"
expect "a kept take that disagrees is not accepted" "set NOT accepted: repeat" "$(agreement_of close)"

take "$work/linked-r1.json" 0 0
take "$work/linked-r2.json" 0 0
take "$work/linked-r3.json" 0 0
for repeat in 1 2 3; do
    jq '.played = ["Out5", "Out6", "Out7"]' "$work/linked-r$repeat.json" > "$work/played.json"
    mv "$work/played.json" "$work/linked-r$repeat.json"
done
jq '.played = ["Out5", "Out7"]' "$work/same-r1.json" > "$work/played.json"
mv "$work/played.json" "$work/same-r1.json"
expect "a linked partner is named" "NOTE: linked-r1 also played Out6 (linked)" "$(agreement_of linked)"
expect "every take is named" "NOTE: linked-r3 also played Out6 (linked)" "$(agreement_of linked)"
expect "the note does not change the verdict" "set accepted" "$(agreement_of linked)"
expect "only the asked output: no note" "0" "$(grep -c NOTE <<< "$(agreement_of same)")"

expect "three repeats by default" "test-r3" "$(parse test out5 --single)"
expect "repeats 1 needs a reason" "STOP: --repeats=1 needs --reason" "$(parse test out5 --single --repeats 1)"
expect "reason is kept" "repeats=1 reason=[board time]" "$(parse test out5 --single --repeats=1 --reason "board time")"
expect "repeats 0 is refused" "STOP: --repeats must be" "$(parse test out5 --single --repeats 0)"

calls=$(countdown_calls)
expect "the countdown runs once, before the first take" "console countdown start --name=ttest-countdown" "$(head -n 1 <<< "$calls")"
expect "only one countdown" "1" "$(grep -c 'countdown start' <<< "$calls")"
expect "the takes run without their own countdown" "--lead=0 --no-end-chime" "$(grep -m 1 'console measure' <<< "$calls")"
expect "one end call after the takes" "console countdown end" "$(tail -n 1 <<< "$calls")"
expect "only one end call" "1" "$(grep -c 'countdown end' <<< "$calls")"

if [ "$failures" -gt 0 ]; then
    echo "$failures failed"
    exit 1
fi
echo "all passed"
