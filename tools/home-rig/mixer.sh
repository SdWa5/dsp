#!/bin/bash
# Usage: tools/home-rig/mixer.sh bose|notebook|all internal|headset   — sets the PCH mixer cell and reads it back
set -eu
SPEAKERS=$1
MIC=$2

amixer -q -c PCH sset Master 87 unmute
if [ "$SPEAKERS" = notebook ]; then
  amixer -q -c PCH sset Headphone mute
else
  amixer -q -c PCH sset Headphone 0dB unmute
fi
if [ "$SPEAKERS" = bose ]; then
  amixer -q -c PCH sset Speaker mute
else
  amixer -q -c PCH sset Speaker 87 unmute
fi

if [ "$MIC" = internal ]; then
  amixer -q -c PCH cset numid=6 0
  amixer -q -c PCH sset 'Internal Mic Boost' 0
  amixer -q -c PCH sset Capture 63 cap
else
  amixer -q -c PCH cset numid=6 2
  amixer -q -c PCH sset 'Front Mic Boost' 3
  amixer -q -c PCH sset Capture 0dB cap
fi

for control in Master Headphone Speaker Capture 'Internal Mic Boost' 'Front Mic Boost'; do
  amixer -c PCH sget "$control" | grep -m1 -E 'Mono:|Front Left:' | sed "s/^/$control: /"
done
amixer -c PCH cget numid=6 | grep ': values'
