#!/usr/bin/env bash
# Turns take JSON files of `sdwa5-dsp tune take` into test fixtures: no audio, local paths cut to basenames,
# points rounded to dB 0.01, degrees 0.1 and γ² 0.001. A take's <name>.context.json is copied beside it.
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
'

for take in "$@"; do
    target="$fixture_dir/$(basename "$take")"
    jq -c "$filter" "$take" > "$target"
    echo "$target $(stat -c %s "$target") bytes"
    context="${take%.json}.context.json"
    if [ -f "$context" ]; then
        cp "$context" "$fixture_dir/"
        echo "$fixture_dir/$(basename "$context")"
    fi
done
