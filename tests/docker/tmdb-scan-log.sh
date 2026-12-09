#!/usr/bin/env bash
# The admin "Scan TMDB" button starts the worker and shows its log live, the way admin.php's JS
# polls it. The log is over the 5 MB rotation size, so the worker rotates it at start.
# Usage: SHAREBOX_IMAGE=sharebox:smoke bash tests/docker/tmdb-scan-log.sh
set -euo pipefail

IMAGE="${SHAREBOX_IMAGE:-sharebox:smoke}"
PASS="Tmdb-scan-log-test-1"
CNAME="sbtmdblog-$$-$(date +%s)"
WORK="$(mktemp -d)"

fail() { echo "FAIL: $*" >&2; exit 1; }
ok()   { echo "ok: $*"; }
cleanup() { docker rm -fv "$CNAME" >/dev/null 2>&1 || true; rm -rf "$WORK"; }
trap cleanup EXIT

PORT="$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])')"
# No TMDB key: the worker prints one error line and exits, enough to follow the log end to end.
docker run -d --name "$CNAME" -p "127.0.0.1:$PORT:80" -e SHAREBOX_ADMIN_PASS="$PASS" "$IMAGE" >/dev/null \
    || fail "cannot start $IMAGE"
for _ in $(seq 1 90); do
    [ "$(docker inspect -f '{{.State.Health.Status}}' "$CNAME" 2>/dev/null || echo gone)" = healthy ] && break
    sleep 1
done
[ "$(docker inspect -f '{{.State.Health.Status}}' "$CNAME")" = healthy ] || fail "container not healthy within 90 s"

docker exec "$CNAME" sh -c 'head -c 6000000 /dev/zero | tr "\0" "x" > /data/tmdb-worker.log && chown www-data:www-data /data/tmdb-worker.log' \
    || fail "cannot seed a 6 MB tmdb-worker.log"

BASE="http://127.0.0.1:$PORT"
JAR="$WORK/cookies.txt"
headers="$(curl -s -o /dev/null -D - --max-time 10 -c "$JAR" \
    --data-urlencode 'username=admin' --data-urlencode "password=$PASS" "$BASE/share/login.php" || true)"
echo "$headers" | head -1 | grep -q ' 302' || fail "login failed: $(echo "$headers" | head -1)"
csrf="$(curl -s --max-time 10 -b "$JAR" -c "$JAR" "$BASE/share/admin.php" | sed -nE 's/.*<meta name="csrf-token" content="([0-9a-f]+)".*/\1/p' | head -1)"
[ -n "$csrf" ] || fail "no csrf-token meta tag on admin.php"

json() { python3 -I -c 'import json,sys; v=json.loads(sys.argv[1]).get(sys.argv[2]); print(json.dumps(v) if isinstance(v,(list,bool)) else v)' "$1" "$2"; }

# Same steps as launchTmdbScan(): read the current end of the log, start the scan, poll at once with its pid, stop at the first done.
pre="$(curl -s --max-time 10 -b "$JAR" "$BASE/share/admin.php?action=tmdb_scan_log&offset=999999999")"
offset="$(json "$pre" next_offset)"
[ "$offset" -ge 6000000 ] || fail "start offset is $offset, expected the 6 MB log size"
started="$(curl -s --max-time 10 -b "$JAR" -H 'Content-Type: application/json' \
    -d "{\"csrf_token\":\"$csrf\"}" "$BASE/share/admin.php?action=tmdb_scan" || true)"
[ "$(json "$started" ok)" = true ] || fail "tmdb_scan did not start: $started"
pid="$(json "$started" pid)"

shown=""
done_flag=false
for _ in $(seq 1 30); do
    page="$(curl -s --max-time 10 -b "$JAR" "$BASE/share/admin.php?action=tmdb_scan_log&offset=$offset&pid=$pid")"
    shown="$shown$(python3 -I -c 'import json,sys; print("\n".join(json.loads(sys.argv[1])["lines"]))' "$page")"
    offset="$(json "$page" next_offset)"
    done_flag="$(json "$page" "done")"
    [ "$done_flag" = true ] && break
    sleep 1
done
echo "$shown" | grep -q 'TMDB_API_KEY not configured' \
    || fail "the live log never showed the worker's output (done=$done_flag, shown: '${shown:0:200}')"
ok "the live log shows the worker's own output after a rotation"

sizes="$(docker exec "$CNAME" sh -c 'stat -c %s /data/tmdb-worker.log /data/tmdb-worker.log.1')"
[ "$(echo "$sizes" | sed -n 2p)" -ge 6000000 ] || fail "tmdb-worker.log.1 is not the old 6 MB log: $sizes"
[ "$(echo "$sizes" | sed -n 1p)" -lt 1000 ] || fail "tmdb-worker.log was not emptied: $sizes"
ok "the 6 MB log moved to tmdb-worker.log.1, the new run writes into a fresh tmdb-worker.log"

# --- disk too small for the copy: the log is emptied anyway, the disk is not left full ---
docker rm -fv "$CNAME" >/dev/null
docker run -d --name "$CNAME" --tmpfs /data:size=10m -e SHAREBOX_ADMIN_PASS="$PASS" "$IMAGE" >/dev/null \
    || fail "cannot start $IMAGE with a 10 MB /data"
for _ in $(seq 1 90); do
    [ "$(docker inspect -f '{{.State.Health.Status}}' "$CNAME" 2>/dev/null || echo gone)" = healthy ] && break
    sleep 1
done
[ "$(docker inspect -f '{{.State.Health.Status}}' "$CNAME")" = healthy ] || fail "container with a 10 MB /data not healthy within 90 s"
docker exec "$CNAME" sh -c 'head -c 7000000 /dev/zero | tr "\0" "x" > /data/tmdb-worker.log && chown www-data:www-data /data/tmdb-worker.log' \
    || fail "cannot seed a 7 MB tmdb-worker.log in the 10 MB /data"
# Same command as the cron line of the entrypoint.
docker exec -u www-data "$CNAME" sh -c 'php /app/tools/tmdb-worker.php >> /data/tmdb-worker.log 2>&1' || true
state="$(docker exec "$CNAME" sh -c 'df -k /data | awk "NR==2{print \$4}"; stat -c %s /data/tmdb-worker.log; ls /data')"
free_kb="$(echo "$state" | sed -n 1p)"
log_size="$(echo "$state" | sed -n 2p)"
[ "$free_kb" -gt 1000 ] || fail "the data disk was left with ${free_kb} KB free: $(echo "$state" | tr '\n' ' ')"
[ "$log_size" -lt 1000 ] || fail "tmdb-worker.log was not emptied on a disk too small for the copy ($log_size bytes)"
echo "$state" | grep -q 'tmdb-worker.log.copy' && fail "a partial tmdb-worker.log.copy was left behind"
ok "on a disk too small for the copy, the log is emptied and the disk keeps free space"

echo "All TMDB scan log checks passed."
