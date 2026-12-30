#!/usr/bin/env bash
# Writes every generated docs page again, then the section and figure numbers of all pages. Run it on the host after an
# edit of a page, its data or its generator. The Krampustek page needs NumPy, SciPy and the git-ignored takes of
# 2026-12-19; a checkout without the takes keeps the committed page.
#
# Usage: tools/render-docs.sh
set -euo pipefail

cd "$(dirname "$0")/.."

show_base='files/presets/2026-12-18-hall-tuned'

# The variable keeps ddev's post-exec hook from restarting the device bridge
console() {
    SDWA5_DSP_BRIDGE_RELOAD=1 ddev exec bin/console "$@"
}

console sdwa5-dsp:render-docs
console sdwa5-dsp:speaker-graphs "$show_base" tests/fixtures/hall-2026-12-16 tests/fixtures/krampustek-2026-12-19
console sdwa5-dsp:stack-report "$show_base.bin" "$show_base.dcx.json" --changes=files/presets/2026-12-19-krampustek
console sdwa5-dsp:session-report tests/fixtures/hall-2026-12-16 --show-base="$show_base"
console sdwa5-dsp:session-report \
    tests/fixtures/home-bose \
    tests/fixtures/home-bose-b \
    tests/fixtures/home-laptop-speakers \
    tests/fixtures/home-bose-c \
    tests/fixtures/home-matrix \
    tests/fixtures/home-crossover \
    --out=docs/home-sessions.html

if [ -d files/measurements/2026-12-19-krampustek ]; then
    python3 -I tools/event/krampustek_page.py
else
    echo 'No takes of 2026-12-19 in this checkout: docs/krampustek-sessions.html stays as committed' >&2
fi

console sdwa5-dsp:number-docs
