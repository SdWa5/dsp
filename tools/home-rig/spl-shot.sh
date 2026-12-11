#!/usr/bin/env bash
# Screenshot of the dB app on the Redmi into <file>.
#
# Usage: tools/home-rig/spl-shot.sh <file.png>
# Env:   REDMI_SERIAL (default 920869fa)
set -euo pipefail

adb -s "${REDMI_SERIAL:-920869fa}" exec-out screencap -p > "$1"
