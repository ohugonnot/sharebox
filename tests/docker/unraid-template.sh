#!/usr/bin/env bash
# Checks the Unraid template (templates/sharebox.xml) against the code and a real container.
# Usage: SHAREBOX_IMAGE=sharebox:smoke bash tests/docker/unraid-template.sh
set -euo pipefail

IMAGE="${SHAREBOX_IMAGE:-sharebox:smoke}"
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TEMPLATE="$REPO/templates/sharebox.xml"
PROFILE="$REPO/ca_profile.xml"
RAW_PREFIX="https://raw.githubusercontent.com/ohugonnot/sharebox/master/"
HELPER_IMAGE="${HELPER_IMAGE:-alpine:3}"
SUFFIX="$$-$(date +%s)"
CNAME="sbunraid-$SUFFIX"
WORK=""

fail() { echo "FAIL: $*" >&2; exit 1; }
ok()   { echo "ok: $*"; }

# Host folders are owned by 99:100 mode 750, so only a container can remove them.
cleanup() {
    docker rm -f "$CNAME" >/dev/null 2>&1 || true
    if [ -n "$WORK" ] && [ -d "$WORK" ]; then
        docker run --rm -v "$WORK:/w" "$HELPER_IMAGE" sh -c 'rm -rf /w/data /w/media' >/dev/null 2>&1 || true
        rm -rf "$WORK"
    fi
}
trap cleanup EXIT

# --- a: both XML files parse, their links point to files of the repo, no em dash ---
[ -f "$TEMPLATE" ] || fail "templates/sharebox.xml is missing"
[ -f "$PROFILE" ] || fail "ca_profile.xml is missing"

python3 -I - "$REPO" "$TEMPLATE" "$PROFILE" "$RAW_PREFIX" <<'PY' || fail "template or profile is invalid (see above)"
import os, sys
import xml.etree.ElementTree as ET

repo, template_path, profile_path, raw_prefix = sys.argv[1:5]
template = ET.parse(template_path).getroot()
profile = ET.parse(profile_path).getroot()
errors = []

if template.tag != "Container" or template.get("version") != "2":
    errors.append("template root must be <Container version=\"2\">")
if profile.tag != "CommunityApplications":
    errors.append("profile root must be <CommunityApplications>")
if not (profile.findtext("Profile") or "").strip():
    errors.append("profile has an empty <Profile>")
for tag in ("Name", "Repository", "WebUI", "Support", "Project", "Overview", "Category"):
    if not (template.findtext(tag) or "").strip():
        errors.append("template has no <%s>" % tag)

links = [(t, template.findtext(t)) for t in ("Icon", "TemplateURL", "Screenshot")]
links.append(("profile Icon", profile.findtext("Icon")))
for label, url in links:
    url = (url or "").strip()
    if not url.startswith(raw_prefix):
        errors.append("%s must start with %s (got %r)" % (label, raw_prefix, url))
    elif not os.path.isfile(os.path.join(repo, url[len(raw_prefix):])):
        errors.append("%s points to %s, not in the repo" % (label, url[len(raw_prefix):]))

for message in errors:
    print("FAIL: " + message, file=sys.stderr)
sys.exit(1 if errors else 0)
PY
ok "template and profile parse, their links point to files of the repo"

if grep -q '—' "$TEMPLATE" "$PROFILE"; then fail "em dash found in the template or the profile"; fi
ok "no em dash"

# --- b: drift against the image sources ---
# One line per <Config>: type|target|value|mode. Unraid fills its form from the element text,
# and Default only serves to reset a field: the two must agree.
CONFIGS="$(python3 -I - "$TEMPLATE" <<'PY'
import sys
import xml.etree.ElementTree as ET
for c in ET.parse(sys.argv[1]).getroot().iter("Config"):
    value = c.text or ""
    if value != c.get("Default", ""):
        sys.exit("FAIL: %s has %r as value but %r as Default" % (c.get("Target"), value, c.get("Default", "")))
    print("|".join((c.get("Type", ""), c.get("Target", ""), value, c.get("Mode", ""))))
PY
)" || fail "template values and defaults differ (see above)"
[ -n "$CONFIGS" ] || fail "template has no <Config> entry"

expose_port="$(sed -nE 's/^EXPOSE +([0-9]+).*/\1/p' "$REPO/Dockerfile")"
volumes="$(sed -nE 's/^VOLUME +\[(.*)\].*/\1/p' "$REPO/Dockerfile" | tr -d '"' | tr ',' ' ')"
{ [ -n "$expose_port" ] && [ -n "$volumes" ]; } || fail "cannot read EXPOSE / VOLUME from the Dockerfile"

while IFS='|' read -r type target value mode; do
    case "$type" in
        Variable)
            grep -qw -- "$target" "$REPO/docker/entrypoint.sh" \
                || fail "Variable $target is not read by docker/entrypoint.sh" ;;
        Path)
            case " $volumes " in *" $target "*) ;; *) fail "Path $target is not a VOLUME of the Dockerfile ($volumes)" ;; esac ;;
        Port)
            [ "$target" = "$expose_port" ] || fail "Port target is $target, the Dockerfile exposes $expose_port" ;;
        *) fail "unexpected Config type '$type' for $target" ;;
    esac
done <<<"$CONFIGS"
ok "every variable, path and port of the template exists in the image sources"

# The Dockerfile copies the whole tree: only .dockerignore keeps these files out of the image.
docker run --rm --entrypoint sh "$IMAGE" -c 'test ! -e /app/templates && test ! -e /app/ca_profile.xml' \
    || fail "the image ships templates/ or ca_profile.xml (check .dockerignore)"
ok "the image ships neither templates/ nor ca_profile.xml"

# --- c: start the container the way Unraid does, from the template defaults ---
WORK="$(mktemp -d)"
mkdir "$WORK/data" "$WORK/media"
# Reference copy outside media: once media is 99:100 mode 750, the runner may not read it.
head -c 4096 /dev/urandom > "$WORK/expected.mp4"
cp "$WORK/expected.mp4" "$WORK/media/test.mp4"
chmod 750 "$WORK/data" "$WORK/media"
docker run --rm -v "$WORK:/w" "$HELPER_IMAGE" chown -R 99:100 /w/data /w/media \
    || fail "cannot chown the host folders to 99:100 with $HELPER_IMAGE"

PORT="$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])')"
args=()
while IFS='|' read -r type target value mode; do
    case "$type" in
        Port)     args+=(-p "127.0.0.1:$PORT:$target") ;;
        Path)     case "$target" in
                      /data)  args+=(-v "$WORK/data:$target:${mode:-rw}") ;;
                      /media) args+=(-v "$WORK/media:$target:${mode:-rw}") ;;
                      *) fail "no host folder prepared for Path $target" ;;
                  esac ;;
        Variable) args+=(-e "$target=$value") ;;
    esac
done <<<"$CONFIGS"

docker run -d --name "$CNAME" "${args[@]}" "$IMAGE" >/dev/null \
    || fail "cannot start $IMAGE with the template defaults"

healthy=0
for _ in $(seq 1 90); do
    status="$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}nohealthcheck{{end}}' "$CNAME" 2>/dev/null || echo gone)"
    [ "$status" = healthy ] && { healthy=1; break; }
    [ "$(docker inspect -f '{{.State.Running}}' "$CNAME" 2>/dev/null || echo false)" = true ] || break
    sleep 1
done
if [ "$healthy" != 1 ]; then
    docker logs "$CNAME" 2>&1 | tail -30 >&2
    fail "container not healthy within 90 s with the template defaults"
fi
ok "container healthy with the template defaults (blank values passed as -e NAME=)"

# --- d: login with the password printed in the log ---
pass="$(docker logs "$CNAME" 2>&1 | sed -nE 's/^ *Password +: ([0-9a-f]{16}) *$/\1/p' | head -1 || true)"
[ -n "$pass" ] || fail "no 'Password : <16 hex>' banner line in the log (a blank SHAREBOX_ADMIN_PASS must give a random one)"
BASE="http://127.0.0.1:$PORT"
JAR="$WORK/cookies.txt"
login_headers="$(curl -s -o /dev/null -D - --max-time 10 -c "$JAR" \
    --data-urlencode 'username=admin' --data-urlencode "password=$pass" "$BASE/share/login.php" || true)"
echo "$login_headers" | head -1 | grep -q ' 302' || fail "login with the logged password failed: $(echo "$login_headers" | head -1)"
ok "login works with the password from the log"

# --- e: share the media file, download it without a session ---
csrf="$(curl -s --max-time 10 -b "$JAR" -c "$JAR" "$BASE/share/" | sed -nE 's/.*<meta name="csrf-token" content="([0-9a-f]+)".*/\1/p' | head -1)"
[ -n "$csrf" ] || fail "no csrf-token meta tag on /share/ after login"
created="$(curl -s --max-time 10 -b "$JAR" -H 'Content-Type: application/json' \
    -d "{\"path\":\"test.mp4\",\"csrf_token\":\"$csrf\"}" "$BASE/share/ctrl.php?cmd=create" || true)"
url="$(python3 -I -c 'import json,sys; print(json.loads(sys.argv[1]).get("url",""))' "$created" 2>/dev/null || true)"
[ -n "$url" ] || fail "share creation returned no url: $created"
code="$(curl -s --max-time 20 -o "$WORK/downloaded.mp4" -w '%{http_code}' "$BASE$url" || true)"
[ "$code" = 200 ] || fail "anonymous GET $url returned $code, expected 200"
cmp -s "$WORK/expected.mp4" "$WORK/downloaded.mp4" || fail "downloaded bytes differ from the media file"
ok "share link $url downloads the same bytes without a session"

# --- f: the database on the host stays owned by 99:100 ---
owner="$(docker run --rm -v "$WORK/data:/d:ro" "$HELPER_IMAGE" stat -c '%u:%g' /d/share.db || true)"
[ "$owner" = 99:100 ] || fail "data/share.db on the host is owned by '$owner', expected 99:100"
ok "data/share.db owned by 99:100"

echo "All Unraid template checks passed."
