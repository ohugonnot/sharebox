#!/bin/bash
# serve-local.sh CODE_ROOT PORT WORKDIR [SYN_DIR]  -- foreground; WORKDIR and SYN_DIR must NOT be under /tmp.
# Private mount namespace: /tmp is a private directory, so the code that locks
# /tmp/sharebox_stream_slot_N.lock never touches the members' slots of the real site.
set -e
ROOT=$(realpath "$1"); PORT=$2; WORK=$3; SYN=${4:-}
mkdir -p "$WORK/privtmp"
export PHP_CLI_SERVER_WORKERS=${SBR_WORKERS:-6}
export SBR_ROOT=$ROOT SBR_WORK=$WORK SBR_SYN=$SYN SBR_ROUTER="$(dirname "$(realpath "$0")")/router.php" SBR_PORT=$PORT
exec unshare -m bash -c 'mount --bind "$SBR_WORK/privtmp" /tmp && exec php -d display_errors=0 -S 127.0.0.1:$SBR_PORT "$SBR_ROUTER"'
