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
for f in install.sh scripts/seedbox-adduser scripts/seedbox-deluser scripts/sharebox-setpass scripts/setup-seedbox.sh \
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
box sh -c 'printf "#!/bin/sh\necho \"systemctl \$*\"\n" > /usr/bin/systemctl; chmod +x /usr/bin/systemctl'
box sh -c 'mkdir -p /etc/nginx /usr/local/bin; touch /etc/nginx/.htpasswd; htpasswd -b /etc/nginx/.htpasswd bob oldpass 2>/dev/null'

if [ -f "$ROOT/scripts/sharebox-setpass" ]; then
    box sh -c 'cp /repo/scripts/sharebox-setpass /usr/local/bin/sharebox-setpass && chmod 755 /usr/local/bin/sharebox-setpass'
else
    fail "scripts/sharebox-setpass does not exist"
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

# What the web app really calls must still work, and nothing wider.
as_www sudo -n /usr/bin/systemctl restart qbittorrent@bob >/dev/null 2>&1 && ok "sudo systemctl restart qbittorrent@bob allowed" || fail "sudo systemctl restart qbittorrent@bob refused"
as_www sudo -n /usr/bin/systemctl is-active qbittorrent@bob >/dev/null 2>&1 && ok "sudo systemctl is-active qbittorrent@bob allowed" || fail "sudo systemctl is-active qbittorrent@bob refused"
as_www sudo -n /usr/bin/systemctl stop qbittorrent@bob >/dev/null 2>&1 && ok "sudo systemctl stop qbittorrent@bob allowed" || fail "sudo systemctl stop qbittorrent@bob refused"
# status opens a pager (root shell with !sh); start is not used by the app.
for verb in status start; do
    as_www sudo -n /usr/bin/systemctl "$verb" qbittorrent@bob >/dev/null 2>&1 && fail "sudo systemctl $verb is allowed" || ok "sudo systemctl $verb refused"
done
as_www sudo -n /usr/bin/systemctl restart sshd >/dev/null 2>&1 && fail "sudo systemctl restart sshd is allowed" || ok "sudo systemctl restart sshd refused"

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
# install.sh writes its nginx conf from a heredoc: render it with test values.
{
    echo 'INSTALL_DIR=/var/www/sharebox; PHP_SOCK=/run/php/php8.2-fpm.sock; HTPASSWD_FILE=/etc/sharebox.htpasswd'
    echo 'cat <<NGINXEOF'
    sed -n '/<<NGINXEOF/,/^NGINXEOF$/p' "$ROOT/install.sh" | sed '1d;$d'
    echo 'NGINXEOF'
} | bash > "$RENDER_DIR/installer.conf"
cp "$ROOT/nginx.conf.example" "$RENDER_DIR/example.conf"
cp "$ROOT/docker/nginx.conf" "$RENDER_DIR/docker.conf"
printf '%s\n' "# generated" > "$RENDER_DIR/sharebox-realip.conf"
# The bare-metal snippets live inside a server block.
for name in installer example; do
    {
        printf 'events {}\nhttp {\n  include /etc/nginx/mime.types;\n  server {\n    listen 8080;\n    root /srv;\n'
        printf '    location = /favicon.ico { return 204; }\n'
        cat "$RENDER_DIR/$name.conf"
        printf '\n  }\n}\n'
    } > "$RENDER_DIR/$name.full.conf"
done

NGX="sbsec-nginx-$SUFFIX"; CONTAINERS+=("$NGX")
docker create --name "$NGX" --entrypoint sh "$NGINX" -c 'sleep 600' >/dev/null
docker cp "$RENDER_DIR/." "$NGX:/conf/"
docker start "$NGX" >/dev/null
# Configs sit in /etc/nginx so that `include fastcgi_params` resolves; www-data is the docker conf's user.
docker exec "$NGX" sh -c 'getent group www-data >/dev/null || addgroup -g 82 www-data; adduser -S -D -H -u 82 -G www-data www-data; mkdir -p /run/nginx; cp /conf/* /etc/nginx/'

for name in docker installer example; do
    cfg="/etc/nginx/$name.conf"; [ "$name" = docker ] || cfg="/etc/nginx/$name.full.conf"
    if docker exec "$NGX" nginx -t -c "$cfg" >/dev/null 2>&1; then
        ok "nginx -t $name config"
    else
        fail "nginx -t rejects the $name config: $(docker exec "$NGX" nginx -t -c "$cfg" 2>&1 | head -3 | tr '\n' ' ')"
    fi
done

# Behaviour of the two bare-metal copies (the docker one is attacked through the real image).
docker exec "$NGX" sh -c '
    ln -sfn /var/www/sharebox /srv/share
    mkdir -p /var/www/sharebox/tools /var/www/sharebox/.git /var/www/sharebox/data
    echo "<?php secret" > /var/www/sharebox/tools/x.php
    echo "[core]" > /var/www/sharebox/.git/config
    echo "<?php index" > /var/www/sharebox/index.php
    echo hello > /var/www/sharebox/real.txt
    echo "u:{PLAIN}p" > /etc/sharebox.htpasswd
    chown -R nginx /var/www/sharebox'
for name in installer example; do
    docker exec "$NGX" sh -c "nginx -c /etc/nginx/$name.full.conf" >/dev/null 2>&1 || { fail "nginx did not start with the $name config"; continue; }
    sleep 1
    for case in "tools/x.php:403" ".git/config:403" "zzz:404" "real.txt:200" "data/x:403"; do
        path="${case%:*}"; want="${case##*:}"
        got="$(docker exec "$NGX" sh -c "curl -s -o /dev/null -w '%{http_code}' -u u:p http://127.0.0.1:8080/share/$path" 2>/dev/null || true)"
        [ "$got" = "$want" ] && ok "$name conf: /share/$path = $got" || fail "$name conf: /share/$path returned $got, expected $want"
    done
    docker exec "$NGX" nginx -c "/etc/nginx/$name.full.conf" -s stop >/dev/null 2>&1 || true
    sleep 1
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
