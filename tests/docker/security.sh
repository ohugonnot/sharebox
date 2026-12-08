#!/usr/bin/env bash
# Attacks the real ShareBox Docker image over HTTP (127.0.0.1 only, random ports, throwaway
# containers and volumes). Usage: SHAREBOX_IMAGE=sharebox:smoke bash tests/docker/security.sh
set -euo pipefail

IMAGE="${SHAREBOX_IMAGE:-sharebox:smoke}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SUFFIX="$$-$(date +%s)"
CONTAINERS=()
VOLUMES=()
NETWORKS=()
TMPDIRS=()

fail() { echo "FAIL: $*" >&2; FAILED=1; }
ok()   { echo "ok: $*"; }
skip() { echo "skip: $*"; }
FAILED=0

cleanup() {
    local c v
    for c in "${CONTAINERS[@]:-}"; do [ -n "$c" ] && docker rm -f "$c" >/dev/null 2>&1 || true; done
    for v in "${VOLUMES[@]:-}"; do [ -n "$v" ] && docker volume rm -f "$v" >/dev/null 2>&1 || true; done
    for v in "${TMPDIRS[@]:-}"; do [ -n "$v" ] && rm -rf "$v" || true; done
    for v in "${NETWORKS[@]:-}"; do [ -n "$v" ] && docker network rm "$v" >/dev/null 2>&1 || true; done
}
trap cleanup EXIT

free_port() {
    python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])'
}

# start NAME [docker run args...] -> sets CNAME, PORT; fresh data volume each time.
start() {
    local name="sbsec-$1-$SUFFIX"; shift
    local vol="$name-data"
    PORT="$(free_port)"
    CNAME="$name"
    CONTAINERS+=("$name"); VOLUMES+=("$vol")
    docker run -d --name "$name" -p "127.0.0.1:$PORT:80" -v "$vol:/data" "$@" "$IMAGE" >/dev/null \
        || { echo "FAIL: cannot start container $name from image $IMAGE" >&2; exit 1; }
}

wait_healthy() {
    local name="$1" limit="$2" i status
    for ((i = 0; i < limit; i++)); do
        status="$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}nohealthcheck{{end}}' "$name" 2>/dev/null || echo gone)"
        [ "$status" = healthy ] && return 0
        [ "$(docker inspect -f '{{.State.Running}}' "$name" 2>/dev/null || echo false)" = true ] || return 1
        sleep 1
    done
    return 1
}

must_be_healthy() {
    wait_healthy "$1" 90 || { docker logs "$1" 2>&1 | tail -30 >&2; echo "FAIL: $1 not healthy within 90 s" >&2; exit 1; }
}

http_code() { curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$@" || true; }

# POST a login from the host (as an untrusted client) or from inside the container (as the proxy).
login_host()  { local port="$1" pass="$2"; shift 2; http_code "$@" --data-urlencode 'username=admin' --data-urlencode "password=$pass" "http://127.0.0.1:$port/share/login.php"; }
login_proxy() { local name="$1" pass="$2"; shift 2; docker exec "$name" curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$@" --data-urlencode 'username=admin' --data-urlencode "password=$pass" http://127.0.0.1/share/login.php || true; }

# --- main container: default start, random admin password ---
start main -e SHAREBOX_TMDB_API_KEY=dummy-key-for-tests
must_be_healthy "$CNAME"
MAIN="$CNAME"; MAIN_PORT="$PORT"
BASE="http://127.0.0.1:$MAIN_PORT"

# 1: files that are not meant to be web entry points must not be reachable.
for p in tools/tmdb-worker.php tools/tmdb-backfill-rating.php cron/record_netspeed.php cron/backup_db.php \
         docker/demo-bootstrap.php handlers/stream_hls.php views/media_layout.php .htaccess \
         composer.lock composer.json package.json Dockerfile; do
    code="$(http_code "$BASE/share/$p")"
    case "$code" in
        403|404) ok "/share/$p = $code" ;;
        *) fail "/share/$p returned $code, expected 403 or 404" ;;
    esac
done
# Only the allowlisted scripts are web entry points: every other .php of the app is an include.
ENTRY_POINTS='^(index|admin|login|logout|ctrl|poster|api/(active_torrents|netspeed_history|quota|speed|sysinfo|torrent_stats))\.php$'
checked=0
while IFS= read -r f; do
    f="${f#/app/}"
    [[ "$f" =~ $ENTRY_POINTS ]] && continue
    checked=$((checked + 1))
    code="$(http_code "$BASE/share/$f")"
    case "$code" in
        403|404) ;;
        *) fail "/share/$f returned $code, expected 403 or 404 (include-only file)" ;;
    esac
done < <(docker exec "$MAIN" find /app -name '*.php' -not -path '/app/vendor/*')
[ "$checked" -ge 20 ] && ok "$checked include-only .php files all refused" || fail "only $checked include-only .php files found, expected at least 20"

# Anonymous controls: the entry points still answer.
expect_code() {
    local want="$1" url="$2" got
    got="$(http_code "$url")"
    [ "$got" = "$want" ] && ok "anonymous $url = $got" || fail "anonymous $url returned $got, expected $want"
}
expect_code 200 "$BASE/share/login.php"
expect_code 302 "$BASE/share/"
expect_code 302 "$BASE/share/logout.php"
expect_code 302 "$BASE/share/admin.php"
expect_code 401 "$BASE/share/ctrl.php?cmd=status"
expect_code 401 "$BASE/share/api/sysinfo.php"
expect_code 401 "$BASE/share/api/active_torrents.php"
expect_code 401 "$BASE/share/api/netspeed_history.php"
expect_code 401 "$BASE/share/api/quota.php"
expect_code 401 "$BASE/share/api/speed.php"
expect_code 302 "$BASE/share/api/torrent_stats.php"
# poster.php answers 404 itself for a missing file, like nginx would: only a real poster proves it runs.
docker exec "$MAIN" sh -c 'mkdir -p /data/posters && printf x > /data/posters/ab12.jpg'
expect_code 200 "$BASE/share/poster.php?f=ab12.jpg"

# A redirect keeps the port the client used (absolute_redirect off).
location="$(curl -sI --max-time 10 "$BASE/share" | tr -d '\r' | sed -n 's/^[Ll]ocation: //p')"
if [ "$location" = /share/ ]; then
    ok "/share redirects to a relative $location, so the port is kept"
else
    fail "/share redirects to '$location', the port is lost"
fi

if docker exec "$MAIN" test -e /app/tools/remux-recette/router.php; then
    fail "tools/remux-recette is shipped in the image (.dockerignore)"
else
    ok "tools/remux-recette not in the image"
fi

# 1b: CLI-only scripts refuse any other SAPI themselves (bare-metal installs have no nginx deny rule).
# php -S is not the CLI SAPI, so it plays the role of a web server that would run the file. With a
# TMDB key configured an unguarded script prints its progress; a guarded one prints nothing
# (at most the shebang line, which a web SAPI echoes as text).
docker exec -d -u www-data "$MAIN" php -S 127.0.0.1:8099 -t /app
docker exec -d -u www-data "$MAIN" php -S 127.0.0.1:8098 -t /docker
# Positive control: a static file on each server must come back with its content, otherwise an
# empty body below would only mean the server never answered.
for control in 8099/manifest.json 8098/demo-data.sh; do
    body=""
    for _ in 1 2 3 4 5 6 7 8 9 10; do
        body="$(docker exec "$MAIN" curl -s --max-time 2 "http://127.0.0.1:$control" || true)"
        [ -n "$body" ] && break
        sleep 1
    done
    [ -n "$body" ] || fail "php -S control ${control#*/} never answered: the SAPI checks below prove nothing"
done
for target in 8099/tools/tmdb-worker.php 8099/tools/tmdb-backfill-rating.php 8098/demo-bootstrap.php; do
    body="$(docker exec "$MAIN" curl -s --max-time 30 "http://127.0.0.1:$target" | grep -v '^#!' || true)"
    [ -z "$body" ] && ok "${target#*/} refuses to run outside the CLI" || fail "${target#*/} ran under a web SAPI: $(printf '%s' "$body" | head -c 100 | tr '\n' ' ')"
done
rm_out="$(docker run --rm --entrypoint php -v "$ROOT/tools/remux-recette/router.php:/r.php:ro" "$IMAGE" -d display_errors=1 /r.php 2>&1 || true)"
[ -z "$rm_out" ] && ok "tools/remux-recette/router.php refuses to run outside php -S" || fail "router.php ran under the CLI: $(printf '%s' "$rm_out" | head -c 100)"
# Control: under php -S the guard lets the router start (500 here: no recette tree), not 404 or no answer.
rm_code="$(docker run --rm --entrypoint sh -v "$ROOT/tools/remux-recette/router.php:/r.php:ro" "$IMAGE" -c \
    'php -S 127.0.0.1:8097 /r.php >/dev/null 2>&1 & sleep 2; curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:8097/' || true)"
case "$rm_code" in 404|000|"") fail "router.php under php -S answered '$rm_code': the guard also blocks cli-server, or the control never ran" ;; *) ok "router.php starts under php -S (control, HTTP $rm_code)" ;; esac

# 2: an unknown path must 404, never serve index.php source.
body="$(curl -s --max-time 10 -w '\n%{http_code}' "$BASE/share/zzz-unknown" || true)"
code="${body##*$'\n'}"
if [ "$code" = 404 ] && ! printf '%s' "$body" | grep -q '<?php'; then
    ok "/share/zzz-unknown = 404, no PHP source"
else
    fail "/share/zzz-unknown returned $code (PHP source served: $(printf '%s' "$body" | grep -c '<?php') match)"
fi

# 3: the app itself still works behind the deny rules.
for p in login.php style.css; do
    code="$(http_code "$BASE/share/$p")"
    [ "$code" = 200 ] && ok "/share/$p = 200" || fail "/share/$p returned $code, expected 200"
done
code="$(http_code "$BASE/share/")"
case "$code" in 200|302) ok "/share/ = $code" ;; *) fail "/share/ returned $code, expected 200 or 302" ;; esac

# 1c: the app tree is not a document root: nothing outside the routed locations is served as a file.
for p in config.php functions.php tools/tmdb-worker.php scripts/sudoers-sharebox .dockerignore; do
    code="$(http_code "$BASE/$p")"
    [ "$code" = 404 ] && ok "/$p = 404" || fail "/$p returned $code at the server root, expected 404"
done
if curl -s --max-time 10 "$BASE/config.php" | grep -q 'TMDB_API_KEY'; then
    fail "/config.php at the server root leaks TMDB_API_KEY"
else
    ok "/config.php at the server root does not leak TMDB_API_KEY"
fi
[ "$(http_code "$BASE/")" = 302 ] && ok "/ = 302" || fail "/ no longer redirects to /share/"

# 3b: PATH_INFO must not run a script through a location that denies it by exact match. PHP-FPM would
# walk /share/auth.php/x.php back to the existing auth.php (cgi.fix_pathinfo), so nginx must 404 first.
for p in auth.php/x.php api/auth_check.php/x.php functions.php/x.php login.php/x.php; do
    code="$(http_code "$BASE/share/$p")"
    case "$code" in
        403|404) ok "/share/$p = $code (script not run through PATH_INFO)" ;;
        *) fail "/share/$p returned $code, expected 403 or 404: the script ran through PATH_INFO" ;;
    esac
done

# 4: PHP sends the framing header (nginx only denies and falls back).
if curl -s -D - -o /dev/null --max-time 10 "$BASE/share/login.php" | grep -qi '^x-frame-options: *sameorigin'; then
    ok "X-Frame-Options on /share/login.php"
else
    fail "no X-Frame-Options: SAMEORIGIN on /share/login.php"
fi

# 5: packaging and cron.
docker exec "$MAIN" which zip >/dev/null 2>&1 && ok "zip installed" || fail "zip binary missing in the image (folder ZIP downloads fail)"
if docker exec "$MAIN" cat /etc/crontabs/www-data 2>/dev/null | grep -q '/data/hls_cache'; then
    ok "crontab cleans /data/hls_cache"
    # Run the real line: an old dir goes, a fresh one stays.
    docker exec -u www-data "$MAIN" sh -c 'mkdir -p /data/hls_cache/hls_old /data/hls_cache/hls_new && touch -t "$(date -d @$(( $(date +%s) - 18000 )) +%Y%m%d%H%M.%S)" /data/hls_cache/hls_old'
    cron_line="$(docker exec "$MAIN" sed -nE 's/^(\*\/15 \* \* \* \* )?(.*hls_cache.*)$/\2/p' /etc/crontabs/www-data)"
    docker exec -u www-data "$MAIN" sh -c "$cron_line" || true
    if docker exec "$MAIN" test -e /data/hls_cache/hls_old || ! docker exec "$MAIN" test -e /data/hls_cache/hls_new; then
        fail "the hls_cache cron line does not remove only the stale directory"
    else
        ok "hls_cache cron line removes stale dirs, keeps fresh ones"
    fi
else
    fail "no hls_cache cleanup line in the container crontab"
fi

# 6: initial-admin-password is removed once the password changed and the container restarted.
pass="$(docker logs "$MAIN" 2>&1 | sed -nE 's/^ *Password +: ([0-9a-f]{16}) *$/\1/p' | head -1 || true)"
[ -n "$pass" ] || { echo "FAIL: no generated password in the logs" >&2; exit 1; }
docker restart "$MAIN" >/dev/null; must_be_healthy "$MAIN"
if docker exec "$MAIN" test -f /data/initial-admin-password; then
    ok "initial-admin-password kept while the password is unchanged"
else
    fail "initial-admin-password removed although the admin password never changed"
fi
docker exec -u www-data "$MAIN" php -r '
    require "/app/db.php";
    get_db()->prepare("UPDATE users SET password_hash = ? WHERE username = ?")
        ->execute([password_hash("a-new-password-9", PASSWORD_DEFAULT), "admin"]);'
docker restart "$MAIN" >/dev/null; must_be_healthy "$MAIN"
if docker exec "$MAIN" test -e /data/initial-admin-password; then
    fail "initial-admin-password still on disk after the admin password changed and a restart"
else
    ok "initial-admin-password removed after the password changed"
fi

# 7: folder ZIP end to end (real zip binary, real nginx).
MEDIA="$(mktemp -d)"; TMPDIRS+=("$MEDIA")
mkdir -p "$MEDIA/album"; echo one > "$MEDIA/album/a.txt"; echo two > "$MEDIA/album/b.txt"
chmod -R a+rX "$MEDIA"
ZIP_PASS=zip-test-pass-1
start zip -e "SHAREBOX_ADMIN_PASS=$ZIP_PASS" -e SHAREBOX_TMDB_API_KEY=unused-test-key -v "$MEDIA:/media:ro"
must_be_healthy "$CNAME"
docker exec -u www-data "$CNAME" php -r '
    require "/app/db.php";
    get_db()->prepare("INSERT INTO links (token, path, type, name) VALUES (?, ?, ?, ?)")
        ->execute(["ziptest", "/media/album", "directory", "album"]);'
# Logged-in controls (this container's password is not changed later).
ZIPJAR="$MEDIA/jar"
[ "$(http_code -c "$ZIPJAR" --data-urlencode 'username=admin' --data-urlencode "password=$ZIP_PASS" "http://127.0.0.1:$PORT/share/login.php")" = 302 ] \
    || fail "zip container: login failed"
for url in /share/ /share/api/sysinfo.php; do
    code="$(http_code -b "$ZIPJAR" "http://127.0.0.1:$PORT$url")"
    [ "$code" = 200 ] && ok "logged in $url = 200" || fail "logged in $url returned $code, expected 200"
done
code="$(http_code "http://127.0.0.1:$PORT/dl/ziptest")"
[ "$code" = 200 ] && ok "/dl/<token> still served by download.php" || fail "/dl/ziptest returned $code, expected 200"
ZIPFILE="$MEDIA/out.zip"
curl -s --max-time 30 -o "$ZIPFILE" "http://127.0.0.1:$PORT/dl/ziptest?zip=1" || true
if python3 -c '
import sys, zipfile
z = zipfile.ZipFile(sys.argv[1])
assert z.testzip() is None
assert sorted(n for n in z.namelist() if not n.endswith("/")) == ["album/a.txt", "album/b.txt"], z.namelist()
' "$ZIPFILE" 2>/dev/null; then
    ok "folder ZIP downloads and holds the files"
else
    fail "folder ZIP is not a valid archive of album/ ($(head -c 120 "$ZIPFILE" 2>/dev/null | tr '\n' ' '))"
fi

# 7b: saving a web image as a poster writes it under /data and serves it back (the app dir is root-owned).
docker exec "$CNAME" php -r '$i = imagecreatetruecolor(300, 450); imagepng($i, "/app/webtest.png");'
save="$(curl -s --max-time 30 -b "$ZIPJAR" -H 'Content-Type: application/json' -H 'X-Requested-With: sharebox' \
    --data '{"image_url":"http://127.0.0.1/share/webtest.png"}' "http://127.0.0.1:$PORT/dl/ziptest?web_poster_save=1")"
poster="$(printf '%s' "$save" | python3 -c 'import json,sys; print(json.load(sys.stdin).get("poster_url",""))' 2>/dev/null || true)"
code="$( [ -n "$poster" ] && http_code "http://127.0.0.1:$PORT$poster" || echo none)"
[ "$code" = 200 ] && ok "web poster saved and served ($poster)" \
    || fail "web poster save: answer '$(printf '%s' "$save" | head -c 160)', poster URL returned $code"

# 8: SHAREBOX_TRUSTED_PROXIES: the client address comes from X-Forwarded-For only for a trusted peer.
# Here the trusted proxy is localhost (requests sent from inside the container); the host is not trusted.
start proxy -e SHAREBOX_ADMIN_PASS=proxy-test-pass-1 -e SHAREBOX_TRUSTED_PROXIES=127.0.0.1
must_be_healthy "$CNAME"
PROXY="$CNAME"; PROXY_PORT="$PORT"
for i in 1 2 3 4 5; do login_proxy "$PROXY" wrong-password -H 'X-Forwarded-For: 203.0.113.10' >/dev/null; done
code="$(login_proxy "$PROXY" wrong-password -H 'X-Forwarded-For: 203.0.113.10')"
[ "$code" = 429 ] || fail "client A is not locked after 6 bad logins through the proxy (got $code)"
code="$(login_proxy "$PROXY" proxy-test-pass-1 -H 'X-Forwarded-For: 203.0.113.20')"
[ "$code" = 302 ] && ok "client B behind the trusted proxy is not locked by client A" \
    || fail "client B (X-Forwarded-For 203.0.113.20) got $code after client A's failures, expected 302"

# A client that is not a trusted proxy cannot pick its own address to dodge the limit.
for i in 1 2 3 4 5 6; do login_host "$PROXY_PORT" wrong-password -H "X-Forwarded-For: 198.51.100.$i" >/dev/null; done
code="$(login_host "$PROXY_PORT" proxy-test-pass-1 -H 'X-Forwarded-For: 198.51.100.99')"
[ "$code" = 429 ] && ok "untrusted peer cannot rotate X-Forwarded-For to dodge the lockout" \
    || fail "untrusted peer rotating X-Forwarded-For got $code, expected 429 (lockout dodged)"

# An invalid entry is dropped without losing the valid ones, and never reaches the nginx config.
start badproxy -e SHAREBOX_ADMIN_PASS=proxy-test-pass-1 -e 'SHAREBOX_TRUSTED_PROXIES=127.0.0.1, evil;x ,10.0.0.0/8'
must_be_healthy "$CNAME"
realip="$(docker exec "$CNAME" cat /etc/nginx/sharebox-realip.conf 2>/dev/null || true)"
if printf '%s' "$realip" | grep -qx 'set_real_ip_from 127.0.0.1;' \
    && printf '%s' "$realip" | grep -qx 'set_real_ip_from 10.0.0.0/8;' \
    && ! printf '%s' "$realip" | grep -q 'evil'; then
    ok "invalid SHAREBOX_TRUSTED_PROXIES entry dropped, valid ones kept"
else
    fail "SHAREBOX_TRUSTED_PROXIES validation: nginx include is '$(printf '%s' "$realip" | tr '\n' ' ')'"
fi

# 9: the reverse proxy snippet of docs/INSTALL.md, run for real in front of the image: a client must
# not dodge the /dl/ share-password lockout by sending its own X-Forwarded-For.
NET="sbsec-net-$SUFFIX"; NETS="172.$((RANDOM % 100 + 130)).$((RANDOM % 250 + 1))"
docker network create --subnet "$NETS.0/24" "$NET" >/dev/null
NETWORKS+=("$NET")
PROXY_BACKEND="sbsec-back-$SUFFIX"; PROXY_FRONT="sbsec-front-$SUFFIX"
CONTAINERS+=("$PROXY_BACKEND" "$PROXY_FRONT"); VOLUMES+=("$PROXY_BACKEND-data")
docker run -d --name "$PROXY_BACKEND" --network "$NET" --ip "$NETS.3" -v "$PROXY_BACKEND-data:/data" \
    -e SHAREBOX_ADMIN_PASS=proxy-test-pass-1 -e "SHAREBOX_TRUSTED_PROXIES=$NETS.2" "$IMAGE" >/dev/null
must_be_healthy "$PROXY_BACKEND"
docker exec -u www-data "$PROXY_BACKEND" php -r '
    require "/app/db.php";
    get_db()->prepare("INSERT INTO links (token, path, type, name, password_hash) VALUES (?, ?, ?, ?, ?)")
        ->execute(["pwtest", "/media", "directory", "media", password_hash("share-secret-1", PASSWORD_DEFAULT)]);'
PROXY_CONF="$(mktemp -d)"; TMPDIRS+=("$PROXY_CONF")
python3 - "$ROOT/docs/INSTALL.md" "$PROXY_CONF/nginx.conf" "$NETS.3" <<'PY'
import re, sys
doc = open(sys.argv[1]).read()
section = doc[doc.index("nginx config with Certbot"):]
server = re.search(r"```nginx\n(.*?)```", section, re.S).group(1)
server = server.replace("127.0.0.1:8080", sys.argv[3] + ":80")
open(sys.argv[2], "w").write("events {}\nhttp {\n" + server + "}\n")
PY
chmod -R a+rX "$PROXY_CONF"
PROXY_PORT="$(free_port)"
docker run -d --name "$PROXY_FRONT" --network "$NET" --ip "$NETS.2" -p "127.0.0.1:$PROXY_PORT:80" \
    -v "$PROXY_CONF/nginx.conf:/etc/nginx/nginx.conf:ro" nginx:1.29-alpine >/dev/null
for _ in 1 2 3 4 5 6 7 8 9 10; do
    [ "$(http_code "http://127.0.0.1:$PROXY_PORT/dl/pwtest")" = 200 ] && break
    sleep 1
done
for i in $(seq 1 12); do
    code="$(http_code -H "X-Forwarded-For: 198.51.100.$i" --data-urlencode 'password=wrong-password' "http://127.0.0.1:$PROXY_PORT/dl/pwtest")"
done
if [ "$code" = 429 ]; then
    ok "doc proxy snippet: /dl/ share-password lockout holds against a rotating X-Forwarded-For"
else
    fail "doc proxy snippet: 12 wrong share passwords with rotating X-Forwarded-For never locked out (last HTTP $code)"
fi

[ "$FAILED" = 0 ] || { echo "Security checks FAILED." >&2; exit 1; }
echo "All security checks passed."
