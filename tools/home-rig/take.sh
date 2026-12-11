#!/usr/bin/env bash
# One laptop-rig take into the archive; prints the exit status, then per shot: label, mean |H| and γ² at
# 1-4 kHz, γ² at 4-8 kHz, .transfer.aligned and the SNR near 1 kHz.
#
# Usage: tools/home-rig/take.sh <name> <playback> <level dBFS> <shot>...
# Env:   ARCHIVE   archive directory below the main checkout (default files/measurements/home-rig)
#        CODE_DIR  container path of the checkout whose code runs (default /var/www/html, the main checkout)
#        PERIODS, SEED, MAP  passed to tune take
set -uo pipefail

if [ "$#" -lt 4 ]; then
    echo "Usage: $0 <name> <playback> <level dBFS> <shot>..." >&2
    exit 2
fi

main=$(git -C "$(dirname "$0")" worktree list --porcelain | sed -n '1s/^worktree //p')
archive=${ARCHIVE:-files/measurements/home-rig}
code_dir=${CODE_DIR:-/var/www/html}
name=$1
playback=$2
level=$3
shift 3

cd "$main" || exit 2
mkdir -p "$archive"

# A worktree without the bridge socket plays nothing (2026-12-11, three takes lost)
if ! ddev --skip-hooks exec test -S "$code_dir/var/bridge.sock"; then
    echo "No bridge socket at $code_dir/var/bridge.sock. In a worktree: ln -s /var/www/html/var/bridge.sock var/bridge.sock" >&2
    exit 3
fi

ddev --skip-hooks exec \
    --dir "$code_dir" \
    bin/sdwa5-dsp tune take "$@" \
    --rig=laptop \
    --playback="$playback" \
    --device=plughw:CARD=PCH,DEV=0 \
    --mic-channel=1 \
    --level="$level" \
    ${MAP:+--map="$MAP"} \
    --periods="${PERIODS:-3}" \
    --seed="${SEED:-1}" \
    --dir="/var/www/html/$archive" \
    --save="$name" \
    > "$archive/$name.log" 2>&1
status=$?
echo "$name exit $status"
if [ "$status" -ne 0 ]; then
    tail -5 "$archive/$name.log"
    exit "$status"
fi

jq -r '
  def band(lo; hi; i): [.points[] | select(.[0] >= lo and .[0] <= hi) | .[i]] | add / length;
  .shots[]
  | [
      .label,
      "H \(band(1000; 4000; 1) * 10 | round / 10) dB",
      "γ² \(band(1000; 4000; 3) * 100 | round / 100)",
      "γ²hi \(band(4000; 8000; 3) * 100 | round / 100)",
      "al \(.transfer.aligned)",
      "snr1k \([.snr[] | select(.hz > 900 and .hz < 1100) | .db][0])"
    ]
  | join("  ")
' "$archive/$name.json"
