#!/usr/bin/env bash
# Replays attacks on the shipped shell scripts, sudoers file, nginx configs and install.sh in
# throwaway containers (no image of ShareBox needed, nothing outside the containers is touched).
# Usage: bash tests/docker/security-scripts.sh
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SUFFIX="$$-$(date +%s)"
ALPINE="${SHAREBOX_TEST_ALPINE:-alpine:3}"
DEBIAN="${SHAREBOX_TEST_DEBIAN:-debian:bookworm-slim}"
NGINX="${SHAREBOX_TEST_NGINX:-nginx:1.29-alpine}"
CONTAINERS=()
FAILED=0

fail() { echo "FAIL: $*" >&2; FAILED=1; }
ok()   { echo "ok: $*"; }

cleanup() {
    local c
    for c in "${CONTAINERS[@]:-}"; do [ -n "$c" ] && docker rm -f "$c" >/dev/null 2>&1 || true; done
}
trap cleanup EXIT

# --- syntax of every shipped script ---
for f in install.sh scripts/seedbox-adduser scripts/seedbox-deluser scripts/sharebox-setpass scripts/sharebox-rtorrent scripts/setup-seedbox.sh \
         docker/entrypoint.sh docker/entrypoint-nvidia.sh; do
    if [ ! -f "$ROOT/$f" ]; then fail "$f is missing"; continue; fi
    bash -n "$ROOT/$f" 2>/dev/null && ok "bash -n $f" || fail "bash -n $f"
done

# ============================================================================
# Sudoers, wrapper and seedbox-adduser, as root in a throwaway alpine
# ============================================================================
BOX="sbsec-box-$SUFFIX"; CONTAINERS+=("$BOX")
docker run -d --name "$BOX" -v "$ROOT:/repo:ro" "$ALPINE" sleep 900 >/dev/null
docker exec "$BOX" apk add --no-cache -q sudo apache2-utils shadow bash >/dev/null 2>&1 \
    || { echo "FAIL: cannot install sudo/htpasswd in the test container (network?)" >&2; exit 1; }
box() { docker exec -i "$BOX" "$@"; }
box sh -c 'getent group www-data >/dev/null || addgroup -g 82 www-data; adduser -S -D -H -u 82 -G www-data -s /bin/sh www-data'

as_www() { docker exec -i -u www-data "$BOX" "$@"; }

# systemctl is not in alpine: a stub that only records what was asked of it.
box sh -c 'printf "#!/bin/sh\necho \"systemctl \$*\"\ncase \"\$*\" in *rtorrent@failing.service*) exit 3 ;; esac\n" > /usr/bin/systemctl; chmod +x /usr/bin/systemctl'
box sh -c 'mkdir -p /etc/nginx /usr/local/bin; touch /etc/nginx/.htpasswd; htpasswd -b /etc/nginx/.htpasswd bob oldpass 2>/dev/null'

if [ -f "$ROOT/scripts/sharebox-setpass" ]; then
    box sh -c 'cp /repo/scripts/sharebox-setpass /usr/local/bin/sharebox-setpass && chmod 755 /usr/local/bin/sharebox-setpass'
else
    fail "scripts/sharebox-setpass does not exist"
fi
if [ -f "$ROOT/scripts/sharebox-rtorrent" ]; then
    box sh -c 'cp /repo/scripts/sharebox-rtorrent /usr/local/bin/sharebox-rtorrent && chmod 755 /usr/local/bin/sharebox-rtorrent'
else
    fail "scripts/sharebox-rtorrent does not exist"
fi
box sh -c 'cp /repo/scripts/seedbox-adduser /usr/local/bin/seedbox-adduser; cp /repo/scripts/seedbox-deluser /usr/local/bin/seedbox-deluser; chmod 755 /usr/local/bin/seedbox-*'
box sh -c 'cp /repo/scripts/sudoers-sharebox /etc/sudoers.d/sharebox && chmod 440 /etc/sudoers.d/sharebox'

box visudo -cf /etc/sudoers.d/sharebox >/dev/null 2>&1 && ok "visudo -cf scripts/sudoers-sharebox" || fail "visudo rejects scripts/sudoers-sharebox"

# The round-1 exploit: a bare htpasswd as root writes an attacker-chosen sudoers.d file.
as_www sudo -n htpasswd -bc /etc/sudoers.d/zz 'Defaults !authenticate #' x >/dev/null 2>&1 || true
if box test -e /etc/sudoers.d/zz; then
    fail "www-data wrote /etc/sudoers.d/zz through sudo htpasswd"
else
    ok "www-data cannot run htpasswd as root"
fi
if [ "$(as_www sudo -n id -u 2>/dev/null || true)" = 0 ]; then fail "www-data can run any command as root"; else ok "www-data has no general root"; fi
box rm -f /etc/sudoers.d/zz

# What the web app really calls goes through sharebox-rtorrent, and nothing wider:
# a sudoers "*" matches spaces, so a systemctl entry would let extra units and options through.
rt_out() { as_www sudo -n /usr/local/bin/sharebox-rtorrent "$@" 2>/dev/null || echo "refused"; }
for verb in restart stop is-active; do
    [ "$(rt_out "$verb" bob)" = "systemctl $verb rtorrent@bob.service" ] && ok "sharebox-rtorrent $verb bob runs systemctl $verb rtorrent@bob.service" || fail "sharebox-rtorrent $verb bob: got '$(rt_out "$verb" bob)'"
done
# The admin panel builds "ok" from this exit code: the wrapper must hand systemctl's code and output back.
out="$(as_www sudo -n /usr/local/bin/sharebox-rtorrent restart failing 2>&1)" && rc=0 || rc=$?
[ "$rc" = 3 ] && [ "$out" = "systemctl restart rtorrent@failing.service" ] && ok "sharebox-rtorrent passes systemctl's exit code and output through" || fail "sharebox-rtorrent: exit $rc, output '$out' (expected 3 and the systemctl line)"
reject_rt() { # description, args...
    local desc="$1"; shift
    [ "$(rt_out "$@")" = refused ] && ok "sharebox-rtorrent refuses $desc" || fail "sharebox-rtorrent accepted $desc: $(rt_out "$@")"
}
reject_rt "a bad verb (status)" status bob
reject_rt "a bad verb (start)" start bob
reject_rt "a user with a space" stop 'bob sshd'
reject_rt "a leading dash" stop '--host=a'
reject_rt "an uppercase user" stop Bob
reject_rt "a slash in the user" stop '../bob'
for bad in "status bob" "stop Bob" "stop bob sshd"; do
    # shellcheck disable=SC2086
    box /usr/local/bin/sharebox-rtorrent $bad >/dev/null 2>&1 && rc=0 || rc=$?
    [ "$rc" = 64 ] && ok "sharebox-rtorrent $bad exits 64 as root" || fail "sharebox-rtorrent $bad exited $rc, expected 64"
done
reject_rt "an extra argument" stop bob sshd
reject_rt "no user" stop
for cmd in "stop rtorrent@bob sshd" "restart rtorrent@x --host=a" "restart sshd" "status rtorrent@bob" "start rtorrent@bob"; do
    # shellcheck disable=SC2086
    as_www sudo -n /usr/bin/systemctl $cmd >/dev/null 2>&1 && fail "sudo systemctl $cmd is allowed" || ok "sudo systemctl $cmd refused"
done

# Every root-run helper the sudoers file names must be installed by setup-seedbox.sh and by the changelog's upgrade command.
for helper in $(grep -o '/usr/local/bin/[a-z-]*' "$ROOT/scripts/sudoers-sharebox" | sort -u | sed 's|.*/||'); do
    grep -q "cp \"\$SCRIPT_DIR/$helper\"" "$ROOT/scripts/setup-seedbox.sh" && ok "setup-seedbox.sh installs $helper" || fail "setup-seedbox.sh does not install $helper (named in sudoers-sharebox)"
    grep -Eq "cp (scripts/[a-z-]+ )*scripts/$helper " "$ROOT/CHANGELOG.md" && ok "CHANGELOG upgrade command installs $helper" || fail "CHANGELOG upgrade command does not install $helper"
done

# --- sharebox-setpass ---
htp_sum() { box sh -c 'sha256sum /etc/nginx/.htpasswd | cut -d" " -f1'; }
verifies() { box htpasswd -vb /etc/nginx/.htpasswd "$1" "$2" >/dev/null 2>&1; }

printf 'new-pass-1' | as_www sudo -n /usr/local/bin/sharebox-setpass bob >/dev/null 2>&1 || true
verifies bob new-pass-1 && ok "setpass via sudo sets the password (stdin, no trailing newline)" || fail "setpass via sudo did not set the password"
printf 'new-pass-2\n' | box /usr/local/bin/sharebox-setpass bob >/dev/null 2>&1 || true
verifies bob new-pass-2 && ok "setpass accepts a trailing newline" || fail "setpass with a trailing newline did not set the password"

before="$(htp_sum)"
reject_pass() { # description, user, stdin-bytes
    local desc="$1" user="$2" input="$3"
    if printf '%b' "$input" | box /usr/local/bin/sharebox-setpass "$user" >/dev/null 2>&1; then
        fail "setpass accepted $desc"
    elif [ "$(htp_sum)" != "$before" ]; then
        fail "setpass refused $desc but still changed the htpasswd file"
    else
        ok "setpass refuses $desc"
    fi
}
reject_pass "a CR in the password" bob 'abc\rdef'
reject_pass "a second line (LF injection)" bob 'abc\nroot:evil'
reject_pass "an empty password" bob ''
reject_pass "an uppercase user" Bob 'abc'
reject_pass "a user with a colon" 'a:b' 'abc'
reject_pass "a user starting with a dash" '-x' 'abc'
reject_pass "a path as user" '../x' 'abc'
reject_pass "an unknown user (htpasswd would add a login)" carol 'abc'

# Exit 70 is the one code that means "not a seedbox login": the admin panel then updates ShareBox only.
code_of() { printf '%b' "$2" | box /usr/local/bin/sharebox-setpass "$1" >/dev/null 2>&1 && echo 0 || echo $?; }
[ "$(code_of carol 'abc')" = 70 ] && ok "setpass exits 70 for a user absent from htpasswd" || fail "setpass: unknown user must exit 70"
[ "$(htp_sum)" = "$before" ] && ok "setpass left the htpasswd file untouched for an unknown user" || fail "setpass changed htpasswd for an unknown user"
box sh -c 'mv /etc/nginx/.htpasswd /etc/nginx/.htpasswd.off'
[ "$(code_of bob 'abc')" = 1 ] && ok "setpass exits 1 when the htpasswd file is missing" || fail "setpass: a missing htpasswd file must exit 1, not 70"
box sh -c 'mv /etc/nginx/.htpasswd.off /etc/nginx/.htpasswd'
for refused in "Bob|abc" "a:b|abc" "bob|abc\\rdef" "bob|abc\\nroot:evil" "bob|"; do
    [ "$(code_of "${refused%%|*}" "${refused#*|}")" = 1 ] && ok "setpass exits 1 for a refusal other than unknown user (${refused%%|*})" || fail "setpass: refusal '$refused' must not exit 70"
done

# --- seedbox-adduser ---
# Stubs for what the script needs around useradd, then a copy of the tree it resolves paths from.
box sh -c 'groupadd -f seedbox; mkdir -p /etc/systemd/system /home/storage/users /var/www/rutorrent /var/log/rutorrent /var/run/rtorrent /srv/sharebox; cp -r /repo/scripts /srv/sharebox/scripts'
root_hash="$(box sh -c 'grep "^root:" /etc/shadow')"
box /srv/sharebox/scripts/seedbox-adduser evil $'pw\nroot:hacked' >/dev/null 2>&1 || true
if [ "$(box sh -c 'grep "^root:" /etc/shadow')" != "$root_hash" ]; then
    fail "seedbox-adduser let a newline in the password rewrite another account (root)"
else
    ok "seedbox-adduser: newline in the password cannot touch other accounts"
fi
box id evil >/dev/null 2>&1 && fail "seedbox-adduser created a user with a newline in the password" || ok "seedbox-adduser creates nothing for a newline password"
box /srv/sharebox/scripts/seedbox-adduser 'bad:name' 'pw' >/dev/null 2>&1 && fail "seedbox-adduser accepted the user name 'bad:name'" || ok "seedbox-adduser refuses an invalid user name"

box /srv/sharebox/scripts/seedbox-adduser alice 'Pa:ss w0rd!' >/dev/null 2>&1 || true
if box id alice >/dev/null 2>&1 && verifies alice 'Pa:ss w0rd!'; then
    ok "seedbox-adduser: a normal user is created with a working password"
else
    fail "seedbox-adduser no longer creates a normal user (id / htpasswd check failed)"
fi

# --- the rtorrent socket fix-up runs in /var/run/rtorrent, which every seedbox user can write ---
# The dir is built as setup-seedbox.sh does. alice swaps her socket for a symlink to /etc/shadow
# while the unit's ExecStartPost body waits; that body must not give her the file.
box sh -c 'rm -rf /var/run/rtorrent; mkdir -p /var/run/rtorrent; chown root:seedbox /var/run/rtorrent'
box sh -c "$(grep -E '^chmod [0-9]+ /var/run/rtorrent$' "$ROOT/scripts/setup-seedbox.sh")"
shadow_before="$(box stat -c '%U:%G %a' /etc/shadow)"
post="$(box sed -n 's/^ExecStartPost=//p' /etc/systemd/system/rtorrent@alice.service)"
box sh -c 'su -s /bin/sh alice -c "ln -s /etc/shadow /var/run/rtorrent/alice.sock"'
# A leading + makes systemd run the line as root, otherwise as the unit's User=.
case "$post" in
    +*) box sh -c "${post#+}" >/dev/null 2>&1 || true ;;
    *)  box su -s /bin/sh alice -c "$post" >/dev/null 2>&1 || true ;;
esac
[ "$(box stat -c '%U:%G %a' /etc/shadow)" = "$shadow_before" ] \
    && ok "rtorrent socket fix-up leaves a symlinked target alone" \
    || fail "rtorrent socket fix-up changed /etc/shadow ($shadow_before -> $(box stat -c '%U:%G %a' /etc/shadow))"
box sh -c 'touch /var/run/rtorrent/other.sock; chown root:root /var/run/rtorrent/other.sock'
box su -s /bin/sh alice -c 'rm -f /var/run/rtorrent/other.sock' >/dev/null 2>&1 || true
box test -e /var/run/rtorrent/other.sock && ok "a seedbox user cannot delete another one's socket (sticky dir)" || fail "alice deleted a socket she does not own: /var/run/rtorrent is not sticky"
grep -qE '^d /var/run/rtorrent 1775 ' "$ROOT/scripts/rtorrent.tmpfiles" && ok "rtorrent.tmpfiles makes the socket dir sticky" || fail "rtorrent.tmpfiles does not make /var/run/rtorrent 1775"
# The normal case: rtorrent made its socket, the body hands it to group www-data and keeps it 770.
box rm -f /var/run/rtorrent/alice.sock
box su -s /bin/sh alice -c 'touch /var/run/rtorrent/alice.sock'
box su -s /bin/sh alice -c "${post#+}" >/dev/null 2>&1 || true
[ "$(box stat -c '%G %a' /var/run/rtorrent/alice.sock)" = "www-data 770" ] \
    && ok "rtorrent socket fix-up hands the user's own socket to www-data (770)" \
    || fail "rtorrent socket fix-up left alice.sock as $(box stat -c '%G %a' /var/run/rtorrent/alice.sock), expected www-data 770"
box su -s /bin/sh alice -c 'rm -f /var/run/rtorrent/alice.sock' >/dev/null 2>&1 || true
box test -e /var/run/rtorrent/alice.sock && fail "alice cannot remove her own socket in the sticky dir" || ok "a seedbox user can remove her own socket in the sticky dir"
box rm -f /var/run/rtorrent/alice.sock /var/run/rtorrent/other.sock

# --- seedbox-deluser: only accounts made by seedbox-adduser, through the shipped sudoers ---
box sh -c 'htpasswd -b /etc/nginx/.htpasswd root rootpw; htpasswd -b /etc/nginx/.htpasswd www-data wwwpw' >/dev/null 2>&1
for victim in root www-data; do
    as_www sudo -n /usr/local/bin/seedbox-deluser "$victim" --delete-data >/dev/null 2>&1 && rc=0 || rc=$?
    if [ "$rc" != 0 ] && box id "$victim" >/dev/null 2>&1 && box grep -q "^$victim:" /etc/nginx/.htpasswd; then
        ok "seedbox-deluser refuses $victim and changes nothing"
    else
        fail "seedbox-deluser did not refuse $victim cleanly (exit $rc)"
    fi
done
as_www sudo -n /usr/local/bin/seedbox-deluser 'Bad;name' >/dev/null 2>&1 && fail "seedbox-deluser accepted an invalid user name" || ok "seedbox-deluser refuses an invalid user name"
as_www sudo -n /usr/local/bin/seedbox-deluser alice --delete-data >/dev/null 2>&1 || true
if box id alice >/dev/null 2>&1 || box test -e /home/storage/users/alice; then
    fail "seedbox-deluser no longer deletes a user created by seedbox-adduser"
else
    ok "seedbox-deluser still deletes a seedbox user"
fi

# ============================================================================
# nginx: the shipped configs parse, deny internal code and dotfiles, and 404 unknown paths
# ============================================================================
RENDER_DIR="$(mktemp -d)"
trap 'rm -rf "$RENDER_DIR"; cleanup' EXIT
# install.sh writes its nginx conf from a heredoc: render the whole site a fresh install gets,
# with the installer's own server block around the locations.
{
    echo 'INSTALL_DIR=/var/www/sharebox; PHP_SOCK=/run/php/php8.2-fpm.sock; HTPASSWD_FILE=/etc/sharebox.htpasswd'
    grep -E '^ *NGINX_SERVER_(OPEN|CLOSE)=' "$ROOT/install.sh"
    echo 'cat <<NGINXEOF'
    sed -n '/<<NGINXEOF/,/^NGINXEOF$/p' "$ROOT/install.sh" | sed '1d;$d'
    echo 'NGINXEOF'
} | bash > "$RENDER_DIR/installer.conf"
{
    printf 'events {}\nhttp {\n  include /etc/nginx/mime.types;\n'
    sed 's/listen 80;/listen 8080;/; s/listen \[::\]:80;/listen [::]:8080;/' "$RENDER_DIR/installer.conf"
    printf '}\n'
} > "$RENDER_DIR/installer.full.conf"
grep -q 'listen 8080;' "$RENDER_DIR/installer.full.conf" || fail "install.sh does not render its own nginx server block"
cp "$ROOT/nginx.conf.example" "$RENDER_DIR/example.conf"
cp "$ROOT/docker/nginx.conf" "$RENDER_DIR/docker.conf"
printf '%s\n' "# generated" > "$RENDER_DIR/sharebox-realip.conf"
# The example is a snippet that lives inside a server block.
for name in example; do
    {
        printf 'events {}\nhttp {\n  include /etc/nginx/mime.types;\n  server {\n    listen 8080;\n    root /srv;\n'
        printf '    location = /favicon.ico { return 204; }\n'
        cat "$RENDER_DIR/$name.conf"
        printf '\n  }\n}\n'
    } > "$RENDER_DIR/$name.full.conf"
done
# docs/INSTALL.md's manual install is a whole server block: run it like the two others.
{
    printf 'events {}\nhttp {\n  include /etc/nginx/mime.types;\n'
    sed -n '/^Create `\/etc\/nginx\/sites-available\/sharebox.conf`:$/,/^```$/p' "$ROOT/docs/INSTALL.md" \
        | sed -n '/^server {/,/^}/p' | sed 's/listen 80;/listen 8080;/'
    printf '}\n'
} > "$RENDER_DIR/manual.full.conf"
# An empty http block is valid nginx: make a lost heading or fence fail by name.
grep -q 'listen 8080;' "$RENDER_DIR/manual.full.conf" || fail "INSTALL.md manual server block not found (heading or fence changed)"

NGX="sbsec-nginx-$SUFFIX"; CONTAINERS+=("$NGX")
docker create --name "$NGX" --entrypoint sh "$NGINX" -c 'sleep 600' >/dev/null
docker cp "$RENDER_DIR/." "$NGX:/conf/"
docker start "$NGX" >/dev/null
# Configs sit in /etc/nginx so that `include fastcgi_params` resolves; www-data is the docker conf's user.
docker exec "$NGX" sh -c 'getent group www-data >/dev/null || addgroup -g 82 www-data; adduser -S -D -H -u 82 -G www-data www-data; mkdir -p /run/nginx; cp /conf/* /etc/nginx/'

for name in docker installer example manual; do
    cfg="/etc/nginx/$name.conf"; [ "$name" = docker ] || cfg="/etc/nginx/$name.full.conf"
    if docker exec "$NGX" nginx -t -c "$cfg" >/dev/null 2>&1; then
        ok "nginx -t $name config"
    else
        fail "nginx -t rejects the $name config: $(docker exec "$NGX" nginx -t -c "$cfg" 2>&1 | head -3 | tr '\n' ' ')"
    fi
done

# Behaviour of the bare-metal copies (the docker one is attacked through the real image).
docker exec "$NGX" sh -c '
    ln -sfn /var/www/sharebox /srv/share
    mkdir -p /var/www/sharebox/tools /var/www/sharebox/.git /var/www/sharebox/data /var/www/sharebox.bak.1/data
    echo db > /var/www/sharebox.bak.1/data/share.db
    echo "<?php secret" > /var/www/sharebox/tools/x.php
    echo "[core]" > /var/www/sharebox/.git/config
    echo "<?php index" > /var/www/sharebox/index.php
    echo "<?php include-only" > /var/www/sharebox/functions.php
    echo "<?php include-only" > /var/www/sharebox/browse.php
    echo hello > /var/www/sharebox/real.txt
    echo "u:{PLAIN}p" > /etc/sharebox.htpasswd
    chown -R nginx /var/www/sharebox /var/www/sharebox.bak.1'
for name in installer example manual; do
    docker exec "$NGX" sh -c "nginx -c /etc/nginx/$name.full.conf" >/dev/null 2>&1 || { fail "nginx did not start with the $name config"; continue; }
    sleep 1
    for case in "tools/x.php:403" ".git/config:403" "zzz:404" "real.txt:200" "data/x:403" \
                "functions.php:404" "browse.php:404" "index.php:502" "index.php/x.php:404"; do
        path="${case%:*}"; want="${case##*:}"
        got="$(docker exec "$NGX" sh -c "curl -s -o /dev/null -w '%{http_code}' -u u:p http://127.0.0.1:8080/share/$path" 2>/dev/null || true)"
        [ "$got" = "$want" ] && ok "$name conf: /share/$path = $got" || fail "$name conf: /share/$path returned $got, expected $want"
    done
    loc="$(docker exec "$NGX" sh -c "curl -sI -u u:p http://127.0.0.1:8080/share" 2>/dev/null | tr -d '\r' | sed -n 's/^[Ll]ocation: //p' || true)"
    [ "$loc" = /share/ ] && ok "$name conf: /share redirects to $loc" || fail "$name conf: /share redirects to '$loc', expected /share/"
    # install.sh moves an old install dir to <dir>.bak.<ts>: that sibling is not part of /share.
    if [ "$name" != example ]; then
        got="$(docker exec "$NGX" sh -c "curl -s -o /dev/null -w '%{http_code}' -u u:p http://127.0.0.1:8080/share.bak.1/data/share.db" 2>/dev/null || true)"
        [ "$got" = 404 ] && ok "$name conf: /share.bak.1/data/share.db = $got" || fail "$name conf: /share.bak.1/data/share.db returned $got, expected 404"
    fi
    docker exec "$NGX" nginx -c "/etc/nginx/$name.full.conf" -s stop >/dev/null 2>&1 || true
    sleep 1
done

# Every entry point is proven to answer only on the docker copy (security.sh): the bare-metal
# copies must carry the very same allowlist line, one per file.
copies=(docker/nginx.conf nginx.conf.example install.sh docs/INSTALL.md)
for f in "${copies[@]}"; do
    n="$(grep -c 'location ~ \^/share/(index|' "$ROOT/$f" || true)"
    [ "$n" = 1 ] || fail "$f holds $n allowlist lines, expected 1"
done
allow_lines="$(for f in "${copies[@]}"; do grep -h 'location ~ \^/share/(index|' "$ROOT/$f" || true; done | sed 's/\\\$/$/g; s/^ *//')"
distinct="$(printf '%s\n' "$allow_lines" | sort -u | grep -c . || true)"
[ "$distinct" = 1 ] && ok "allowlist line identical in ${#copies[@]} files" \
    || fail "allowlist line differs across ${copies[*]}: $distinct variants"

# ============================================================================
# Apache: the site install.sh writes parses, keeps /share behind the HTTP auth and hands PHP to FPM
# ============================================================================
{
    echo 'INSTALL_DIR=/var/www/sharebox; PHP_SOCK=/run/php/php8.2-fpm.sock; HTPASSWD_FILE=/etc/sharebox.htpasswd'
    echo 'cat <<APACHEEOF'
    sed -n '/<<APACHEEOF/,/^APACHEEOF$/p' "$ROOT/install.sh" | sed '1d;$d'
    echo 'APACHEEOF'
} | bash > "$RENDER_DIR/apache-installer.conf"
grep -E '^ *a2enmod ' "$ROOT/install.sh" > "$RENDER_DIR/apache-modules.sh"

APA="sbsec-apache-$SUFFIX"; CONTAINERS+=("$APA")
docker run -d --name "$APA" -v "$ROOT:/var/www/sharebox:ro" "$DEBIAN" sleep 900 >/dev/null
docker cp "$RENDER_DIR/apache-installer.conf" "$APA:/tmp/sharebox.conf"
docker cp "$RENDER_DIR/apache-modules.sh" "$APA:/tmp/apache-modules.sh"
docker exec "$APA" sh -c 'apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq apache2 curl' >/dev/null 2>&1 \
    || { echo "FAIL: cannot install apache2 in the test container (network?)" >&2; exit 1; }
docker exec "$APA" bash -c 'cp /tmp/sharebox.conf /etc/apache2/sites-available/sharebox.conf
    . /tmp/apache-modules.sh; a2ensite sharebox >/dev/null; a2dissite 000-default >/dev/null'
if docker exec "$APA" apachectl configtest >/dev/null 2>&1; then
    ok "apachectl configtest installer config"
else
    fail "apachectl configtest rejects the installer config: $(docker exec "$APA" apachectl configtest 2>&1 | head -3 | tr '\n' ' ')"
fi
docker exec "$APA" apachectl start >/dev/null 2>&1 || fail "apache did not start with the installer config"
sleep 1
# No FPM runs here: 503 is Apache failing to reach the socket, so the request was handed to PHP
# (200 would be the script source, 401 would put the public URL behind the HTTP auth).
for case in "share/:401" "share/config.php:401" "share/.git/config:404" "dl/abc123:503"; do
    path="${case%:*}"; want="${case##*:}"
    got="$(docker exec "$APA" sh -c "curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1/$path" 2>/dev/null || true)"
    [ "$got" = "$want" ] && ok "apache installer conf, no credentials: /$path = $got" || fail "apache installer conf, no credentials: /$path returned $got, expected $want"
done

# install.sh must tell an Apache site file that opens /share/ to everybody from one that does not:
# the Apache file of older installers did, and a rerun replaces such a file.
sed -n '/^apache_share_open() {$/,/^}$/p' "$ROOT/install.sh" > "$RENDER_DIR/apache-share-open.sh"
grep -q '^}$' "$RENDER_DIR/apache-share-open.sh" || fail "install.sh has no apache_share_open function"
mkdir -p "$RENDER_DIR/sites"
# What the installer of the last release wrote.
cat > "$RENDER_DIR/sites/open-legacy" <<'SITE'
Alias /share /var/www/sharebox

<Directory /var/www/sharebox>
    AllowOverride All
    Require all granted

    AuthType Basic
    AuthUserFile /etc/sharebox.htpasswd
    Require valid-user
</Directory>
SITE
cat > "$RENDER_DIR/sites/open-edited" <<'SITE'
<VirtualHost *:443>
    ServerName share.example
    <Directory "/var/www/sharebox/">
        <IfModule mod_authz_core.c>
            <RequireAny>
                require  ALL granted
                Require valid-user
            </RequireAny>
        </IfModule>
    </Directory>
</VirtualHost>
SITE
cat > "$RENDER_DIR/sites/closed-commented" <<'SITE'
<Directory /var/www/sharebox>
    # Require all granted
    Require valid-user
</Directory>
SITE
cat > "$RENDER_DIR/sites/closed-require-all" <<'SITE'
<Directory /var/www/sharebox>
    <RequireAll>
        Require all granted
        Require valid-user
    </RequireAll>
</Directory>
SITE
cat > "$RENDER_DIR/sites/closed-other-directory" <<'SITE'
<Directory /var/www/html>
    Require all granted
</Directory>
<Directory /var/www/sharebox>
    Require valid-user
</Directory>
<Directory /var/www/sharebox.bak.1>
    Require all granted
</Directory>
SITE
cat > "$RENDER_DIR/sites/closed-after-directory" <<'SITE'
<Directory /var/www/sharebox>
    Require valid-user
    <Files "download.php">
        Require all granted
    </Files>
</Directory>
<LocationMatch "^/public/">
    Require all granted
</LocationMatch>
SITE
cp "$RENDER_DIR/apache-installer.conf" "$RENDER_DIR/sites/closed-installer"
cp "$RENDER_DIR/installer.conf" "$RENDER_DIR/sites/closed-nginx"
docker cp "$RENDER_DIR/sites" "$APA:/tmp/sites"
docker cp "$RENDER_DIR/apache-share-open.sh" "$APA:/tmp/apache-share-open.sh"
for site in "$RENDER_DIR"/sites/*; do
    site="${site##*/}"; want="${site%%-*}"
    docker exec "$APA" bash -c "INSTALL_DIR=/var/www/sharebox; . /tmp/apache-share-open.sh; apache_share_open /tmp/sites/$site" \
        && got=open || got=closed
    [ "$got" = "$want" ] && ok "install.sh reads the Apache site file $site as $got" || fail "install.sh reads the Apache site file $site as $got, expected $want"
done

# ============================================================================
# install.sh prompts must read the terminal (curl | bash gives it the script as stdin)
# ============================================================================
RUN_INSTALL=(docker run --rm -i -v "$ROOT/install.sh:/install.sh:ro" "$DEBIAN")

out="$(timeout 60 "${RUN_INSTALL[@]}" bash -c 'cat /install.sh | bash' </dev/null 2>&1)" && rc=0 || rc=$?
if [ "$rc" != 0 ] && printf '%s' "$out" | grep -qi 'terminal'; then
    ok "install.sh without a terminal: clear error (exit $rc)"
else
    fail "install.sh without a terminal: exit $rc, no clear 'terminal' error: $(printf '%s' "$out" | tail -3 | tr '\n' ' ')"
fi

# With a pty (script(1)) the answers typed go to the prompts, not to the piped script.
answers=$'\n/srv/share-data\nbob\nsecret-pass\n1\nn\n'
out="$(printf '%s' "$answers" | timeout 90 "${RUN_INSTALL[@]}" bash -c \
    'mkdir -p /srv/share-data; script -qec "cat /install.sh | bash" /dev/null' 2>&1)" && rc=0 || rc=$?
if [ "$rc" = 0 ] && printf '%s' "$out" | grep -q 'Aborted\.'; then
    ok "install.sh piped into bash with a terminal: prompts answered, abort honoured"
else
    fail "install.sh piped into bash with a pty: exit $rc, answers not read by the prompts: $(printf '%s' "$out" | tail -4 | tr '\n' ' ')"
fi

[ "$FAILED" = 0 ] || { echo "Script security checks FAILED." >&2; exit 1; }
echo "All script security checks passed."
