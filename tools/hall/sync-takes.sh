#!/usr/bin/env bash
# Copies hall takes from the VIM3 board into the git-ignored take directory of the main checkout: only the files
# whose name matches the pattern and that are missing here, as one tar pipe, never overwriting a file. Afterwards
# every matching file is compared by sha256 on both sides; a difference is a STOP.
#
# Usage: tools/hall/sync-takes.sh <grep -E pattern>      e.g. tools/hall/sync-takes.sh '^tec-4'
# Env:   BOARD      ssh target (default khadas@10.42.0.69)
#        SSH_KEY    key for the board (default ~/.ssh/id_ed25519_vim3)
#        BOARD_DIR  checkout on the board (default /srv/sdwa5-dsp)
#        TAKE_DIR   take directory below both checkouts (default files/measurements/2026-12-16-egitlweg-6-hall)
set -uo pipefail

if [ "$#" -ne 1 ]; then
    echo "Usage: $0 <grep -E pattern>" >&2
    exit 2
fi

pattern=$1
board=${BOARD:-khadas@10.42.0.69}
ssh_key=${SSH_KEY:-$HOME/.ssh/id_ed25519_vim3}
board_dir=${BOARD_DIR:-/srv/sdwa5-dsp}
take_dir=${TAKE_DIR:-files/measurements/2026-12-16-egitlweg-6-hall}

main_checkout=$(git -C "$(dirname "$0")" worktree list --porcelain | sed -n '1s/^worktree //p')
local_dir=$main_checkout/$take_dir
remote_dir=$board_dir/$take_dir

board_ssh() {
    ssh -T \
        -o BatchMode=yes \
        -o ConnectTimeout=15 \
        -i "$ssh_key" \
        "$board" \
        "$@"
}

if ! mkdir -p "$local_dir"; then
    echo "STOP: cannot create $local_dir" >&2
    exit 1
fi
cd "$local_dir" || exit 1

if ! remote_list=$(board_ssh "ls -1 $remote_dir"); then
    echo "STOP: cannot list $board:$remote_dir" >&2
    exit 1
fi

matching=$(printf '%s\n' "$remote_list" | grep -E -- "$pattern")
if [ -z "$matching" ]; then
    echo "STOP: no file on the board matches $pattern" >&2
    exit 1
fi

# The names go into a remote command line unquoted, so only plain take names pass.
if printf '%s\n' "$matching" | grep -q -v -E '^[A-Za-z0-9._-]+$'; then
    echo "STOP: a matching name holds other characters than letters, digits, dot, dash and underscore:" >&2
    printf '%s\n' "$matching" | grep -v -E '^[A-Za-z0-9._-]+$' >&2
    exit 1
fi

missing=()
while IFS= read -r file; do
    if [ ! -e "$file" ]; then
        missing+=("$file")
    fi
done <<< "$matching"

echo "matching: $(printf '%s\n' "$matching" | wc -l) files, to copy: ${#missing[@]}"

if [ "${#missing[@]}" -gt 0 ]; then
    board_ssh "cd $remote_dir && sudo -u sdwa5-dsp tar -cf - ${missing[*]}" \
        | tar -xf - --no-same-owner --keep-old-files
    copy_status=("${PIPESTATUS[@]}")
    echo "copy exit: ssh/tar ${copy_status[0]}, local tar ${copy_status[1]}"
    if [ "${copy_status[0]}" -ne 0 ] || [ "${copy_status[1]}" -ne 0 ]; then
        echo "STOP: copy failed" >&2
        exit 1
    fi
fi

# shellcheck disable=SC2086 # the names are checked above and meant to split
remote_sums=$(board_ssh "cd $remote_dir && sudo -u sdwa5-dsp sha256sum $(printf '%s ' $matching)")
local_sums=$(printf '%s\n' "$matching" | xargs sha256sum)

if [ "$remote_sums" != "$local_sums" ]; then
    echo "STOP: sha256 differs between board and notebook:" >&2
    diff <(printf '%s\n' "$remote_sums") <(printf '%s\n' "$local_sums") >&2
    exit 1
fi
echo "sha256 equal on both sides for $(printf '%s\n' "$matching" | wc -l) files in $local_dir"
