#!/bin/bash
# run-tests.sh [phpunit args]  -- the repo's PHPUnit suite as www-data (never root, see CLAUDE.md), on a copy of the
# worktree (www-data cannot enter /root) and in a private /tmp (the suite keeps its own slot locks: STREAM_SLOT_DIR, tests/bootstrap.php).
set -e
WT=${SBR_WT:-$(realpath "$(dirname "$0")/../..")}
RUN=${SBR_RUN_DIR:-/var/tmp/sbr/run-wt}
mkdir -p "$RUN" "$RUN.tmp"
rsync -aL --delete --exclude .git --exclude node_modules --exclude .phpunit.cache --exclude data --exclude test-results --exclude bench "$WT"/ "$RUN"/
mkdir -p "$RUN/data"
chown -R www-data:www-data "$RUN" "$RUN.tmp"
export SBR_RUN=$RUN SBR_TMP=$RUN.tmp
exec unshare -m bash -c 'mount --bind "$SBR_TMP" /tmp && chmod 1777 /tmp && cd "$SBR_RUN" && exec runuser -u www-data -- env HOME=/tmp PATH="$PATH" '"$(printf '%q ' "$@" | sed 's/^$/vendor\/bin\/phpunit/')"' --cache-directory=/tmp/phpcache'
