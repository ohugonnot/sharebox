#!/usr/bin/env bash
# A media folder closed to others (mode 750) must stay readable through its group,
# also when that group id already exists in the image (100 users, 101 nginx).
# Usage: SHAREBOX_IMAGE=sharebox:smoke bash tests/docker/media-group.sh
set -euo pipefail

IMAGE="${SHAREBOX_IMAGE:-sharebox:smoke}"
HELPER_IMAGE="${HELPER_IMAGE:-alpine:3}"
PASS="Media-group-test-1"
SUFFIX="$$-$(date +%s)"
CNAME=""
WORK=""

fail() { echo "FAIL: $*" >&2; exit 1; }
ok()   { echo "ok: $*"; }

# The media folder ends up owned by 1000:<gid> mode 750, so only a container can remove it.
cleanup() {
    if [ -n "$CNAME" ]; then docker rm -fv "$CNAME" >/dev/null 2>&1 || true; fi
    if [ -n "$WORK" ] && [ -d "$WORK" ]; then
        docker run --rm -v "$WORK:/w" "$HELPER_IMAGE" rm -rf /w/media >/dev/null 2>&1 || true
        rm -rf "$WORK"
    fi
}
trap cleanup EXIT

check_gid() {
    local gid="$1"
    WORK="$(mktemp -d)"
    mkdir "$WORK/media"
    # Reference copy outside media: the runner may not read media once it is 1000:<gid> mode 750.
    head -c 4096 /dev/urandom > "$WORK/expected.mp4"
    cp "$WORK/expected.mp4" "$WORK/media/test.mp4"
    docker run --rm -v "$WORK:/w" "$HELPER_IMAGE" sh -c \
        "chown -R 1000:$gid /w/media && chmod 750 /w/media && chmod 640 /w/media/test.mp4" \
        || fail "cannot chown the media folder to 1000:$gid with $HELPER_IMAGE"

    CNAME="sbmediagid-$gid-$SUFFIX"
    local port
    port="$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])')"
    docker run -d --name "$CNAME" -p "127.0.0.1:$port:80" -e SHAREBOX_ADMIN_PASS="$PASS" \
        -v "$WORK/media:/media:ro" "$IMAGE" >/dev/null || fail "cannot start $IMAGE"

    local healthy=0 status
    for _ in $(seq 1 90); do
        status="$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}nohealthcheck{{end}}' "$CNAME" 2>/dev/null || echo gone)"
        [ "$status" = healthy ] && { healthy=1; break; }
        [ "$(docker inspect -f '{{.State.Running}}' "$CNAME" 2>/dev/null || echo false)" = true ] || break
        sleep 1
    done
    if [ "$healthy" != 1 ]; then
        docker logs "$CNAME" 2>&1 | tail -30 >&2
        fail "gid $gid: container not healthy within 90 s"
    fi

    local base="http://127.0.0.1:$port" jar="$WORK/cookies.txt" headers csrf created url code
    headers="$(curl -s -o /dev/null -D - --max-time 10 -c "$jar" \
        --data-urlencode 'username=admin' --data-urlencode "password=$PASS" "$base/share/login.php" || true)"
    echo "$headers" | head -1 | grep -q ' 302' || fail "gid $gid: login failed: $(echo "$headers" | head -1)"
    csrf="$(curl -s --max-time 10 -b "$jar" -c "$jar" "$base/share/" | sed -nE 's/.*<meta name="csrf-token" content="([0-9a-f]+)".*/\1/p' | head -1)"
    [ -n "$csrf" ] || fail "gid $gid: no csrf-token meta tag on /share/ after login"
    created="$(curl -s --max-time 10 -b "$jar" -H 'Content-Type: application/json' \
        -d "{\"path\":\"test.mp4\",\"csrf_token\":\"$csrf\"}" "$base/share/ctrl.php?cmd=create" || true)"
    url="$(python3 -I -c 'import json,sys; print(json.loads(sys.argv[1]).get("url",""))' "$created" 2>/dev/null || true)"
    if [ -z "$url" ]; then
        docker exec "$CNAME" id www-data >&2 || true
        fail "gid $gid: share creation returned no url: $created"
    fi
    code="$(curl -s --max-time 20 -o "$WORK/downloaded.mp4" -w '%{http_code}' "$base$url" || true)"
    [ "$code" = 200 ] || fail "gid $gid: anonymous GET $url returned $code, expected 200"
    cmp -s "$WORK/expected.mp4" "$WORK/downloaded.mp4" || fail "gid $gid: downloaded bytes differ from the media file"
    ok "media folder 1000:$gid mode 750: share link downloads the same bytes"

    cleanup
    CNAME=""
    WORK=""
}

# 100 and 101 already exist in the Alpine image; 1234 does not.
for gid in 100 101 1234; do
    check_gid "$gid"
done

echo "All media group checks passed."
