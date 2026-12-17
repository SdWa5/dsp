#!/usr/bin/env bash
# Turns take JSON files of `sdwa5-dsp tune take` or `sdwa5-dsp measure` into test fixtures: no audio, local paths
# cut to basenames, tune points rounded to dB 0.01, degrees 0.1 and γ² 0.001. A take's <name>.context.json is copied
# beside it, and the context.md of a measure take's folder (its take log) into the fixture directory.
#
# Usage: tools/take-fixture.sh <fixture dir> <take.json>...
set -euo pipefail

if [ "$#" -lt 2 ]; then
    echo "Usage: $0 <fixture dir> <take.json>..." >&2
    exit 2
fi

fixture_dir="$1"
shift

mkdir -p "$fixture_dir"

# shellcheck disable=SC2016
filter='
def round_to($step): if . == null then null else (. / $step | round) * $step end;
def basename: if type == "string" then sub(".*/"; "") else . end;

if has("shots") then
    .files |= map_values(basename)
    | .playback |= basename
    | .capture |= basename
    | del(.memory_peak)
    | .shots |= map(
        .points |= map([
            (.[0] | round_to(0.001)),
            (.[1] | round_to(0.01)),
            (.[2] | round_to(0.1)),
            (.[3] | round_to(0.001))
        ])
    )
else
    .wav |= basename
end
'

for take in "$@"; do
    # A context file travels with its take below; a glob such as tec*.json also hands it over on its own.
    case "$take" in
        *.context.json) continue ;;
    esac
    target="$fixture_dir/$(basename "$take")"
    jq -c "$filter" "$take" > "$target"
    echo "$target $(stat -c %s "$target") bytes"
    context="${take%.json}.context.json"
    if [ -f "$context" ]; then
        cp "$context" "$fixture_dir/"
        echo "$fixture_dir/$(basename "$context")"
    fi
    log="$(dirname "$take")/context.md"
    if [ -f "$log" ] && [ ! "$log" -ef "$fixture_dir/context.md" ]; then
        cp "$log" "$fixture_dir/context.md"
    fi
done
